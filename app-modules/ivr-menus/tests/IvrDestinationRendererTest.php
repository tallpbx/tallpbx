<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Services\FreeSwitchSoundManager;
use App\Services\ModuleState;
use Database\Seeders\LocalMediaFileStoreSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Bridges\Models\Bridge;
use Modules\CallCenters\Models\Queue;
use Modules\Extensions\Models\Extension;
use Modules\FileStores\Enums\MediaCategory;
use Modules\FileStores\Services\MediaStorageServiceInterface;
use Modules\Gateways\Models\Gateway;
use Modules\IvrMenus\Enums\IvrDestinationKind;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Support\IvrDestinationRenderer;
use Modules\OutboundRoutes\Models\OutboundRoute;
use Modules\OutboundRoutes\Services\OutboundRouteService;
use Modules\Recordings\Models\Recording;
use Modules\RingGroups\Models\RingGroup;
use Modules\SipAccounts\Models\SipAccount;
use Modules\Voicemails\Models\Voicemail;

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
});

it('bridges to the owned SIP identity and skips disabled, foreign and ambiguous endpoints', function (): void {
    $tenant = $this->tenant;
    $other = Tenant::factory()->create();
    $realm = TenantDomain::factory()->sipRealm()->create(['tenant_id' => $tenant->id, 'domain' => 'shared.example.test']);
    $foreignRealm = TenantDomain::factory()->sipRealm()->create(['tenant_id' => $other->id, 'domain' => $realm->domain]);
    $extension = Extension::factory()->create(['tenant_id' => $tenant->id, 'extension_number' => '2001', 'enabled' => true]);
    $foreign = Extension::factory()->create(['tenant_id' => $other->id, 'extension_number' => '2001', 'enabled' => true]);
    $account = SipAccount::factory()->domainUsername('reception', $realm->id)->create([
        'tenant_id' => $tenant->id, 'extension_id' => $extension->id,
    ]);
    SipAccount::factory()->domainUsername('foreign', $foreignRealm->id)->create([
        'tenant_id' => $other->id, 'extension_id' => $foreign->id,
    ]);
    $group = RingGroup::factory()->create(['tenant_id' => $tenant->id, 'enabled' => true]);
    $group->extensions()->create(['extension_uuid' => $extension->id, 'position' => 0]);
    $group->extensions()->create(['extension_uuid' => $foreign->id, 'position' => 1]);
    $renderer = app(IvrDestinationRenderer::class);

    $leg = '[tenant_id='.$tenant->id.']${sofia_contact(reception@shared.example.test)}';
    expect($renderer->resolve(IvrDestinationKind::Extension, $extension->id, $tenant->id))
        ->toBe(['application' => 'bridge', 'data' => $leg])
        ->and($renderer->resolve(IvrDestinationKind::RingGroup, $group->id, $tenant->id)['data'])->toEndWith($leg)
        ->and($renderer->resolve(IvrDestinationKind::Extension, $foreign->id, $tenant->id))->toBeNull();

    SipAccount::factory()->domainUsername('reception', $foreignRealm->id)->create([
        'tenant_id' => $other->id, 'extension_id' => $foreign->id,
    ]);
    expect($renderer->resolve(IvrDestinationKind::Extension, $extension->id, $tenant->id))->toBeNull();

    $account->update(['enabled' => false]);
    expect($renderer->resolve(IvrDestinationKind::RingGroup, $group->id, $tenant->id))->toBeNull();
});

it('uses the mailbox directory binding and sends validated phone numbers through the owning tenant dialplan', function (): void {
    $tenant = $this->tenant;
    $realm = TenantDomain::factory()->sipRealm()->create(['tenant_id' => $tenant->id, 'domain' => 'sip.example.test']);
    $vm = Voicemail::factory()->create(['tenant_id' => $tenant->id, 'mailbox' => '2200', 'enabled' => true]);
    $account = SipAccount::factory()->domainUsername('2200', $realm->id)->create(['tenant_id' => $tenant->id]);
    $renderer = app(IvrDestinationRenderer::class);
    $gateway = Gateway::factory()->create(['tenant_id' => $tenant->id, 'enabled' => true]);
    OutboundRoute::factory()->create([
        'tenant_id' => $tenant->id,
        'dial_pattern' => '(\+1[0-9]{10})$',
        'gateway_id' => $gateway->id,
    ]);

    expect($renderer->resolve(IvrDestinationKind::Voicemail, $vm->id, $tenant->id))
        ->toBe(['application' => 'voicemail', 'data' => 'default sip.example.test 2200'])
        ->and($renderer->resolve(IvrDestinationKind::External, '+16045550100', $tenant->id))
        ->toBe(['application' => 'transfer', 'data' => '+16045550100 XML tenant_'.$tenant->id.'_internal'])
        ->and($renderer->resolve(IvrDestinationKind::External, '100 XML public', $tenant->id))->toBeNull()
        ->and($renderer->resolve(IvrDestinationKind::External, 'sofia/gateway/test/100', $tenant->id))->toBeNull();
    expect(app(OutboundRouteService::class)->generateDialplanXml($tenant->id, 'tenant_'.$tenant->id.'_internal', '+16045550100'))
        ->toContain('[tenant_id='.$tenant->id.']sofia/gateway/'.$gateway->id.'/$1');

    $account->delete();
    expect($renderer->resolve(IvrDestinationKind::Voicemail, $vm->id, $tenant->id))->toBeNull();
});

