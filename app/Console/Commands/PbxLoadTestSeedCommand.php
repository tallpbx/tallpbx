<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Services\DialplanContext;
use App\Services\TenantDefaultsService;
use App\Support\RoutingCacheVersion;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\CallBlocks\Models\CallBlock;
use Modules\CallCenters\Models\Queue;
use Modules\CallForwards\Models\CallForward;
use Modules\Conferences\Models\Conference;
use Modules\Emergency\Models\Emergency;
use Modules\Extensions\Models\Extension;
use Modules\FeatureCodes\Models\FeatureCode;
use Modules\FollowMe\Models\FollowMe;
use Modules\Gateways\Models\Gateway;
use Modules\InboundRoutes\Models\InboundRoute;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\OutboundRoutes\Models\OutboundRoute;
use Modules\RingGroups\Models\RingGroup;
use Modules\RingGroups\Models\RingGroupExtension;
use Modules\SipAccounts\Models\SipAccount;
use Modules\TimeConditions\Models\TimeCondition;
use Modules\Voicemails\Models\Voicemail;

/**
 * Creates repeatable tenant, extension, route, gateway, and SIPp test data.
 *
 * The generated records exercise internal, inbound, and outbound dialplan
 * XML paths without touching real tenant data. Use --reset to recreate only
 * the named synthetic tenant.
 */
#[Signature('pbx:load-test:seed
    {--tenant=load-test-beta : Synthetic tenant slug to create or update}
    {--domain= : SIP realm/domain for the synthetic tenant (defaults to FS_DEFAULT_SIP_REALM)}
    {--extensions=20 : Number of extensions and SIP accounts to create}
    {--start=2000 : First extension number in the generated range}
    {--password=LoadTest1234 : Password assigned to every generated SIP account}
    {--sipp-host=127.0.0.1 : SIPp UAS host used by the simulated outbound gateway}
    {--sipp-port=5088 : SIPp UAS port used by the simulated outbound gateway}
    {--output=storage/app/load-tests/sipp-users.csv : CSV path written for SIPp injection}
    {--include-media-fixtures : Seed queue and IVR destinations used by optional SIPp/RTP media-flow validation}
    {--include-ivr-fixtures : Seed the announcement and interactive IVRs for functional SIP validation}
    {--ivr-queue-digit=1 : Map the synthetic interactive IVR queue to this digit for the positive or negative control}
    {--include-extended-fixtures : Seed ring groups, voicemail, call-forwards, time-conditions, follow-me, conferences, emergency, and call-blocks for extended SIPp scenario coverage}
    {--reset : Delete the synthetic tenant before recreating it}')]
#[Description('Create repeatable PBX data and SIPp CSV credentials for beta call-load testing')]
class PbxLoadTestSeedCommand extends Command
{
    private const string FIXTURE_STATE_KEY = 'pbx_load_test.fixtures';

    private const string TENANT_NAME = 'PBX Load Test';

    private const string OUTBOUND_FIXTURE_DESCRIPTION = 'Synthetic SIPp UAS gateway for outbound load tests.';

    private const string EMERGENCY_FIXTURE_DESCRIPTION = 'Synthetic emergency gateway for SIPp 911 validation.';

    private const array MEDIA_FIXTURE_MODELS = [Queue::class, IvrMenu::class];

    private const array EXTENDED_FIXTURE_MODELS = [
        RingGroup::class, Voicemail::class, CallForward::class, TimeCondition::class,
        FollowMe::class, Conference::class, Emergency::class, Gateway::class, CallBlock::class,
    ];

