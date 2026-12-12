<?php

declare(strict_types=1);

use App\Jobs\ReloadFreeSwitchXml;
use App\Models\Admin;
use App\Models\Group;
use App\Models\Tenant;
use App\Support\RoutingCacheVersion;
use Database\Seeders\AdminSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\IvrMenus\Livewire\IvrMenusEdit;
use Modules\IvrMenus\Models\IvrMenu;

beforeEach(function (): void {
    $this->artisan('module:sync --only-local');
    $this->seed(AdminSeeder::class);
    $admin = Admin::factory()->create(['enabled' => true]);
    $admin->groups()->attach(Group::where('name', 'Super Administrators')->sole()->id);
    Livewire::actingAs($admin, 'admin');
    Bus::fake([ReloadFreeSwitchXml::class]);

    $this->tenant = Tenant::factory()->create();
    $this->menu = IvrMenu::factory()->forTenant($this->tenant->id)->create([
        'extension' => '2600', 'greeting' => 'silence_stream://100',
    ]);
});

it('validates exact DTMF, duplicate digits, ownership and destination-specific arguments', function (): void {
    $foreign = IvrMenu::factory()->create(['enabled' => true]);
    $editor = Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id])
        ->set('options', [
            ['digit' => '01', 'action' => 'exit'],
            ['digit' => '01', 'action' => 'submenu', 'action_data' => $foreign->id],
            ['digit' => 'D', 'action' => 'exit', 'action_data' => 'unexpected'],
            ['digit' => '2', 'action' => 'extension'],
        ])
        ->call('save')
        ->assertHasErrors(['options.0.digit', 'options.1.digit', 'options.2.digit']);

    $editor->set('options.1.digit', '#1')
        ->set('options.2.digit', '*')
        ->call('save')
        ->assertHasErrors(['options.1.action_data', 'options.2.action_data', 'options.3.action_data']);

    expect($this->menu->options()->count())->toBe(0);
});

it('reorders and removes option rows and invalidates routing only after commit', function (): void {
    $first = $this->menu->options()->create(['digit' => '01', 'action' => 'exit', 'order' => 0]);
    $second = $this->menu->options()->create(['digit' => '1', 'action' => 'back', 'order' => 1]);
    $third = $this->menu->options()->create(['digit' => '#', 'action' => 'top', 'order' => 2]);
    $editor = Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id])
        ->call('moveOption', $third->id, -1)
        ->call('removeOption', $second->id)
        ->call('moveOption', $third->id, -1)
        ->set("options.{$first->id}.description", 'End the call');

    $revision = RoutingCacheVersion::get($this->tenant->id);
    DB::transaction(function () use ($editor, $revision): void {
        $editor->call('save')->assertRedirect(route('panel.ivr-menus.index'));
        expect(RoutingCacheVersion::get($this->tenant->id))->toBe($revision);
        Bus::assertNotDispatched(ReloadFreeSwitchXml::class);
    });

    expect(RoutingCacheVersion::get($this->tenant->id))->toBeGreaterThan($revision)
        ->and($this->menu->options()->orderBy('order')->pluck('digit')->all())->toBe(['#', '01'])
        ->and($first->fresh()->description)->toBe('End the call')
        ->and($second->fresh())->toBeNull();
    Bus::assertDispatched(ReloadFreeSwitchXml::class);
});

it('keeps the original unmapped option available for review and rejects new raw commands', function (): void {
    $option = $this->menu->options()->create(['digit' => '1', 'action' => 'transfer', 'action_data' => '9999 XML default']);

    Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id])
        ->assertSee('Legacy action (transfer)')
        ->assertSee('9999 XML default')
        ->set("options.{$option->id}.action_data", '9998 XML default')
        ->call('save')
        ->assertHasErrors("options.{$option->id}.action")
        ->set("options.{$option->id}.action_data", '9999 XML default')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect($option->fresh()->action_data)->toBe('9999 XML default');
});

it('shows return for playable and bridge destinations and clears it for terminal destinations', function (): void {
    $editor = Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id])
        ->call('addOption');
    $key = array_key_first($editor->get('options'));

    $editor->set("options.{$key}.action", 'extension')->assertSee('Return to this menu')
        ->set("options.{$key}.action", 'ring_group')->assertSee('Return to this menu')
        ->set("options.{$key}.action", 'playback')->assertSee('Return to this menu')
        ->set("options.{$key}.action", 'sound')->assertSee('Return to this menu')
        ->set("options.{$key}.action", 'exit')->assertDontSee('Return to this menu')
        ->set("options.{$key}.return_to_menu", true)
        ->set("options.{$key}.digit", '1')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect($this->menu->options()->sole()->return_to_menu)->toBeFalse();
});

it('rejects an older edit when another administrator saved new keypad options', function (): void {
    $firstEditor = Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id]);
    $olderEditor = Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id]);

    $firstEditor->set('options', [['digit' => '1', 'action' => 'exit']])
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    $olderEditor->set('description', 'Older edit')
        ->call('save')
        ->assertHasErrors('options');

    expect($this->menu->options()->sole()->digit)->toBe('1')
        ->and($this->menu->fresh()->description)->not->toBe('Older edit');
});

it('identifies an upgraded raw playback option and preserves it for mapping', function (): void {
    $this->menu->forceFill(['legacy_name' => 'Old menu'])->save();
    $path = '/var/lib/freeswitch/recordings/old-welcome.wav';
    $option = $this->menu->options()->create(['digit' => '1', 'action' => 'playback', 'action_data' => $path]);

    Livewire::test(IvrMenusEdit::class, ['menuUuid' => $this->menu->id])
        ->assertSee('Legacy action (playback)')
        ->assertSee($path)
        ->set('description', 'Pending audio migration')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect($option->fresh()->action_data)->toBe($path);
});
