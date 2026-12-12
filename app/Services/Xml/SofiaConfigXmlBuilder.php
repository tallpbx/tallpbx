<?php

declare(strict_types=1);

namespace App\Services\Xml;

use App\Models\TenantDomain;
use App\Services\TenantManager;
use App\Support\AclConfigurationCache;
use App\Support\Concerns\EscapesXml;
use App\Support\FreeSwitchDatabaseDsn;
use Illuminate\Database\Eloquent\Collection;
use Modules\Acl\Models\AccessControl;
use Modules\CallCenters\Models\Queue;
use Modules\Conferences\Models\Conference;
use Modules\FileStores\Services\MediaStorageServiceInterface;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\SipProfiles\Models\SipProfile;
use Modules\SipProfiles\Services\SipProfileServiceInterface;

/**
 * Builds the FreeSWITCH configuration-section XML: switch, sofia,
 * database DSNs, ACL, IVR, conference, call center, and local stream.
 */
class SofiaConfigXmlBuilder
{
    use EscapesXml;

    /**
     * Create the builder with the services the configuration rendering needs.
     */
    public function __construct(
        private readonly TenantManager $tenantManager,
        private readonly SipProfileServiceInterface $sipProfileService,
        private readonly MediaStorageServiceInterface $mediaStorage,
    ) {}

    /**
     * Build configuration XML for module configuration requests.
     *
     * Returns empty configuration sections by default. Real
     * configuration will be served once relevant modules exist.
     */
    public function buildConfigurationXml(string $keyName, string $keyValue, bool $includeAllTenantConfiguration = false, string $conferenceName = ''): string
    {
        $configurationName = $this->resolveConfigurationName($keyName, $keyValue);

        return match ($configurationName) {
            'switch.conf' => $this->buildSwitchConfigurationXml(),
            'db.conf' => $this->buildDatabaseBackedConfigurationXml('db.conf', 'LIMIT DB Configuration'),
            'fifo.conf' => $this->buildDatabaseBackedConfigurationXml('fifo.conf', 'FIFO Configuration'),
            'sofia.conf', 'sofia_global_settings' => $this->buildSofiaConfigurationXml(
                $includeAllTenantConfiguration || $this->tenantManager->getTenantId() === null,
            ),
            'ivr.conf' => $this->buildIvrConfigurationXml($includeAllTenantConfiguration),
            'conference.conf' => $this->buildConferenceConfigurationXml($includeAllTenantConfiguration, $conferenceName),
            'callcenter.conf' => $this->buildCallCenterConfigurationXml($includeAllTenantConfiguration),
            'voicemail.conf' => $this->buildVoicemailConfigurationXml(),
            'local_stream.conf' => $this->buildLocalStreamConfigurationXml(),
            'acl.conf' => $this->buildAclConfigurationXml(),
            default => $this->buildPlaceholderConfigurationXml($keyName, $keyValue),
        };
    }

    /**
     * Return the cached dynamic acl.conf network-lists document.
     */
    private function buildAclConfigurationXml(): string
    {
        return AclConfigurationCache::remember(fn (): string => $this->renderAclConfigurationXml());
    }

    /**
     * Render the acl.conf network-lists from tenant domains and access-control rules.
     *
     * The domains list keeps the $${domain} compat node (single-quoted so PHP
     * does not interpolate it) followed by every enabled tenant domain. User
     * rules render as {tenant_slug}.{rule_name} lists because FreeSWITCH list
     * names are global while rule names are unique only per tenant.
     */
    private function renderAclConfigurationXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="acl.conf" description="Network Lists">'."\n";
        $xml .= '      <network-lists>'."\n";
        $xml .= '        <list name="domains" default="deny">'."\n";
        $xml .= '          <node type="allow" domain="$${domain}"/>'."\n";

        $domains = TenantDomain::query()
            ->where('enabled', true)
            ->whereHas('tenant', fn ($query) => $query->where('enabled', true))
            ->orderBy('domain')
            ->get();

        foreach ($domains as $domain) {
            $xml .= '          <node type="allow" domain="'.$this->escapeXml($domain->domain).'"/>'."\n";
        }

        $xml .= '        </list>'."\n";

