<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Services\DialplanContext;
use App\Services\DialplanXmlCollector;
use App\Services\TenantManager;
use App\Services\Xml\DirectoryXmlBuilder;
use App\Support\RoutingCacheVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Dialplans\Models\Dialplan;
use Modules\Dialplans\Models\DialplanDetail;
use Modules\Emergency\Models\Emergency;
use Modules\Extensions\Models\Extension;
use Modules\ExtensionSettings\Models\ExtensionSetting;
use Modules\Gateways\Models\Gateway;
use Modules\InboundRoutes\Models\InboundRoute;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuOption;
use Modules\OutboundRoutes\Models\OutboundRoute;
use Modules\RingGroups\Models\RingGroup;
use Modules\RingGroups\Models\RingGroupExtension;
use Modules\Security\Support\SipScannerSignatures;
use Modules\SipAccounts\Models\SipAccount;

beforeEach(function (): void {
    Cache::flush();
    app(TenantManager::class)->clear();
});

it('bumps routing cache version when an extension is created, updated, or deleted', function (): void {
    $tenant = Tenant::factory()->create();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe(0);

    $extension = Extension::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_number' => '1001',
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe(1);

    $extension->update(['effective_caller_id_name' => 'Support Desk']);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe(2);

    $extension->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe(3);
});

it('bumps routing cache version when a ring group or ring group extension is modified', function (): void {
    $tenant = Tenant::factory()->create();
    $extension = Extension::factory()->create(['tenant_id' => $tenant->id]);
    $versionBefore = RoutingCacheVersion::get((int) $tenant->id);

    $ringGroup = RingGroup::factory()->create([
        'tenant_id' => $tenant->id,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 1);

    $rgExt = RingGroupExtension::factory()->create([
        'ring_group_id' => $ringGroup->id,
        'extension_uuid' => $extension->id,
        'position' => 1,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 2);

    $rgExt->update(['position' => 2]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 3);

    $rgExt->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 4);

    $ringGroup->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 5);
});

it('bumps routing cache version when an inbound or outbound route is modified', function (): void {
    $tenant = Tenant::factory()->create();
    $versionBefore = RoutingCacheVersion::get((int) $tenant->id);

    $inbound = InboundRoute::factory()->create([
        'tenant_id' => $tenant->id,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 1);

    $inbound->update(['destination_data' => '2000']);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 2);

    $outbound = OutboundRoute::factory()->create([
        'tenant_id' => $tenant->id,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 3);

    $outbound->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 4);
});

it('bumps routing cache version when an IVR menu or option is modified', function (): void {
    $tenant = Tenant::factory()->create();
    $versionBefore = RoutingCacheVersion::get((int) $tenant->id);

    $ivr = IvrMenu::factory()->create([
        'tenant_id' => $tenant->id,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 1);

    $option = IvrMenuOption::factory()->create([
        'ivr_menu_id' => $ivr->id,
        'digit' => '1',
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 2);

    $option->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 3);

    $ivr->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 4);
});

it('bumps routing cache version when dialplans or dialplan details are modified', function (): void {
    $tenant = Tenant::factory()->create();
    $versionBefore = RoutingCacheVersion::get((int) $tenant->id);

    $dialplan = Dialplan::factory()->create([
        'tenant_id' => $tenant->id,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 1);

    $detail = DialplanDetail::factory()->create([
        'dialplan_id' => $dialplan->id,
        'tag' => 'action',
        'action' => 'playback',
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 2);

    $detail->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 3);

    $dialplan->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 4);
});

it('bumps both tenants when a model is reassigned to another tenant', function (): void {
    $tenant1 = Tenant::factory()->create();
    $tenant2 = Tenant::factory()->create();

    $extension = Extension::factory()->create([
        'tenant_id' => $tenant1->id,
        'extension_number' => '1001',
    ]);

    $v1 = RoutingCacheVersion::get((int) $tenant1->id);
    $v2 = RoutingCacheVersion::get((int) $tenant2->id);

    $extension->update([
        'tenant_id' => $tenant2->id,
    ]);

    expect(RoutingCacheVersion::get((int) $tenant1->id))->toBe($v1 + 1)
        ->and(RoutingCacheVersion::get((int) $tenant2->id))->toBe($v2 + 1);
});

