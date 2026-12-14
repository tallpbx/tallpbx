<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Services\DialplanContext;
use App\Services\Xml\SofiaConfigXmlBuilder;
use Illuminate\Support\Str;
use Modules\Extensions\Models\Extension;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuOption;
use Modules\IvrMenus\Services\IvrMenuService;
use Modules\SipAccounts\Models\SipAccount;

it('plays an announcement once and routes a missing prompt directly to the exit', function (): void {
    $tenant = Tenant::factory()->create();
    $menu = IvrMenu::factory()->forTenant($tenant->id)->create([
        'name' => 'Renamed', 'legacy_name' => 'Sales (early)+', 'extension' => '2600',
        'greeting' => 'silence_stream://250', 'exit_kind' => 'external', 'exit_data' => '16045550123',
    ]);
    $context = app(DialplanContext::class)->internal((string) $tenant->id);
    $service = app(IvrMenuService::class);
    $entry = 'ivr_entry_'.$menu->id;
    $xml = $service->generateDialplanXml($tenant->id, $context, '2600');
    $fragment = simplexml_load_string('<context>'.$xml.'</context>');
    $condition = (string) $fragment->xpath("./extension[@name='$entry']/condition")[0]['expression'];

    expect(preg_match('~'.$condition.'~', 'Sales (early)+'))->toBe(1)
        ->and(preg_match('~'.$condition.'~', 'Sales early'))->toBe(0)
        ->and(preg_match('~'.$condition.'~', '2600'))->toBe(1)
        ->and(ivrRuntimeApplications($xml, $entry))->toBe(['answer', 'set', 'playback', 'transfer'])
        ->and($xml)->toContain('16045550123 XML '.$context)
        ->and($xml)->not->toContain('application="ivr"', 'bind_digit_action');

    $menu->update(['greeting' => '/unavailable/prompt.wav']);
    expect(ivrRuntimeApplications($service->generateDialplanXml($tenant->id, $context, '2600'), $entry))
        ->toBe(['answer', 'set', 'transfer']);
});

it('keeps a returning bridge in a single protected action and resolves each retry outcome independently', function (): void {
    $tenant = Tenant::factory()->create();
    $realm = TenantDomain::factory()->sipRealm()->create(['tenant_id' => $tenant->id]);
    $extension = Extension::factory()->create(['tenant_id' => $tenant->id, 'extension_number' => '2001', 'enabled' => true]);
    SipAccount::factory()->domainUsername('2001', $realm->id)->create(['tenant_id' => $tenant->id, 'extension_id' => $extension->id]);
    $menu = IvrMenu::factory()->forTenant($tenant->id)->create([
        'extension' => '2600', 'exit_kind' => 'external', 'exit_data' => '16045550100',
        'invalid_kind' => 'external', 'invalid_data' => '16045550101',
        'timeout_kind' => 'extension', 'timeout_data' => 'stale',
        'ringback' => 'us-ring', 'cid_prefix' => 'IVR ',
    ]);
    $option = IvrMenuOption::factory()->for($menu, 'ivrMenu')->create([
        'digit' => '1', 'action' => 'extension', 'action_data' => $extension->id, 'return_to_menu' => true,
    ]);
    $context = app(DialplanContext::class)->internal((string) $tenant->id);
    $xml = app(IvrMenuService::class)->generateDialplanXml($tenant->id, $context, '2600');
    $actionPrefix = 'ivr_action_'.$menu->id.'_';

    expect(ivrRuntimeApplications($xml, $actionPrefix.$option->id))->toBe(['set', 'set', 'bridge', 'transfer'])
        ->and(ivrRuntimeApplications($xml, $actionPrefix.'invalid'))->toBe(['transfer'])
        ->and(ivrRuntimeApplications($xml, $actionPrefix.'timeout'))->toBe(['transfer'])
        ->and($xml)->toContain(
            'hangup_after_bridge=false', 'USER_BUSY,NO_ANSWER', 'data="ivr_entry_'.$menu->id.' XML '.$context.'"',
            'data="16045550101 XML '.$context.'"', 'data="16045550100 XML '.$context.'"',
            'field="${tallpbx_ivr_tenant}"', '<anti-action application="hangup" data="CALL_REJECTED"',
            'transfer_ringback=tone_stream://%(2000,4000,440,480)', 'effective_caller_id_name=IVR ${caller_id_name}',
        );
});