        // The acl.conf document is instance-global (FreeSWITCH has one set of
        // network lists), so the tenant global scope must not apply.
        $rules = AccessControl::query()
            ->withoutGlobalScope('tenant')
            ->with(['nodes', 'tenant:id,slug'])
            ->where('enabled', true)
            ->orderBy('tenant_id')
            ->orderBy('name')
            ->get();

        foreach ($rules as $rule) {
            $nodes = $rule->nodes->sortBy('order');

            if ($nodes->isEmpty()) {
                continue;
            }

            $listName = $rule->tenant->slug.'.'.$rule->name;
            $xml .= '        <list name="'.$this->escapeXml($listName).'" default="'.$this->escapeXml($rule->action).'">'."\n";

            foreach ($nodes as $node) {
                $attribute = $node->type === 'domain' ? 'domain' : 'cidr';
                $xml .= '          <node type="allow" '.$attribute.'="'.$this->escapeXml($node->value).'"/>'."\n";
            }

            $xml .= '        </list>'."\n";
        }

        $xml .= '      </network-lists>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Build FreeSWITCH core configuration XML.
     */
    private function buildSwitchConfigurationXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="switch.conf" description="Core Configuration">'."\n";
        $xml .= '      <settings>'."\n";
        $xml .= '        <param name="loglevel" value="'.$this->escapeXml($this->switchLogLevel()).'"/>'."\n";
        $xml .= '        <param name="sessions-per-second" value="'.$this->switchSessionsPerSecond().'"/>'."\n";

        $driver = $this->freeSwitchDatabaseDriver();
        $coreDsn = $this->freeSwitchDatabaseDsn();
        $coreDbName = $this->nullableConfigString('freeswitch.database.core_db_name');

        if ($driver !== 'sqlite' && $coreDsn !== null) {
            $xml .= '        <param name="core-db-dsn" value="'.$this->escapeXml($coreDsn).'"/>'."\n";
        } elseif ($coreDbName !== null) {
            $xml .= '        <param name="core-db-name" value="'.$this->escapeXml($coreDbName).'"/>'."\n";
        }

        $xml .= '        <param name="auto-create-schemas" value="'.$this->booleanConfigValue('freeswitch.database.auto_create_schemas').'"/>'."\n";

        $autoClearSql = $this->nullableConfigBoolean('freeswitch.database.auto_clear_sql');
        if ($autoClearSql !== null) {
            $xml .= '        <param name="auto-clear-sql" value="'.$autoClearSql.'"/>'."\n";
        }

        if (config('freeswitch.database.core_non_sqlite_db_required', false)) {
            $xml .= '        <param name="core-non-sqlite-db-required" value="true"/>'."\n";
        }

        if (config('freeswitch.database.odbc_skip_autocommit_flip', false)) {
            $xml .= '        <param name="odbc-skip-autocommit-flip" value="true"/>'."\n";
        }

        $xml .= '      </settings>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Return a FreeSWITCH-safe core log level.
     */
    private function switchLogLevel(): string
    {
        $configuredLevel = strtolower((string) config('freeswitch.switch.loglevel', 'notice'));
        $allowedLevels = ['debug', 'info', 'notice', 'warning', 'err', 'crit', 'alert'];

        return in_array($configuredLevel, $allowedLevels, true) ? $configuredLevel : 'notice';
    }

    /**
     * Return the maximum number of new FreeSWITCH sessions allowed each second.
     */
    private function switchSessionsPerSecond(): int
    {
        return max(1, (int) config('freeswitch.switch.sessions_per_second', 60));
    }

    /**
     * Build configuration XML for FreeSWITCH modules that use an odbc-dsn parameter.
     */
    private function buildDatabaseBackedConfigurationXml(string $name, string $description): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="'.$this->escapeXml($name).'" description="'.$this->escapeXml($description).'">'."\n";
        $xml .= '      <settings>'."\n";

        $dsn = $this->freeSwitchModuleDatabaseDsn();
        if ($dsn !== null) {
            $xml .= '        <param name="odbc-dsn" value="'.$this->escapeXml($dsn).'"/>'."\n";
        } else {
            $xml .= '        <!-- FreeSWITCH will use its default SQLite database for this module. -->'."\n";
        }