    /**
     * Create repeatable tenant, extension, route, and SIPp credential data.
     */
    public function handle(TenantDefaultsService $tenantDefaults, DialplanContext $dialplanContext): int
    {
        $slug = $this->stringOption('tenant');

        // A literal realm default silently seeds a tenant whose SIP domain
        // does not match the PBX host, so every REGISTER is rejected. Resolve
        // the operator's value or the configured realm, and fail loudly when
        // neither exists.
        $domain = trim((string) ($this->option('domain') ?? ''));

        if ($domain === '') {
            $domain = trim((string) config('freeswitch.default_sip_realm'));
        }

        if ($domain === '') {
            $this->error('No SIP realm is available. Pass --domain=<realm> or set FS_DEFAULT_SIP_REALM.');

            return self::FAILURE;
        }

        $extensionCount = $this->integerOption('extensions', minimum: 2, maximum: 10000);
        $start = $this->integerOption('start', minimum: 100, maximum: 999999);
        $password = $this->stringOption('password');
        $sippHost = $this->stringOption('sipp-host');
        $sippPort = $this->integerOption('sipp-port', minimum: 1, maximum: 65535);
        $output = $this->stringOption('output');
        $includeIvrFixtures = (bool) $this->option('include-ivr-fixtures');
        $includeMediaFixtures = $includeIvrFixtures || (bool) $this->option('include-media-fixtures');
        $ivrQueueDigit = $includeIvrFixtures ? (string) $this->integerOption('ivr-queue-digit', minimum: 0, maximum: 9) : null;
        $includeExtendedFixtures = (bool) $this->option('include-extended-fixtures');

        foreach ($includeIvrFixtures ? [2600, 2601] : ($includeMediaFixtures ? [2600] : []) as $number) {
            if ($number >= $start && $number < $start + $extensionCount) {
                $this->error("The requested SIP extension range overlaps IVR fixture {$number}.");

                return self::FAILURE;
            }
        }

        $reset = (bool) $this->option('reset');
        $summary = DB::transaction(function () use ($slug, $domain, $extensionCount, $start, $password, $sippHost, $sippPort, $includeMediaFixtures, $ivrQueueDigit, $includeExtendedFixtures, $tenantDefaults, $dialplanContext, $reset): ?array {
            $tenant = Tenant::where('slug', $slug)->lockForUpdate()->first();
            $state = $tenant ? Setting::forTenant($tenant->id)->where('key', self::FIXTURE_STATE_KEY)->first() : null;

            if ($tenant && ! $state) {
                if (! $this->isLegacyLoadTestTenant($tenant)) {
                    $this->error("Tenant [{$slug}] already exists and does not belong to the load-test seeder.");

                    return null;
                }

                if (! $reset && Gateway::withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenant->id)
                    ->where('name', 'emergency')
                    ->where('description', self::EMERGENCY_FIXTURE_DESCRIPTION)
                    ->exists()) {
                    $this->error("Load-test tenant [{$slug}] has legacy extended fixtures without ownership records. Use a fresh test tenant or --reset this synthetic tenant.");

                    return null;
                }
            }

            if ($tenant && $reset) {
                $tenant->delete();
                $tenant = null;
                $state = null;
            }

            $tenant ??= new Tenant(['slug' => $slug]);
            $tenant->fill(['name' => self::TENANT_NAME, 'enabled' => true])->save();
            $fixtures = $state ? json_decode($state->value, true, flags: JSON_THROW_ON_ERROR) : ['media' => [], 'extended' => []];
            $fixtures['ivr'] ??= [];

            /** @var TenantDomain $tenantDomain */
            $tenantDomain = TenantDomain::updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'domain' => $domain,
                    'purpose' => 'sip_realm',
                ],
                ['enabled' => true],
            );

            $defaults = $tenantDefaults->provision($tenant);
            $extensionNumbers = $this->extensionNumbers($start, $extensionCount);

            foreach ($extensionNumbers as $number) {
                /** @var Extension $extension */
                $extension = Extension::withoutGlobalScope('tenant')->updateOrCreate(
                    [
                        'tenant_id' => $tenant->id,
                        'extension_number' => $number,
                    ],
                    [
                        'display_name' => "Load Test {$number}",
                        'voicemail_enabled' => false,
                        'enabled' => true,
                    ],
                );

                SipAccount::withoutGlobalScope('tenant')->updateOrCreate(
                    [
                        'tenant_id' => $tenant->id,
                        'auth_username' => $number,
                    ],
                    [
                        'extension_id' => $extension->id,
                        'tenant_domain_id' => $tenantDomain->id,
                        'identity_mode' => 'domain_username',
                        'auth_password' => $password,
                        'global_auth_key' => "domain:{$tenantDomain->id}:{$number}",
                        'user_context' => $dialplanContext->internal((string) $tenant->id),
                        'enabled' => true,
                    ],
                );
            }