it('invalidates both IVR tenant routes after the ownership transaction commits', function (): void {
    $oldTenant = Tenant::factory()->create();
    $newTenant = Tenant::factory()->create();
    $menu = IvrMenu::factory()->forTenant($oldTenant->id)->create();
    $oldRevision = RoutingCacheVersion::get($oldTenant->id);
    $newRevision = RoutingCacheVersion::get($newTenant->id);

    DB::transaction(function () use ($menu, $oldTenant, $newTenant, $oldRevision, $newRevision): void {
        $menu->update(['tenant_id' => $newTenant->id]);

        expect(RoutingCacheVersion::get($oldTenant->id))->toBe($oldRevision)
            ->and(RoutingCacheVersion::get($newTenant->id))->toBe($newRevision);
    });

    expect(RoutingCacheVersion::get($oldTenant->id))->toBe($oldRevision + 1)
        ->and(RoutingCacheVersion::get($newTenant->id))->toBe($newRevision + 1);
});

it('immediately invalidates cached dialplan XML when an extension is updated', function (): void {
    config([
        'freeswitch.xml_handler.auth' => false,
        'freeswitch.xml_handler.dialplan_cache_ttl' => 60,
    ]);
    Cache::store('array')->flush();

    $tenant = Tenant::factory()->create();
    $context = app(DialplanContext::class)->public((string) $tenant->id);

    $collector = Mockery::mock(DialplanXmlCollector::class);
    $collector->shouldReceive('collectWithMetadata')
        ->twice()
        ->with((int) $tenant->id, $context, '2000')
        ->andReturn(
            ['xml' => '<extension name="v1"/>', 'has_routing_contribution' => true],
            ['xml' => '<extension name="v2"/>', 'has_routing_contribution' => true],
        );
    app()->instance(DialplanXmlCollector::class, $collector);

    // Initial query hits the collector and caches the result
    $query = http_build_query([
        'section' => 'dialplan',
        'Caller-Context' => $context,
        'Caller-Destination-Number' => '2000',
    ]);
    $this->get('/api/v1/xml-handler?'.$query)->assertOk()->assertSee('v1');

    // Repeated query hits the cache (collector is NOT called again)
    $this->get('/api/v1/xml-handler?'.$query)->assertOk()->assertSee('v1');

    // Create an extension for this tenant: bumps routing cache version and invalidates the cached XML
    Extension::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_number' => '2000',
    ]);

    // Next query must miss the cache and hit the collector again immediately with fresh XML
    $this->get('/api/v1/xml-handler?'.$query)->assertOk()->assertSee('v2');
});

it('bumps routing cache version when an extension setting is created, updated, or deleted', function (): void {
    $tenant = Tenant::factory()->create();
    $extension = Extension::factory()->create(['tenant_id' => $tenant->id]);
    $versionBefore = RoutingCacheVersion::get((int) $tenant->id);

    $setting = ExtensionSetting::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_id' => $extension->id,
        'key' => 'call_waiting',
        'value' => 'disabled',
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 1);

    $setting->update(['value' => 'enabled']);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 2);

    $setting->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 3);
});

it('defaults XML handler cache TTL fallback to 60 seconds', function (): void {
    $configContent = (string) file_get_contents(config_path('freeswitch.php'));
    expect($configContent)->toContain("env('FS_XML_HANDLER_CACHE_TTL', 60)");
    expect(config('freeswitch.xml_handler.cache_ttl'))->toBe(60);
});