        $xml .= '      </settings>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Build Sofia configuration XML from global config and tenant profiles.
     */
    private function buildSofiaConfigurationXml(bool $includeAllProfiles = false): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="sofia.conf" description="Sofia Endpoint">'."\n";
        $xml .= '      <global_settings>'."\n";

        foreach ($this->sofiaGlobalSettings() as $name => $value) {
            $xml .= '        <param name="'.$this->escapeXml($name).'" value="'.$this->escapeXml($value).'"/>'."\n";
        }

        $xml .= '      </global_settings>'."\n";
        $xml .= '      <profiles>'."\n";

        $tenantId = $this->tenantManager->getTenantId();

        // Include all enabled profiles. When a specific tenant is resolved
        // from a domain, include that tenant's profiles. When no tenant is
        // resolved, include all profiles. This ensures gateways registered
        // on other tenants sharing the same SIP domain are available to
        // FreeSWITCH (e.g. an emergency gateway on a load-test tenant
        // sharing the production IP).
        /** @var Collection<int, SipProfile> $profiles */
        $profiles = SipProfile::withoutGlobalScope('tenant')
            ->where('enabled', true)
            ->orderBy('name')
            ->get();

        if ($profiles->isEmpty()) {
            $xml .= '        <!-- No tenant domain resolved for Sofia profiles. -->'."\n";
        }

        foreach ($profiles as $profile) {
            $xml .= $this->indentXml($this->sipProfileService->generateConfig($profile), 8);
        }

        $xml .= '      </profiles>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Return Sofia global settings keyed by FreeSWITCH param name.
     *
     * @return array<string, string>
     */
    private function sofiaGlobalSettings(): array
    {
        $settings = [
            'log-level' => config('freeswitch.sofia.log_level', '0'),
            'auto-restart' => config('freeswitch.sofia.auto_restart', true),
            'debug-presence' => config('freeswitch.sofia.debug_presence', false),
            'capture-server' => config('freeswitch.sofia.capture_server', ''),
            'inbound-reg-in-new-thread' => config('freeswitch.sofia.inbound_reg_in_new_thread', true),
            'max-reg-threads' => config('freeswitch.sofia.max_reg_threads', 8),
        ];

        return collect($settings)
            ->map(fn (mixed $value): string => $this->freeSwitchScalarValue($value))
            ->all();
    }

    /**
     * Convert PHP config scalars to FreeSWITCH-compatible XML values.
     */
    private function freeSwitchScalarValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    /**
     * Indent generated XML fragments.
     */
    private function indentXml(string $xml, int $spaces): string
    {
        $padding = str_repeat(' ', $spaces);

        return collect(explode("\n", $xml))
            ->map(fn (string $line): string => $padding.$line)
            ->implode("\n")."\n";
    }