it('resolves the canonical queue and conference IDs plus native submenu and navigation actions', function (): void {
    $tenant = $this->tenant;
    $queue = Queue::factory()->create(['tenant_id' => $tenant->id, 'enabled' => true]);
    $bridge = Bridge::factory()->create(['tenant_id' => $tenant->id, 'pin_number' => '3210', 'enabled' => true]);
    $submenu = IvrMenu::factory()->forTenant($tenant->id)->create(['enabled' => true]);
    $renderer = app(IvrDestinationRenderer::class);

    expect($renderer->resolve(IvrDestinationKind::Queue, $queue->id, $tenant->id))
        ->toBe(['application' => 'callcenter', 'data' => 'queue_'.$queue->id.'@default'])
        ->and($renderer->resolve(IvrDestinationKind::Conference, $bridge->id, $tenant->id)['data'])
        ->toStartWith('bridge_'.$bridge->id.'@default+')
        ->and($renderer->resolve(IvrDestinationKind::Submenu, $submenu->id, $tenant->id))
        ->toBe(['application' => 'menu-sub', 'data' => 'ivr_'.$submenu->id])
        ->and($renderer->resolve(IvrDestinationKind::Back, '', $tenant->id))->toBe(['application' => 'menu-back', 'data' => ''])
        ->and($renderer->resolve(IvrDestinationKind::Top, '', $tenant->id))->toBe(['application' => 'menu-top', 'data' => ''])
        ->and($renderer->resolve(IvrDestinationKind::Exit, '', $tenant->id))->toBe(['application' => 'menu-exit', 'data' => ''])
        ->and($renderer->resolve(IvrDestinationKind::Top, 'injected', $tenant->id))->toBeNull();

    $submenu->update(['enabled' => false]);
    $bridge->update(['pin_number' => '3210+flags{moderator}']);
    Log::spy();
    expect($renderer->resolve(IvrDestinationKind::Submenu, $submenu->id, $tenant->id, sourceId: $queue->id))->toBeNull()
        ->and($renderer->resolve(IvrDestinationKind::Submenu, (string) Str::uuid(), $tenant->id))->toBeNull()
        ->and($renderer->resolve(IvrDestinationKind::Conference, $bridge->id, $tenant->id))->toBeNull();
    Log::shouldHaveReceived('warning')->with('IVR destination unavailable.', ['source_id' => $queue->id, 'kind' => 'submenu'])->once();
});

it('keeps recording playback separate from approved sound files and skips unavailable modules', function (): void {
    $tenant = $this->tenant;
    $root = storage_path('framework/testing/ivr-destination-'.Str::uuid());
    File::ensureDirectoryExists($root.'/sounds');
    File::put($root.'/sounds/test.wav', 'test audio');
    File::put($root.'/private.wav', 'outside sounds');
    config()->set('media-storage.store_root', $root.'/media');
    app(LocalMediaFileStoreSeeder::class)->run();
    $this->mock(FreeSwitchSoundManager::class)->shouldReceive('getSoundsDirectory')->andReturn($root.'/sounds');

    try {
        $recording = Recording::factory()->create(['tenant_id' => $tenant->id, 'enabled' => true]);
        $media = app(MediaStorageServiceInterface::class);
        $asset = $media->storeLocal($recording, MediaCategory::Recording, $root.'/private.wav', 'recording.wav', 'audio/wav');
        $renderer = app(IvrDestinationRenderer::class);
        expect($renderer->resolve(IvrDestinationKind::Playback, $recording->id, $tenant->id))
            ->toBe(['application' => 'playback', 'data' => $media->resolveLocalPath($asset->id)])
            ->and($renderer->resolve(IvrDestinationKind::Playback, $recording->id, Tenant::factory()->create()->id))->toBeNull()
            ->and($renderer->resolve(IvrDestinationKind::Playback, 'test.wav', $tenant->id))->toBeNull()
            ->and($renderer->resolve(IvrDestinationKind::Sound, '$${sounds_dir}/test.wav', $tenant->id))
            ->toBe(['application' => 'playback', 'data' => $root.'/sounds/test.wav'])
            ->and($renderer->resolve(IvrDestinationKind::Sound, '../private.wav', $tenant->id))->toBeNull()
            ->and($renderer->resolve(IvrDestinationKind::Sound, 'https://example.test/test.wav', $tenant->id))->toBeNull();

        $this->mock(ModuleState::class)->shouldReceive('isEnabled')->with('recordings')->andReturnFalse();
        expect(app(IvrDestinationRenderer::class)->resolve(IvrDestinationKind::Playback, $recording->id, $tenant->id))->toBeNull();
    } finally {
        File::deleteDirectory($root);
    }
});

it('rejects stale UUID selections even when an enabled record has that UUID as its label', function (): void {
    $tenantId = $this->tenant->id;
    $stale = (string) Str::uuid();
    Queue::factory()->create(['tenant_id' => $tenantId, 'name' => $stale, 'enabled' => true]);
    Bridge::factory()->create(['tenant_id' => $tenantId, 'bridge_name' => $stale, 'enabled' => true]);
    $renderer = app(IvrDestinationRenderer::class);

    expect($renderer->resolve(IvrDestinationKind::Queue, $stale, $tenantId))->toBeNull()
        ->and($renderer->resolve(IvrDestinationKind::Conference, $stale, $tenantId))->toBeNull();
});