it('immediately invalidates cached directory XML when a sip account or extension setting is updated', function (): void {
    config([
        'freeswitch.xml_handler.directory_cache_ttl' => 60,
    ]);
    Cache::flush();

    $tenant = Tenant::factory()->create();
    app(TenantManager::class)->setTenantId((string) $tenant->id);

    $extension = Extension::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_number' => '1001',
    ]);

    $sipAccount = SipAccount::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_id' => $extension->id,
        'auth_username' => '1001',
        'auth_password' => 'InitialSecret123',
        'enabled' => true,
    ]);

    $setting = ExtensionSetting::factory()->create([
        'tenant_id' => $tenant->id,
        'extension_id' => $extension->id,
        'key' => 'call_waiting',
        'value' => 'disabled',
    ]);

    $builder = app(DirectoryXmlBuilder::class);

    // Initial build caches the XML
    $xml1 = $builder->buildCachedDirectoryXml('user', 'domain.test', '1001', '1001');
    expect($xml1)->toContain('InitialSecret123')
        ->and($xml1)->toContain('name="call_waiting" value="disabled"');

    // Verify cache hit (same content returned from cache)
    $xmlCached = $builder->buildCachedDirectoryXml('user', 'domain.test', '1001', '1001');
    expect($xmlCached)->toBe($xml1);

    // 1. Rotate sip account auth_password
    $sipAccount->update(['auth_password' => 'NewSecret999']);

    // Must serve NewSecret999 immediately without waiting for TTL expiration
    $xml2 = $builder->buildCachedDirectoryXml('user', 'domain.test', '1001', '1001');
    expect($xml2)->toContain('NewSecret999')
        ->and($xml2)->not->toContain('InitialSecret123');

    // 2. Update extension setting
    $setting->update(['value' => 'enabled']);

    // Must serve updated extension setting immediately without waiting for TTL expiration
    $xml3 = $builder->buildCachedDirectoryXml('user', 'domain.test', '1001', '1001');
    expect($xml3)->toContain('name="call_waiting" value="enabled"')
        ->and($xml3)->not->toContain('name="call_waiting" value="disabled"');
});

it('bumps routing cache version when a gateway is created, updated, disabled, or deleted', function (): void {
    $tenant = Tenant::factory()->create();
    $versionBefore = RoutingCacheVersion::get((int) $tenant->id);

    $gateway = Gateway::factory()->create([
        'tenant_id' => $tenant->id,
        'host' => 'sip1.carrier.test',
        'port' => 5060,
        'enabled' => true,
    ]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 1);

    $gateway->update(['host' => 'sip2.carrier.test', 'port' => 5080]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 2);

    $gateway->update(['enabled' => false]);
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 3);

    $gateway->delete();
    expect(RoutingCacheVersion::get((int) $tenant->id))->toBe($versionBefore + 4);
});

it('immediately invalidates cached emergency and outbound dialplan XML when a gateway is modified or disabled', function (): void {
    config([
        'freeswitch.xml_handler.auth' => false,
        'freeswitch.xml_handler.dialplan_cache_ttl' => 60,
        'freeswitch.xml_handler.dialplan_contributor_cache_ttl' => 60,
    ]);
    Cache::flush();

    $tenant = Tenant::factory()->create();
    $context = app(DialplanContext::class)->internal((string) $tenant->id);

    Emergency::factory()->create([
        'tenant_id' => $tenant->id,
        'caller_id' => '+15551234567',
        'address' => '100 Main St',
    ]);

    $emergencyGw = Gateway::factory()->create([
        'tenant_id' => $tenant->id,
        'name' => 'emergency',
        'host' => 'e911-primary.carrier.test',
        'port' => 5060,
        'enabled' => true,
    ]);

    $trunkGw = Gateway::factory()->create([
        'tenant_id' => $tenant->id,
        'name' => 'primary-trunk',
        'host' => 'trunk.carrier.test',
        'port' => 5060,
        'enabled' => true,
    ]);

    OutboundRoute::factory()->create([
        'tenant_id' => $tenant->id,
        'dial_pattern' => '^(\d{10})$',
        'gateway_id' => $trunkGw->id,
        'gateway' => null,
        'enabled' => true,
    ]);

    $e911Query = http_build_query([
        'section' => 'dialplan',
        'Caller-Context' => $context,
        'Caller-Destination-Number' => '911',
    ]);
    $outboundQuery = http_build_query([
        'section' => 'dialplan',
        'Caller-Context' => $context,
        'Caller-Destination-Number' => '5559876543',
    ]);

    // Warm both 60s caches (full dialplan + context-wide contributor fragments)
    $this->get('/api/v1/xml-handler?'.$e911Query)
        ->assertOk()
        ->assertSee('sofia/external/${destination_number}@e911-primary.carrier.test:5060', false);
    $this->get('/api/v1/xml-handler?'.$outboundQuery)
        ->assertOk()
        ->assertSee("sofia/gateway/{$trunkGw->id}/\$1", false);

    // Update emergency gateway host/port and disable outbound trunk gateway without touching Emergency or OutboundRoute
    $emergencyGw->update(['host' => 'e911-backup.carrier.test', 'port' => 5080]);
    $trunkGw->update(['enabled' => false]);

    // Next mod_xml_curl lookups must immediately reflect both gateway changes
    $this->get('/api/v1/xml-handler?'.$e911Query)
        ->assertOk()
        ->assertSee('sofia/external/${destination_number}@e911-backup.carrier.test:5080', false)
        ->assertDontSee('e911-primary.carrier.test', false);
    $this->get('/api/v1/xml-handler?'.$outboundQuery)
        ->assertOk()
        ->assertDontSee("sofia/gateway/{$trunkGw->id}/\$1", false);
});