    /**
     * Build IVR configuration XML from tenant IVR menu data.
     *
     * Each enabled IVR menu becomes a FreeSWITCH <menu> entry with
     * greeting, digit length, timeout, max failures, and digit-action
     * bindings from the menu's options.
     */
    private function buildIvrConfigurationXml(bool $includeAllMenus = false): string
    {
        $tenantId = $this->tenantManager->getTenantId();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="ivr.conf" description="IVR menus">'."\n";
        $xml .= '      <menus>'."\n";

        /** @var Collection<int, IvrMenu> $menus */
        $menus = IvrMenu::withoutGlobalScope('tenant')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            // Fail closed: with no tenant context and no include-all flag, no menus are served.
            ->when($tenantId === null && ! $includeAllMenus, fn ($query) => $query->whereRaw('1 = 0'))
            ->where('enabled', true)
            ->with(['options', 'mediaAsset'])
            ->orderBy('name')
            ->get();

        foreach ($menus as $menu) {
            $safeName = $this->escapeXml($menu->name);
            $greeting = $this->managedGreetingPath($menu->mediaAsset?->id, $menu->greeting);
            $digitLen = $menu->digit_length > 0 ? $menu->digit_length : 1;
            // FreeSWITCH expects the IVR menu timeout in milliseconds.
            $timeout = ($menu->timeout > 0 ? $menu->timeout : 10) * 1000;
            $maxFailures = $menu->max_failures > 0 ? $menu->max_failures : 3;

            $xml .= '        <menu name="'.$safeName.'"';
            $xml .= ' greet-long="'.$this->escapeXml($greeting).'"';
            $xml .= ' digit-len="'.$digitLen.'"';
            $xml .= ' timeout="'.$timeout.'"';
            $xml .= ' max-failures="'.$maxFailures.'">'."\n";

            foreach ($menu->options as $option) {
                if (! $option->enabled) {
                    continue;
                }

                $safeDigit = $this->escapeXml($option->digit);
                $safeAction = $this->escapeXml($option->action);
                $safeData = $option->action_data !== null
                    ? $this->escapeXml($option->action_data)
                    : '';

                $xml .= '          <entry action="menu-exec-app"';
                $xml .= ' digits="'.$safeDigit.'"';
                $xml .= ' param="'.$safeAction;
                if ($safeData !== '') {
                    $xml .= ' '.$safeData;
                }
                $xml .= '"/>'."\n";
            }

            $xml .= '        </menu>'."\n";
        }

        if ($menus->isEmpty()) {
            $xml .= '        <!-- No enabled IVR menus for this tenant. -->'."\n";
        }

        $xml .= '      </menus>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /** Resolve a local managed greeting and omit missing media from FreeSWITCH XML. */
    private function managedGreetingPath(?string $mediaAssetId, ?string $legacyPath): string
    {
        if ($mediaAssetId !== null) {
            try {
                return $this->mediaStorage->resolveLocalPath($mediaAssetId) ?? '';
            } catch (\RuntimeException) {
                return '';
            }
        }

        return $legacyPath ?? '';
    }

    /**
     * Build conference configuration XML from tenant conference data.
     */
    private function buildConferenceConfigurationXml(bool $includeAllConferences, string $conferenceName): string
    {
        $tenantId = $this->tenantManager->getTenantId();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="conference.conf" description="Conference rooms">'."\n";
        $xml .= '      <profiles>'."\n";

        // A native room lookup supplies its runtime name. Use that room's settings
        // while returning the profile name requested by the dialplan argument.
        $roomId = str_starts_with($conferenceName, 'conference_') ? substr($conferenceName, strlen('conference_')) : null;

        /** @var Collection<int, Conference> $conferences */
        $conferences = Conference::withoutGlobalScope('tenant')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            // Fail closed: with no tenant context and no include-all flag, no conferences are served.
            ->when($tenantId === null && ! $includeAllConferences, fn ($query) => $query->whereRaw('1 = 0'))
            ->when($roomId !== null, fn ($query) => $query->whereKey($roomId))
            ->where('enabled', true)
            ->orderBy('name')
            ->get();

        foreach ($conferences as $conf) {
            $safeProfile = $this->escapeXml($conf->profile ?? 'default');
            $safeName = $roomId === null ? $this->escapeXml($conf->name) : $safeProfile;
            $maxMembers = $conf->max_members > 0 ? $conf->max_members : 50;

            $xml .= '        <profile name="'.$safeName.'">'."\n";
            $xml .= '          <param name="conference-profile" value="'.$safeProfile.'"/>'."\n";
            $xml .= '          <param name="max-members" value="'.$maxMembers.'"/>'."\n";

            if ($conf->pin !== null && $conf->pin !== '') {
                $xml .= '          <param name="pin" value="'.$this->escapeXml($conf->pin).'"/>'."\n";
            }

            $xml .= '        </profile>'."\n";
        }

        if ($conferences->isEmpty()) {
            $xml .= '        <!-- No enabled conference rooms for this tenant. -->'."\n";
        }

        $xml .= '      </profiles>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Build call center configuration XML from tenant queue data.
     */
    private function buildCallCenterConfigurationXml(bool $includeAllQueues = false): string
    {
        $tenantId = $this->tenantManager->getTenantId();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="callcenter.conf" description="Call Center">'."\n";

        $moduleDsn = $this->freeSwitchModuleDatabaseDsn();
        if ($moduleDsn !== null) {
            $xml .= '      <settings>'."\n";
            $xml .= '        <param name="odbc-dsn" value="'.$this->escapeXml($moduleDsn).'"/>'."\n";
            $xml .= '      </settings>'."\n";
        }

        $xml .= '      <queues>'."\n";

        /** @var Collection<int, Queue> $queues */
        $queues = Queue::withoutGlobalScope('tenant')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            // Fail closed: with no tenant context and no include-all flag, no queues are served.
            ->when($tenantId === null && ! $includeAllQueues, fn ($query) => $query->whereRaw('1 = 0'))
            ->where('enabled', true)
            ->orderBy('name')
            ->get();

        foreach ($queues as $queue) {
            $safeName = $this->escapeXml($queue->runtimeName());
            $safeStrategy = $this->escapeXml($queue->strategy ?? 'longest-idle-agent');
            $timeout = $queue->timeout > 0 ? $queue->timeout : 30;
            $moh = $queue->music_on_hold ?? '';

            $xml .= '        <queue name="'.$safeName.'">'."\n";
            $xml .= '          <param name="strategy" value="'.$safeStrategy.'"/>'."\n";
            $xml .= '          <param name="moh-sound" value="'.$this->escapeXml($moh).'"/>'."\n";
            $xml .= '          <param name="timeout" value="'.$timeout.'"/>'."\n";
            $xml .= '        </queue>'."\n";
        }

        if ($queues->isEmpty()) {
            $xml .= '        <!-- No enabled call center queues for this tenant. -->'."\n";
        }

        $xml .= '      </queues>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Build voicemail.conf dynamically when an external FreeSWITCH DB DSN is active.
     *
     * Leaves SQLite setups on the static voicemail.conf.xml file so custom disk
     * templates/settings continue to apply untouched.
     */
    private function buildVoicemailConfigurationXml(): string
    {
        $dsn = $this->freeSwitchModuleDatabaseDsn();

        if ($dsn === null) {
            return $this->buildPlaceholderConfigurationXml('name', 'voicemail.conf');
        }

        $params = [
            'odbc-dsn' => $dsn,
            'file-extension' => 'wav',
            'terminator-key' => '#',
            'max-login-attempts' => '3',
            'digit-timeout' => '10000',
            'min-record-len' => '3',
            'max-record-len' => '300',
            'max-retries' => '3',
            'tone-spec' => '%(1000, 0, 640)',
            'callback-dialplan' => 'XML',
            'callback-context' => 'default',
            'play-new-messages-key' => '1',
            'play-saved-messages-key' => '2',
            'login-keys' => '0',
            'main-menu-key' => '0',
            'config-menu-key' => '5',
            'record-greeting-key' => '1',
            'choose-greeting-key' => '2',
            'change-pass-key' => '6',
            'record-name-key' => '3',
            'record-file-key' => '3',
            'listen-file-key' => '1',
            'save-file-key' => '2',
            'delete-file-key' => '7',
            'undelete-file-key' => '8',
            'email-key' => '4',
            'pause-key' => '0',
            'restart-key' => '1',
            'ff-key' => '6',
            'rew-key' => '4',
            'skip-greet-key' => '#',
            'previous-message-key' => '1',
            'next-message-key' => '3',
            'skip-info-key' => '*',
            'repeat-message-key' => '0',
            'record-silence-threshold' => '200',
            'record-silence-hits' => '2',
            'web-template-file' => 'web-vm.tpl',
            'db-password-override' => 'false',
            'allow-empty-password-auth' => 'true',
            'operator-extension' => 'operator XML default',
            'operator-key' => '9',
            'vmain-extension' => 'vmain XML default',
            'vmain-key' => '*',
        ];

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="voicemail.conf" description="Voicemail">'."\n";
        $xml .= '      <settings/>'."\n";
        $xml .= '      <profiles>'."\n";
        $xml .= '        <profile name="default">'."\n";

        foreach ($params as $name => $value) {
            $xml .= '          <param name="'.$this->escapeXml($name).'" value="'.$this->escapeXml($value).'"/>'."\n";
        }

        $xml .= '          <email>'."\n";
        $xml .= '            <param name="template-file" value="voicemail.tpl"/>'."\n";
        $xml .= '            <param name="notify-template-file" value="notify-voicemail.tpl"/>'."\n";
        $xml .= '            <param name="date-fmt" value="%A, %B %d %Y, %I %M %p"/>'."\n";
        $xml .= '            <param name="email-from" value="${voicemail_account}@${voicemail_domain}"/>'."\n";
        $xml .= '          </email>'."\n";
        $xml .= '        </profile>'."\n";
        $xml .= '      </profiles>'."\n";
        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Build music-on-hold stream configuration for packaged FreeSWITCH media.
     *
     * FreeSWITCH sound packages install the default music files under
     * $${sounds_dir}/music/{rate}. Queues can then reference
     * local_stream://moh or a rate-specific stream.
     */
    private function buildLocalStreamConfigurationXml(): string
    {
        $streams = [
            'default' => ['rate' => 8000, 'interval' => 20],
            'moh/8000' => ['rate' => 8000, 'interval' => 20],
            'moh/16000' => ['rate' => 16000, 'interval' => 20],
            'moh/32000' => ['rate' => 32000, 'interval' => 20],
            // 48 kHz uses a shorter 10 ms packet interval to keep RTP frames within the default size.
            'moh/48000' => ['rate' => 48000, 'interval' => 10],
        ];

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <configuration name="local_stream.conf" description="Local Stream">'."\n";

        foreach ($streams as $name => $settings) {
            $rate = $settings['rate'];

            $xml .= '      <directory name="'.$this->escapeXml($name).'" path="$${sounds_dir}/music/'.$rate.'">'."\n";
            $xml .= '        <param name="rate" value="'.$rate.'"/>'."\n";
            $xml .= '        <param name="shuffle" value="true"/>'."\n";
            $xml .= '        <param name="channels" value="1"/>'."\n";
            $xml .= '        <param name="interval" value="'.$settings['interval'].'"/>'."\n";
            $xml .= '        <param name="timer-name" value="soft"/>'."\n";
            $xml .= '      </directory>'."\n";
        }

        $xml .= '    </configuration>'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Build placeholder configuration XML for unsupported configuration files.
     *
     * Only returned for configs that are intentionally deferred (acl.conf,
     * modules.conf, cdr_csv.conf). Configs with enough module data (ivr.conf,
     * conference.conf, callcenter.conf) have dedicated generators.
     */
    private function buildPlaceholderConfigurationXml(string $keyName, string $keyValue): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<document type="freeswitch/xml">'."\n";
        $xml .= '  <section name="configuration">'."\n";
        $xml .= '    <!-- Configuration for '.$this->escapeXml($keyName).'='.$this->escapeXml($keyValue).' will be served dynamically -->'."\n";
        $xml .= '  </section>'."\n";
        $xml .= '</document>';

        return $xml;
    }

    /**
     * Resolve the requested FreeSWITCH configuration file name.
     */
    private function resolveConfigurationName(string $keyName, string $keyValue): string
    {
        if ($keyName === 'name' && $keyValue !== '') {
            return $keyValue;
        }

        return $keyName;
    }

    /**
     * Get the configured FreeSWITCH database driver.
     */
    private function freeSwitchDatabaseDriver(): string
    {
        return FreeSwitchDatabaseDsn::driver();
    }

    /**
     * Get the DSN used by FreeSWITCH core database settings.
     */
    private function freeSwitchDatabaseDsn(): ?string
    {
        return FreeSwitchDatabaseDsn::coreDsn();
    }

    /**
     * Get the DSN used by FreeSWITCH module odbc-dsn parameters.
     */
    private function freeSwitchModuleDatabaseDsn(): ?string
    {
        return FreeSwitchDatabaseDsn::moduleDsn();
    }

    /**
     * Return a nullable string config value, treating blank strings as null.
     */
    private function nullableConfigString(string $key): ?string
    {
        $value = config($key);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }

    /**
     * Return a FreeSWITCH-compatible boolean string for a config value.
     */
    private function booleanConfigValue(string $key): string
    {
        return config($key, false) ? 'true' : 'false';
    }

    /**
     * Return a nullable FreeSWITCH-compatible boolean string for optional config.
     */
    private function nullableConfigBoolean(string $key): ?string
    {
        $value = config($key);

        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
    }
}