            InboundRoute::withoutGlobalScope('tenant')->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'destination_number' => '15551230000',
                ],
                [
                    'name' => 'SIPp inbound DID to first extension',
                    'action' => 'bridge',
                    'action_data' => "user/{$extensionNumbers[0]}@{$domain}",
                    'priority' => 10,
                    'enabled' => true,
                ],
            );

            /** @var Gateway $gateway */
            $gateway = Gateway::withoutGlobalScope('tenant')->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'name' => 'sipp-load-uac',
                ],
                [
                    'description' => self::OUTBOUND_FIXTURE_DESCRIPTION,
                    'host' => $sippHost,
                    'port' => $sippPort,
                    'username' => null,
                    'password' => null,
                    'realm' => null,
                    'proxy' => "{$sippHost}:{$sippPort}",
                    'register' => false,
                    'context' => $dialplanContext->public((string) $tenant->id),
                    'profile' => 'external',
                    'settings' => ['register' => 'false'],
                    'enabled' => true,
                ],
            );

            OutboundRoute::withoutGlobalScope('tenant')->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'name' => 'SIPp outbound 9-prefix',
                ],
                [
                    'dial_pattern' => '9(\d{10})',
                    'gateway_id' => null,
                    'gateway' => "sofia/external/\$1@{$sippHost}:{$sippPort}",
                    'caller_id_name' => 'PBX Load Test',
                    'caller_id_number' => $extensionNumbers[0],
                    'priority' => 90,
                    'enabled' => true,
                ],
            );

            if ($includeMediaFixtures) {
                $queue = $this->seedMediaFixtures($tenant->id, $fixtures['media']);
                if ($ivrQueueDigit !== null) {
                    $this->seedInteractiveIvr($tenant->id, $fixtures['ivr'], $queue, $ivrQueueDigit);
                }
            } else {
                $this->clearFixtures($tenant->id, $fixtures['media'], self::MEDIA_FIXTURE_MODELS);
            }
            if ($ivrQueueDigit === null) {
                $this->clearFixtures($tenant->id, $fixtures['ivr'], [IvrMenu::class]);
            }

            if ($includeExtendedFixtures) {
                $this->seedExtendedFixtures($tenant->id, $extensionNumbers, $sippHost, $sippPort, $fixtures['extended']);
            } else {
                $this->clearFixtures($tenant->id, $fixtures['extended'], self::EXTENDED_FIXTURE_MODELS);
            }

            Setting::updateOrCreate(
                ['tenant_id' => $tenant->id, 'key' => self::FIXTURE_STATE_KEY],
                ['type' => 'json', 'value' => json_encode($fixtures, JSON_THROW_ON_ERROR)],
            );

            return [
                'tenant' => $tenant,
                'domain' => $tenantDomain,
                'defaults' => $defaults,
                'extension_numbers' => $extensionNumbers,
            ];
        });

        if ($summary === null) {
            return self::FAILURE;
        }

        /** @var Tenant $tenant */
        $tenant = $summary['tenant'];

        // Invalidate cached dialplan/contributor XML immediately so subsequent
        // capacity or functional runs never observe stale extended routing rules.
        RoutingCacheVersion::bump($tenant->id);

        $this->writeSippCsv($output, $summary['extension_numbers'], $password, $domain);

        $this->components->info('PBX load-test data is ready.');
        $this->components->twoColumnDetail('Tenant', "{$tenant->name} ({$tenant->slug}, id {$tenant->id})");
        $this->components->twoColumnDetail('SIP realm', $domain);
        $this->components->twoColumnDetail('Extensions', (string) count($summary['extension_numbers']));
        $this->components->twoColumnDetail('Media fixtures', $includeMediaFixtures ? 'yes' : 'no');
        if ($includeIvrFixtures) {
            $this->components->twoColumnDetail('Interactive IVR queue digit', $ivrQueueDigit);
        }
        $this->components->twoColumnDetail('Extended fixtures', $includeExtendedFixtures ? 'yes' : 'no');
        $this->components->twoColumnDetail('SIPp CSV', $this->resolveOutputPath($output));

        return self::SUCCESS;
    }

    /**
     * Read a required string option.
     */
    private function stringOption(string $name): string
    {
        $value = $this->option($name);

        if (! is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException("The [{$name}] option must be a non-empty string.");
        }

        return trim($value);
    }

    /**
     * Read a bounded integer option.
     */
    private function integerOption(string $name, int $minimum, int $maximum): int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT);

        if (! is_int($value) || $value < $minimum || $value > $maximum) {
            throw new \InvalidArgumentException("The [{$name}] option must be between {$minimum} and {$maximum}.");
        }

        return $value;
    }

    /**
     * Return the generated extension range.
     *
     * @return array<int, string>
     */
    private function extensionNumbers(int $start, int $count): array
    {
        return array_map(
            fn (int $offset): string => (string) ($start + $offset),
            range(0, $count - 1),
        );
    }

    /**
     * Resolve the CSV output path to an absolute one.
     *
     * The load-test orchestrator passes an absolute path, while interactive
     * callers usually pass a path relative to the application root. Prefixing
     * an absolute path with base_path() again writes the file inside a bogus
     * <app>/var/www/... tree that the SIPp runner never reads.
     */
    private function resolveOutputPath(string $path): string
    {
        $path = trim($path);

        return str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);
    }

    /**
     * Write a SIPp CSV file with caller/destination credentials.
     *
     * @param  array<int, string>  $extensionNumbers
     */
    private function writeSippCsv(string $path, array $extensionNumbers, string $password, string $domain): void
    {
        $absolutePath = $this->resolveOutputPath($path);
        $directory = dirname($absolutePath);

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $handle = fopen($absolutePath, 'w');

        if ($handle === false) {
            throw new \RuntimeException("Unable to write SIPp CSV file [{$absolutePath}].");
        }

        fwrite($handle, "SEQUENTIAL\n");
        $count = count($extensionNumbers);

        foreach ($extensionNumbers as $index => $number) {
            $destination = $extensionNumbers[($index + 1) % $count];
            fputcsv($handle, [$number, $password, $domain, $destination, $number], separator: ';');
        }

        fclose($handle);
    }

    /** Recognize a synthetic tenant created before fixture ownership was recorded. */
    private function isLegacyLoadTestTenant(Tenant $tenant): bool
    {
        return $tenant->purpose === Tenant::PURPOSE_CUSTOMER
            && $tenant->name === self::TENANT_NAME
            && Gateway::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->where('name', 'sipp-load-uac')
                ->where('description', self::OUTBOUND_FIXTURE_DESCRIPTION)
                ->exists()
            && InboundRoute::withoutGlobalScope('tenant')
                ->where('tenant_id', $tenant->id)
                ->where('destination_number', '15551230000')
                ->where('name', 'SIPp inbound DID to first extension')
                ->exists();
    }

    /**
     * Seed optional media destinations for SIPp/RTP validation.
     *
     * @param  array<class-string<Model>, string>  $owned
     */
    private function seedMediaFixtures(int $tenantId, array &$owned): Queue
    {
        $queue = $this->seedFixture(Queue::class, $tenantId, $owned,
            [
                'name' => 'load_test_moh',
            ],
            [
                'strategy' => 'ring-all',
                'timeout' => 30,
                'music_on_hold' => 'local_stream://moh',
                'enabled' => true,
            ],
        );

        $announcement = $this->seedFixture(IvrMenu::class, $tenantId, $owned,
            [
                'name' => 'load_test_announcement',
            ],
            [
                'extension' => '2600',
                'greeting' => '$${sounds_dir}/en/us/callie/ivr/8000/ivr-thank_you_for_calling.wav',
                'timeout' => 3,
                'max_failures' => 1,
                'digit_length' => 1,
                'description' => 'Synthetic announcement prompt used by optional SIPp/RTP validation.',
                'enabled' => true,
            ],
        );
        $announcement->forceFill(['legacy_name' => 'load_test_announcement'])->save();
        $announcement->options()->delete();

        return $queue;
    }

    /**
     * Own the interactive IVR separately from the benchmark announcement.
     *
     * @param  array<class-string<Model>, string>  $owned
     */
    private function seedInteractiveIvr(int $tenantId, array &$owned, Queue $queue, string $digit): void
    {
        $menu = $this->seedFixture(IvrMenu::class, $tenantId, $owned, ['name' => 'load_test_interactive'], [
            'extension' => '2601',
            'greeting' => 'silence_stream://250',
            'timeout' => 4,
            'inter_digit_timeout' => 1,
            'max_failures' => 1,
            'max_timeouts' => 1,
            'digit_length' => 1,
            'enabled' => true,
        ]);

        $menu->options()->where('digit', '!=', $digit)->delete();
        $menu->options()->updateOrCreate(['digit' => $digit], [
            'action' => 'queue',
            'action_data' => $queue->id,
            'enabled' => true,
            'return_to_menu' => false,
            'order' => 0,
        ]);
    }

    /**
     * Seed extended fixtures for comprehensive SIPp scenario coverage.
     *
     * Creates ring groups, voicemail, call forwards, time conditions, follow-me,
     * conferences, emergency config, and call blocks so that every
     * ContextWideDialplanXmlContributor module has runtime test data.
     *
     * @param  array<int, string>  $extensionNumbers
     * @param  array<class-string<Model>, string>  $owned
     */
    private function seedExtendedFixtures(int $tenantId, array $extensionNumbers, string $sippHost, int $sippPort, array &$owned): void
    {
        // Ring group: simultaneous ring to first 3 extensions
        $ringGroup = $this->seedFixture(RingGroup::class, $tenantId, $owned,
            [
                'name' => '2400',
            ],
            [
                'strategy' => 'simultaneous',
                'ring_timeout' => 30,
                'description' => 'Synthetic ring group for extended SIPp validation.',
                'enabled' => true,
            ],
        );

        // Attach first 3 extension UUIDs to the ring group
        $ringGroupExtensions = Extension::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereIn('extension_number', array_slice($extensionNumbers, 0, 3))
            ->orderBy('extension_number')
            ->get();

        foreach ($ringGroupExtensions as $index => $ext) {
            RingGroupExtension::updateOrCreate(
                [
                    'ring_group_id' => $ringGroup->id,
                    'position' => $index + 1,
                ],
                [
                    'extension_uuid' => $ext->id,
                ],
            );
        }

        RingGroupExtension::where('ring_group_id', $ringGroup->id)
            ->where('position', '>', $ringGroupExtensions->count())
            ->delete();

        // Voicemail mailbox for the 4th extension (index 3)
        $vmExtension = $extensionNumbers[3] ?? $extensionNumbers[0];
        $this->seedFixture(Voicemail::class, $tenantId, $owned,
            [
                'voicemail_id' => $vmExtension,
            ],
            [
                'mailbox' => $vmExtension,
                'name' => "Load Test VM {$vmExtension}",
                'password' => '1234',
                'email' => null,
                'greeting_message' => null,
                'require_password' => false,
                'forward_to_email' => false,
                'delete_after_email' => false,
                'enabled' => true,
            ],
        );

        // Unconditional call forward: extension 2001 → 2000
        $cfExt = Extension::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('extension_number', $extensionNumbers[1] ?? '2001')
            ->first();

        if ($cfExt) {
            $this->seedFixture(CallForward::class, $tenantId, $owned,
                [
                    'extension_uuid' => $cfExt->id,
                    'forward_type' => 'unconditional',
                ],
                [
                    'destination' => $extensionNumbers[0] ?? '2000',
                    'ring_timeout' => 20,
                    'enabled' => true,
                ],
            );
        }

        // Always-match time condition → extension 2000
        $this->seedFixture(TimeCondition::class, $tenantId, $owned,
            [
                'name' => '2401',
            ],
            [
                'timezone' => null,
                'weekdays' => 'mon,tue,wed,thu,fri,sat,sun',
                'start_time' => '00:00',
                'end_time' => '23:59',
                'destination_on_match' => $extensionNumbers[0] ?? '2000',
                'destination_on_no_match' => null,
                'enabled' => true,
            ],
        );

        // Follow-me: extension 2002 → external number
        $this->seedFixture(FollowMe::class, $tenantId, $owned,
            [
                'name' => 'load_test_follow_me',
            ],
            [
                'extension' => $extensionNumbers[2] ?? '2002',
                'destination' => 'sofia/external/15551234567',
                'ring_timeout' => 20,
                'enabled' => true,
            ],
        );

        // Conference room
        $this->seedFixture(Conference::class, $tenantId, $owned,
            [
                'name' => '2500',
            ],
            [
                'profile' => 'default',
                'pin' => null,
                'max_members' => 10,
                'enabled' => true,
            ],
        );

        // Emergency config
        $this->seedFixture(Emergency::class, $tenantId, $owned,
            [
                'caller_id' => '15551239876',
            ],
            [
                'address' => '123 Main St, Anytown, CA 90210',
                'latitude' => '34.0522',
                'longitude' => '-118.2437',
            ],
        );

        // Gateway for emergency routing — FreeSWITCH needs a gateway named
        // 'emergency' on the external profile to route 911/112 calls.
        $this->seedFixture(Gateway::class, $tenantId, $owned,
            [
                'name' => 'emergency',
            ],
            [
                'description' => self::EMERGENCY_FIXTURE_DESCRIPTION,
                'host' => $sippHost,
                'port' => $sippPort,
                'username' => null,
                'password' => null,
                'realm' => null,
                'proxy' => "{$sippHost}:{$sippPort}",
                'register' => false,
                'context' => "tenant_{$tenantId}_public",
                'profile' => 'external',
                'settings' => ['register' => 'false'],
                'enabled' => true,
            ],
        );

        // Call block: reject numbers starting with 15550000
        $this->seedFixture(CallBlock::class, $tenantId, $owned,
            [
                'name' => 'load_test_block_inbound',
            ],
            [
                'caller_id_number' => '^15550000\\d{3}$',
                'description' => 'Synthetic call block rule for extended SIPp validation.',
                'enabled' => true,
            ],
        );

        // Feature code: *98 for voicemail access (lookup by tenant+code to avoid unique constraint)
        FeatureCode::withoutGlobalScope('tenant')->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'code' => '*98',
            ],
            [
                'name' => 'voicemail_access',
                'application' => 'voicemail',
                'application_data' => 'check',
                'description' => 'Synthetic voicemail access feature code for SIPp validation.',
                'enabled' => true,
            ],
        );
    }

    /**
     * Create or update an optional record owned by this tenant's load-test seeder.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @param  array<class-string<Model>, string>  $owned
     * @param  array<string, mixed>  $identity
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    private function seedFixture(string $model, int $tenantId, array &$owned, array $identity, array $attributes): Model
    {
        $id = $owned[$model] ?? null;
        $query = $model::withoutGlobalScope('tenant')->where('tenant_id', $tenantId);
        $existing = (clone $query)->where($identity)->first();

        if ($existing && (string) $existing->getKey() !== $id) {
            throw new \RuntimeException("The load-test seeder cannot overwrite an unowned {$existing->getTable()} record for tenant {$tenantId}.");
        }

        $fixture = ($id !== null ? $query->find($id) : null) ?? new $model;
        $fixture->fill(['tenant_id' => $tenantId, ...$identity, ...$attributes])->save();
        $owned[$model] = (string) $fixture->getKey();

        return $fixture;
    }

    /**
     * @param  array<class-string<Model>, string>  $owned
     * @param  list<class-string<Model>>  $models
     */
    private function clearFixtures(int $tenantId, array &$owned, array $models): void
    {
        foreach ($models as $model) {
            if (isset($owned[$model])) {
                $model::withoutGlobalScope('tenant')
                    ->where('tenant_id', $tenantId)
                    ->whereKey($owned[$model])
                    ->delete();
            }
        }

        $owned = [];
    }
}
