<?php

declare(strict_types=1);

use App\Jobs\ReloadFreeSwitchXml;
use App\Models\Admin;
use App\Models\Group;
use App\Models\Tenant;
use App\Services\DialplanContext;
use App\Support\RoutingCacheVersion;
use Database\Seeders\AdminSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\IvrMenus\Livewire\IvrMenusList;
use Modules\IvrMenus\Models\IvrMenu;

beforeEach(function (): void {
    $this->artisan('module:sync --only-local');
    $this->seed(AdminSeeder::class);
    $admin = Admin::factory()->create(['enabled' => true]);
    $admin->groups()->attach(Group::where('name', 'Super Administrators')->sole()->id);
    Livewire::actingAs($admin, 'admin');

    $this->tenant = Tenant::factory()->create();
});

it('shows extensions, legacy numbering status and option counts through confirmation requests', function (): void {
    $menu = IvrMenu::factory()->forTenant($this->tenant->id)->create([
        'name' => 'Numbered menu',
        'extension' => '02601',
        'timeout' => 15,
    ]);
    $menu->options()->create(['digit' => '1', 'action' => 'exit']);
    $menu->options()->create(['digit' => '2', 'action' => 'top', 'enabled' => false]);

    IvrMenu::factory()->forTenant($this->tenant->id)->create([
        'name' => 'Old reception menu',
        'legacy_name' => 'Old reception menu',
        'timeout' => 33,
    ]);

    Livewire::test(IvrMenusList::class)
        ->assertSeeTextInOrder(['Extension', 'Numbered menu', '02601', '2', '15s', 'Old reception menu', 'Awaiting extension', '0', '33s'])
        ->call('confirmMenuDeletion', $menu->id)
        ->assertSeeTextInOrder(['Numbered menu', '02601', '2', '15s'])
        ->call('cancelMenuDeletion')
        ->assertSeeTextInOrder(['Numbered menu', '02601', '2', '15s']);
});

it('removes a deleted menu from native configuration and cached dialplan lookups after commit', function (): void {
    Bus::fake([ReloadFreeSwitchXml::class]);
    config([
        'freeswitch.xml_handler.auth' => false,
        'freeswitch.xml_handler.dialplan_cache_store' => 'array',
        'freeswitch.xml_handler.dialplan_cache_ttl' => 300,
        'freeswitch.xml_handler.dialplan_contributor_cache_ttl' => 300,
    ]);

    $menu = IvrMenu::factory()->forTenant($this->tenant->id)->create([
        'name' => 'Reception to remove',
        'extension' => '2601',
        'greeting' => 'silence_stream://100',
    ]);
    $option = $menu->options()->create(['digit' => '1', 'action' => 'exit']);
    $other = IvrMenu::factory()->forTenant($this->tenant->id)->create([
        'name' => 'Service menu to keep',
        'extension' => '2602',
    ]);
    $other->options()->create(['digit' => '1', 'action' => 'exit']);
    $context = app(DialplanContext::class)->internal((string) $this->tenant->id);

    $nativeUrl = '/api/v1/xml-handler?'.http_build_query([
        'section' => 'configuration',
        'key_name' => 'name',
        'key_value' => 'ivr.conf',
        'Caller-Context' => $context,
        'Menu-Name' => $menu->runtimeName(),
    ]);
    $dialplanUrl = '/api/v1/xml-handler?'.http_build_query([
        'section' => 'dialplan',
        'Caller-Context' => $context,
        'Caller-Destination-Number' => $menu->extension,
        'Caller-Caller-ID-Number' => '2001',
    ]);

    $this->get($nativeUrl)->assertOk()->assertSee('name="'.$menu->runtimeName().'"', false);
    $this->get($dialplanUrl)->assertOk()->assertSee($menu->entryName())->assertSee($other->entryName());
    $editor = Livewire::test(IvrMenusList::class)->call('confirmMenuDeletion', $menu->id);
    $revision = RoutingCacheVersion::get($this->tenant->id);

    DB::transaction(function () use ($editor, $menu, $revision): void {
        $editor->call('deleteMenu', $menu->id)->assertDispatched('menu-deleted')
            ->assertDontSee($menu->name)
            ->assertSee('Service menu to keep');
        expect(RoutingCacheVersion::get($this->tenant->id))->toBe($revision);
    });

    expect(RoutingCacheVersion::get($this->tenant->id))->toBeGreaterThan($revision);
    $this->assertModelMissing($menu);
    $this->assertModelMissing($option);
    $this->get($nativeUrl)->assertOk()->assertDontSee('<menu name=', false);
    $this->get($dialplanUrl)->assertOk()->assertDontSee($menu->entryName())->assertSee($other->entryName());
    Bus::assertNotDispatched(ReloadFreeSwitchXml::class);
});

it('requires the IVR delete permission to open the deletion confirmation or delete a menu', function (): void {
    $viewer = grantAdminPermissions(permissions: ['ivr-menus.view']);
    $menu = IvrMenu::factory()->forTenant($this->tenant->id)->create();

    Livewire::actingAs($viewer, 'admin')->test(IvrMenusList::class)
        ->assertDontSee('Delete '.$menu->name)
        ->call('confirmMenuDeletion', $menu->id)
        ->assertForbidden();

    Livewire::test(IvrMenusList::class)->call('deleteMenu', $menu->id)->assertForbidden();
    $this->assertModelExists($menu);
});