it('immediately invalidates cached public dialplans across all tenants on custom scanner signature updates while keeping cache hits query-free', function (): void {
    config([
        'freeswitch.xml_handler.auth' => false,
        'freeswitch.xml_handler.dialplan_cache_ttl' => 60,
        'freeswitch.xml_handler.dialplan_contributor_cache_ttl' => 60,
    ]);
    Cache::flush();

    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $contextA = app(DialplanContext::class)->public((string) $tenantA->id);
    $contextB = app(DialplanContext::class)->public((string) $tenantB->id);

    $queryA = http_build_query([
        'section' => 'dialplan',
        'Caller-Context' => $contextA,
        'Caller-Destination-Number' => '1000',
    ]);
    $queryB = http_build_query([
        'section' => 'dialplan',
        'Caller-Context' => $contextB,
        'Caller-Destination-Number' => '1000',
    ]);

    // Warm 60s caches for both tenants prior to adding a custom scanner signature
    $this->get('/api/v1/xml-handler?'.$queryA)->assertOk()->assertDontSee('CustomBot99');
    $this->get('/api/v1/xml-handler?'.$queryB)->assertOk()->assertDontSee('CustomBot99');

    // Verify cached dialplan hit executes ZERO database queries
    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->get('/api/v1/xml-handler?'.$queryA)->assertOk();
    expect(DB::getQueryLog())->toBeEmpty();
    DB::disableQueryLog();

    // Save custom global SIP scanner signature — must invalidate both tenants immediately
    SipScannerSignatures::saveCustom(['CustomBot99']);

    $this->get('/api/v1/xml-handler?'.$queryA)->assertOk()->assertSee('CustomBot99');
    $this->get('/api/v1/xml-handler?'.$queryB)->assertOk()->assertSee('CustomBot99');
});

it('bumps the global identity epoch when a sip account changes', function (): void {
    $tenant = Tenant::factory()->create();
    $domain = TenantDomain::factory()->create(['tenant_id' => $tenant->id]);

    // The domain write above already moved the epoch; measure from there.
    $before = RoutingCacheVersion::getGlobal();

    // Creating an account can make a username resolve for the first time.
    $account = SipAccount::factory()->domainUsername('epoch_user', $domain->id)->create([
        'tenant_id' => $tenant->id,
    ]);
    expect(RoutingCacheVersion::getGlobal())->toBe($before + 1);

    // Renaming it changes which identity the username maps to.
    $account->update(['auth_username' => 'epoch_user_renamed']);
    expect(RoutingCacheVersion::getGlobal())->toBe($before + 2);
});

it('bumps the global identity epoch when a tenant domain changes', function (): void {
    $tenant = Tenant::factory()->create();
    $before = RoutingCacheVersion::getGlobal();

    // A new domain makes a whole realm resolvable for the first time.
    $domain = TenantDomain::factory()->create(['tenant_id' => $tenant->id]);
    expect(RoutingCacheVersion::getGlobal())->toBe($before + 1);

    // Renaming it moves every username that used the old realm.
    $domain->update(['domain' => 'renamed-epoch-'.Str::lower(Str::random(8)).'.test']);
    expect(RoutingCacheVersion::getGlobal())->toBe($before + 2);

    $domain->delete();
    expect(RoutingCacheVersion::getGlobal())->toBe($before + 3);
});
