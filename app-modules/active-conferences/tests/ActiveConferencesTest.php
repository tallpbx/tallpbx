<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\Group;
use App\Models\Permission;
use App\Models\Tenant;
use App\Services\FreeSwitchServiceInterface;
use App\Services\TenantManager;
use Livewire\Livewire;
use Modules\ActiveConferences\Livewire\ActiveConferencesList;
use Modules\Bridges\Models\Bridge;
use Modules\Extensions\Models\Extension;

/**
 * Create an admin account holding one active conferences permission.
 */
function activeConferencesAdminWithPermission(string $permission): Admin
{
    $permissionModel = Permission::factory()->create([
        'name' => $permission,
        'module' => strtok($permission, '.'),
    ]);
    $group = Group::factory()->system()->create();
    $group->permissions()->attach($permissionModel);
    $admin = Admin::factory()->create(['enabled' => true]);
    $admin->groups()->attach($group);

    return $admin;
}

/** Build the native mod_conference JSON shape for a room and its callers. */
function activeConferenceSwitchRow(string $name, array $callers = [], bool $locked = false): array
{
    return [
        'conference_name' => $name,
        'member_count' => count($callers),
        'running' => true,
        'locked' => $locked,
        'members' => array_map(
            fn (int $index, string $caller): array => [
                'type' => 'caller',
                'id' => $index + 1,
                'uuid' => '6ba7b810-9dad-11d1-80b4-00c04fd430c'.($index + 8),
                'caller_id_number' => $caller,
            ],
            array_keys($callers), $callers,
        ),
    ];
}

beforeEach(function () {
    $this->admin = Admin::factory()->create(['enabled' => true]);
});

it('shows disconnected message when FreeSWITCH ESL is not connected', function () {
    $mock = Mockery::mock(FreeSwitchServiceInterface::class);
    $mock->shouldReceive('isConnected')->once()->andReturn(false);
    $this->app->instance(FreeSwitchServiceInterface::class, $mock);

    Livewire::actingAs($this->admin, 'admin')
        ->test(ActiveConferencesList::class)
        ->assertSee('FreeSWITCH not connected');
});

it('shows active conferences when connected', function () {
    $mock = Mockery::mock(FreeSwitchServiceInterface::class);
    $mock->shouldReceive('isConnected')->once()->andReturn(true);
    $mock->shouldReceive('api')->with('conference json_list')->once()->andReturn(json_encode([activeConferenceSwitchRow('conf-1', ['1001', '1002', '1003']), activeConferenceSwitchRow('conf-2', ['2001'], locked: true)], JSON_THROW_ON_ERROR));
    $this->app->instance(FreeSwitchServiceInterface::class, $mock);

    Livewire::actingAs($this->admin, 'admin')
        ->test(ActiveConferencesList::class)
        ->assertOk()
        ->assertSeeHtml('conf-1');
});

it('shows empty state', function () {
    $mock = Mockery::mock(FreeSwitchServiceInterface::class);
    $mock->shouldReceive('isConnected')->once()->andReturn(true);
    $mock->shouldReceive('api')->with('conference json_list')->once()->andReturn('');
    $this->app->instance(FreeSwitchServiceInterface::class, $mock);

    Livewire::actingAs($this->admin, 'admin')
        ->test(ActiveConferencesList::class)
        ->assertSee('No active conferences');
});

it('parses conference members from the conference list output', function () {
    $fs = Mockery::mock(FreeSwitchServiceInterface::class);
    $fs->shouldReceive('isConnected')->once()->andReturn(true);
    $room = activeConferenceSwitchRow('3000', ['1001', '1002']);
    $room['members'][] = ['type' => 'recording_node', 'record_path' => '/private/path'];
    $fs->shouldReceive('api')->with('conference json_list')->once()->andReturn(json_encode([$room], JSON_THROW_ON_ERROR));
    $this->app->instance(FreeSwitchServiceInterface::class, $fs);

    Livewire::actingAs($this->admin, 'admin')
        ->test(ActiveConferencesList::class)
        ->assertSet('conferences', fn (array $confs): bool => $confs[0]['members_list'][1]['uuid'] === '6ba7b810-9dad-11d1-80b4-00c04fd430c9');
});

it('mutes a conference member with the permission', function () {
    $admin = activeConferencesAdminWithPermission('active-conferences.mute');

    $fs = Mockery::mock(FreeSwitchServiceInterface::class);
    $fs->shouldReceive('isConnected')->times(3)->andReturn(true);
    $fs->shouldReceive('api')->with('conference json_list')->twice()->andReturn(
        json_encode([activeConferenceSwitchRow('3000', ['1001'])], JSON_THROW_ON_ERROR)
    );
    $fs->shouldReceive('api')->with('conference 3000 mute 1 on')->once()->andReturn('+OK');
    $this->app->instance(FreeSwitchServiceInterface::class, $fs);

    Livewire::actingAs($admin, 'admin')
        ->test(ActiveConferencesList::class)
        ->call('muteMember', '3000', '1')
        ->assertSet('actionMessage', 'Command accepted.');
});

it('denies kick without the permission', function () {
    $fs = Mockery::mock(FreeSwitchServiceInterface::class);
    $fs->shouldReceive('isConnected')->once()->andReturn(true);
    $fs->shouldReceive('api')->with('conference json_list')->once()->andReturn(
        json_encode([activeConferenceSwitchRow('3000', ['1001'])], JSON_THROW_ON_ERROR)
    );
    $fs->shouldNotReceive('api')->with('conference 3000 kick 1');
    $this->app->instance(FreeSwitchServiceInterface::class, $fs);

    Livewire::actingAs($this->admin, 'admin')
        ->test(ActiveConferencesList::class)
        ->call('kickMember', '3000', '1')
        ->assertSet('actionError', 'You do not have permission to kick conference members.');
});

it('scopes conferences to the tenant for a tenant user', function () {
    $tenant = Tenant::factory()->create();
    $user = tenantUser($tenant);

    Extension::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_number' => '1001',
        'enabled' => true,
    ]);

    $bridge = Bridge::factory()->create(['tenant_id' => $tenant->id, 'bridge_name' => 'Support', 'enabled' => true]);
    $foreign = Bridge::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'bridge_name' => 'Support', 'enabled' => true]);
    $fs = Mockery::mock(FreeSwitchServiceInterface::class);
    $fs->shouldReceive('isConnected')->once()->andReturn(true);
    $fs->shouldReceive('api')->with('conference json_list')->once()->andReturn(json_encode([
        activeConferenceSwitchRow($bridge->runtimeName(), ['1001']),
        activeConferenceSwitchRow($foreign->runtimeName(), ['1001']),
    ], JSON_THROW_ON_ERROR));
    $this->app->instance(FreeSwitchServiceInterface::class, $fs);

    Livewire::actingAs($user, 'web')
        ->test(ActiveConferencesList::class)
        ->assertSet('conferences', fn (array $confs): bool => count($confs) === 1
            && $confs[0]['name'] === $bridge->runtimeName() && $confs[0]['display_name'] === 'Support')
        ->assertSee('Support');

    app(TenantManager::class)->setTenantId(null);
});