it('renders the prompt slots, retry limits, terminator and custom ringback', function (): void {
    $tenant = Tenant::factory()->create();
    $menu = IvrMenu::factory()->forTenant($tenant->id)->create([
        'extension' => '2600',
        'greeting' => 'silence_stream://250',
        'greet_short' => 'silence_stream://150',
        'invalid_sound' => 'silence_stream://300',
        'exit_sound' => 'silence_stream://350',
        'timeout' => 6,
        'inter_digit_timeout' => 2,
        'max_failures' => 2,
        'max_timeouts' => 4,
        'digit_length' => 1,
        'ringback' => 'tone_stream://%(1000,4000,425)',
        'cid_prefix' => 'IVR ',
    ]);
    $menu->options()->create(['digit' => '1', 'action' => 'exit']);

    $context = app(DialplanContext::class)->internal((string) $tenant->id);
    $xml = app(IvrMenuService::class)->generateDialplanXml($tenant->id, $context, '2600');
    $configuration = app(SofiaConfigXmlBuilder::class)->buildIvrConfigurationXml($tenant->id, $menu->runtimeName());

    expect($configuration)->toContain(
        '<menu name="'.$menu->runtimeName().'"',
        'greet-long="silence_stream://250"',
        'greet-short="silence_stream://150"',
        'invalid-sound="silence_stream://300"',
        'max-failures="2"',
        'max-timeouts="4"',
        'timeout="6000"',
        'inter-digit-timeout="2000"',
        'digit-len="1"',
        'exec-on-max-failures="transfer ivr_action_'.$menu->id.'_invalid',
        'exec-on-max-timeouts="transfer ivr_action_'.$menu->id.'_timeout',
    )->and($xml)->toContain(
        'ivr_menu_terminator=D',
        'ringback=tone_stream://%(1000,4000,425)',
        'transfer_ringback=tone_stream://%(1000,4000,425)',
        'effective_caller_id_name=IVR ${caller_id_name}',
    )->and(ivrRuntimeApplications($xml, 'ivr_action_'.$menu->id.'_exit'))->toBe(['playback', 'hangup'])
        ->and($xml)->toContain('application="playback" data="silence_stream://350"');

    $menu->update(['ringback' => 'not-a-tone']);
    expect(app(IvrMenuService::class)->generateDialplanXml($tenant->id, $context, '2600'))
        ->not->toContain('ringback=not-a-tone');
});

it('keeps stale but configured option digits out of direct dial', function (): void {
    $tenant = Tenant::factory()->create();
    $realm = TenantDomain::factory()->sipRealm()->create(['tenant_id' => $tenant->id]);
    $extensions = [];

    foreach (['2001', '2002'] as $number) {
        $extension = Extension::factory()->create([
            'tenant_id' => $tenant->id, 'extension_number' => $number, 'enabled' => true,
        ]);
        SipAccount::factory()->domainUsername($number, $realm->id)->create([
            'tenant_id' => $tenant->id, 'extension_id' => $extension->id,
        ]);
        $extensions[$number] = $extension;
    }

    $menu = IvrMenu::factory()->forTenant($tenant->id)->create([
        'extension' => '2600', 'greeting' => 'silence_stream://250', 'direct_dial' => true,
    ]);
    $menu->options()->create([
        'digit' => '2001', 'action' => 'extension', 'action_data' => (string) Str::uuid(), 'enabled' => true,
    ]);
    $menu->options()->create([
        'digit' => '2002', 'action' => 'extension', 'action_data' => $extensions['2002']->id, 'enabled' => false,
    ]);

    $context = app(DialplanContext::class)->internal((string) $tenant->id);
    $configuration = app(SofiaConfigXmlBuilder::class)->buildIvrConfigurationXml($tenant->id, $menu->runtimeName());
    $dialplan = app(IvrMenuService::class)->generateDialplanXml($tenant->id, $context, '2600');

    expect($configuration)->toContain('digits="2002"')
        ->not->toContain('digits="2001"')
        ->and($dialplan)->toContain('ivr_action_'.$menu->id.'_direct_2002')
        ->not->toContain('ivr_action_'.$menu->id.'_direct_2001');
});

/** @return list<string> */
function ivrRuntimeApplications(string $xml, string $name): array
{
    $fragment = simplexml_load_string('<context>'.$xml.'</context>');

    return array_map(
        fn (SimpleXMLElement $action): string => (string) $action['application'],
        $fragment->xpath("./extension[@name='$name']/condition/action"),
    );
}
