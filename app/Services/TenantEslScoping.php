<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\TenantDomain;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Modules\Bridges\Models\Bridge;
use Modules\CallCenters\Models\Queue;
use Modules\Conferences\Models\Conference;
use Modules\Extensions\Models\Extension;
use Modules\SipAccounts\Models\SipAccount;

/**
 * Scopes FreeSWITCH ESL list data to a tenant.
 *
 * Channels are attributed by their dialplan context (tenant_{id}_internal
 * or tenant_{id}_public — the AGENTS.md primary discriminator). Lists whose
 * output carries no context uses managed runtime identities where available.
 * Registrations are attributed through
 * SIP accounts, disambiguating ambiguous usernames by domain and failing
 * closed when a domain is shared. A null tenant id (admin) disables
 * filtering.
 */
class TenantEslScoping
{
    /**
     * Create the scoper, which needs dialplan context parsing to recognise tenants.
     */
    public function __construct(private readonly DialplanContext $dialplanContext) {}

    /**
     * Keep only channels whose context belongs to the tenant.
     *
     * @param  array<int, array<string, mixed>>  $channels
     * @return array<int, array<string, mixed>>
     */
    public function filterChannelsByContext(array $channels, ?int $tenantId): array
    {
        if ($tenantId === null) {
            return $channels;
        }

        return array_values(array_filter(
            $channels,
            fn (array $channel): bool => $this->dialplanContext->parseTenantId((string) ($channel['context'] ?? '')) === (string) $tenantId
        ));
    }

    /**
     * Check UUID-named rooms by owner. Unmanaged rooms use the existing name
     * and member matching rules.
     *
     * @param  array<int, array<string, mixed>>  $conferences
     * @return array<int, array<string, mixed>>
     */
    public function filterConferencesByTenant(array $conferences, ?int $tenantId): array
    {
        $labels = $this->runtimeLabels($conferences, 'bridge_', Bridge::class, 'bridge_name', $tenantId)
            + $this->runtimeLabels($conferences, 'conference_', Conference::class, 'name', $tenantId);
        $names = $tenantId === null ? [] : $this->conferenceNames($tenantId);
        $extensions = $tenantId === null ? [] : $this->extensionNumbers($tenantId);

        $visible = [];
        foreach ($conferences as $conference) {
            $name = $conference['name'];
            if (isset($labels[$name])) {
                $visible[] = $conference + ['display_name' => $labels[$name]];
            } elseif ($tenantId === null || (
                $this->runtimeId($name, 'bridge_') === null && $this->runtimeId($name, 'conference_') === null
                && (in_array($name, $names, true)
                    || array_any($conference['members_list'] ?? [], fn (array $member): bool => in_array($member['caller_id'], $extensions, true)))
            )) {
                $visible[] = $conference;
            }
        }

        return $visible;
    }

    /**
     * Keep managed queues owned by the tenant, or all queues for an admin.
     *
     * @param  array<int, array<string, mixed>>  $queues
     * @return array<int, array<string, mixed>>
     */
    public function filterQueuesByTenant(array $queues, ?int $tenantId): array
    {
        $labels = $this->runtimeLabels($queues, 'queue_', Queue::class, 'name', $tenantId);
        $visible = [];

        foreach ($queues as $queue) {
            if (isset($labels[$queue['name']])) {
                $visible[] = $queue + ['display_name' => $labels[$queue['name']]];
            } elseif ($tenantId === null) {
                $visible[] = $queue;
            }
        }

        return $visible;
    }

    /**
     * Keep agents whose extension (the part before @) belongs to the tenant.
     * A null tenant id (admin) returns everything unchanged.
     *
     * @param  array<int, array<string, mixed>>  $agents
     * @return array<int, array<string, mixed>>
     */
    public function filterAgentsByTenant(array $agents, ?int $tenantId): array
    {
        if ($tenantId === null) {
            return $agents;
        }

        $extensions = $this->extensionNumbers($tenantId);

        return array_values(array_filter(
            $agents,
            fn (array $agent): bool => in_array(explode('@', (string) $agent['agent'], 2)[0], $extensions, true)
        ));
    }

    /**
     * Keep registrations whose user identity belongs to the tenant.
     *
     * A username matching exactly one tenant matches it. An ambiguous
     * username additionally requires the registration domain to resolve
     * to exactly one tenant and equal the current one; shared domains
     * fail closed (excluded everywhere). A null tenant id (admin) returns
     * everything unchanged.
     *
     * @param  array<int, array<string, mixed>>  $registrations
     * @return array<int, array<string, mixed>>
     */
    public function filterRegistrationsByTenant(array $registrations, ?int $tenantId): array
    {
        if ($tenantId === null) {
            return $registrations;
        }

        return array_values(array_filter(
            $registrations,
            fn (array $registration): bool => $this->registrationBelongsToTenant(
                (string) $registration['user'],
                $tenantId
            )
        ));
    }

    /**
     * Resolve whether a user@domain registration belongs to the tenant.
     */
    private function registrationBelongsToTenant(string $userAtDomain, int $tenantId): bool
    {
        [$user, $domain] = array_pad(explode('@', $userAtDomain, 2), 2, '');

        $tenantIds = SipAccount::withoutGlobalScope('tenant')
            ->where('auth_username', $user)
            ->where('enabled', true)
            ->pluck('tenant_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        if ($tenantIds->count() === 1) {
            return $tenantIds->first() === $tenantId;
        }

        if ($tenantIds->count() === 0) {
            // Unknown identity — fail closed (never admitted by domain alone).
            return false;
        }

        if ($domain === '') {
            return false;
        }

        /** @var Collection<int, TenantDomain> $domains */
        $domains = TenantDomain::query()
            ->where('domain', $domain)
            ->where('enabled', true)
            ->get();

        return $domains->count() === 1 && (int) $domains->first()->tenant_id === $tenantId;
    }

    /**
     * The enabled extension numbers of a tenant.
     *
     * @return array<int, string>
     */
    private function extensionNumbers(int $tenantId): array
    {
        return Extension::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('enabled', true)
            ->pluck('extension_number')
            ->all();
    }

    /**
     * The enabled conference room names of a tenant.
     *
     * @return array<int, string>
     */
    private function conferenceNames(int $tenantId): array
    {
        return Conference::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('enabled', true)
            ->pluck('name')
            ->all();
    }

    /**
     * Resolve labels only for managed IDs actually present on the switch.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  class-string<Bridge|Conference|Queue>  $model
     * @return array<string, string>
     */
    private function runtimeLabels(array $rows, string $prefix, string $model, string $column, ?int $tenantId): array
    {
        $ids = array_filter(array_map(fn (array $row): ?string => $this->runtimeId($row['name'], $prefix), $rows));

        if ($ids === []) {
            return [];
        }

        return $model::withoutGlobalScope('tenant')->whereKey(array_unique($ids))
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->when($model === Queue::class && $tenantId !== null, fn ($query) => $query->where('enabled', true))
            ->get()
            ->mapWithKeys(fn (Bridge|Conference|Queue $record): array => [$record->runtimeName() => $record->getAttribute($column)])
            ->all();
    }

    /** Extract and validate a managed runtime identifier. */
    private function runtimeId(string $name, string $prefix): ?string
    {
        if (! str_starts_with($name, $prefix)) {
            return null;
        }

        $id = substr($name, strlen($prefix));
        if ($prefix === 'queue_' && str_ends_with($id, '@default')) {
            $id = substr($id, 0, -strlen('@default'));
        }

        return Str::isUuid($id) ? $id : null;
    }
}
