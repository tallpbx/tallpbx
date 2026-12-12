<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Support;

use App\Models\TenantDomain;
use App\Services\DestinationResolver;
use App\Services\DialplanContext;
use App\Services\FreeSwitchSoundManager;
use App\Services\ModuleState;
use App\Services\TenantIdentityResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Bridges\Models\Bridge;
use Modules\CallCenters\Models\Queue;
use Modules\Extensions\Models\Extension;
use Modules\IvrMenus\Enums\IvrDestinationKind;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Services\IvrPromptService;
use Modules\OutboundRoutes\Models\OutboundRoute;
use Modules\RingGroups\Models\RingGroup;
use Modules\SipAccounts\Models\SipAccount;
use Modules\Voicemails\Models\Voicemail;

/** Resolves only supported, tenant-owned destinations for native IVR entries. */
class IvrDestinationRenderer
{
    /** Resolve tenant-owned destinations and their FreeSWITCH arguments. */
    public function __construct(
        private readonly DestinationResolver $destinations,
        private readonly DialplanContext $contexts,
        private readonly TenantIdentityResolverInterface $identities,
        private readonly ModuleState $modules,
        private readonly IvrPromptService $prompts,
        private readonly FreeSwitchSoundManager $sounds,
    ) {}

    /**
     * Return a dialplan application or a native menu action, depending on the kind.
     *
     * @return array{application: string, data: string}|null
     */
    public function resolve(IvrDestinationKind $kind, string $identifier, int $tenantId, ?string $sourceId = null): ?array
    {
        try {
            $action = $this->resolveAction($kind, $identifier, $tenantId);
        } catch (InvalidArgumentException) {
            $action = null;
        }

        if ($action === null && $sourceId !== null && Str::isUuid($sourceId)) {
            Log::warning('IVR destination unavailable.', ['source_id' => $sourceId, 'kind' => $kind->value]);
        }

        return $action;
    }

    /** @return array{application: string, data: string}|null */
    private function resolveAction(IvrDestinationKind $kind, string $identifier, int $tenantId): ?array
    {
        [$module, $model] = match ($kind) {
            IvrDestinationKind::RingGroup => ['ring-groups', RingGroup::class],
            IvrDestinationKind::Voicemail => ['voicemails', Voicemail::class],
            IvrDestinationKind::Conference => ['bridges', Bridge::class],
            IvrDestinationKind::Queue => ['call-centers', Queue::class],
            IvrDestinationKind::External => ['outbound-routes', OutboundRoute::class],
            default => [null, null],
        };

        if ($module !== null && (! class_exists($model) || ! $this->modules->isEnabled($module))) {
            return null;
        }

        return match ($kind) {
            IvrDestinationKind::Extension => $this->extension($identifier, $tenantId),
            IvrDestinationKind::RingGroup => $this->ringGroup($identifier, $tenantId),
            IvrDestinationKind::Voicemail => $this->voicemail($identifier, $tenantId),
            IvrDestinationKind::Conference, IvrDestinationKind::Queue => Str::isUuid($identifier)
                ? $this->destinations->resolve($kind->value, $identifier, $tenantId, requireManagedId: true)
                : null,
            IvrDestinationKind::External => preg_match('/\A\+?[0-9]{3,20}\z/', $identifier)
                ? $this->action('transfer', $identifier.' XML '.$this->contexts->internal((string) $tenantId))
                : null,
            IvrDestinationKind::Playback => Str::isUuid($identifier)
                ? $this->playback($this->prompts->resolveRecordingPath($tenantId, $identifier))
                : null,
            IvrDestinationKind::Sound => $this->playback($this->approvedSound($identifier)),
            IvrDestinationKind::Submenu => $this->submenu($identifier, $tenantId),
            IvrDestinationKind::Back, IvrDestinationKind::Top, IvrDestinationKind::Exit => $identifier === ''
                ? $this->action('menu-'.$kind->value, '')
                : null,
        };
    }

    /** @return array{application: string, data: string}|null */
    private function extension(string $id, int $tenantId): ?array
    {
        $extension = Extension::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)->where('enabled', true)
            ->where(Str::isUuid($id) ? 'id' : 'extension_number', $id)
            ->first();

        if ($extension === null) {
            return null;
        }

        $accounts = $this->accounts($tenantId, [$extension->id]);

        return $this->action('bridge', $this->extensionLeg($accounts, $tenantId));
    }

    /** @return array<int|string, string> keyed by extension number */
    public function directDialLegs(int $tenantId): array
    {
        $extensions = Extension::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)
            ->where('enabled', true)->orderBy('extension_number')->pluck('extension_number', 'id');
        $accounts = $this->accounts($tenantId, $extensions->keys()->all())->groupBy('extension_id');
        $numbers = [];

        foreach ($extensions as $id => $number) {
            if (preg_match('/\A[0-9]{1,20}\z/', $number) && ($leg = $this->extensionLeg($accounts->get($id, []), $tenantId)) !== null) {
                $numbers[$number] = $leg;
            }
        }

        return $numbers;
    }

    /** @return array{application: string, data: string}|null */
    private function ringGroup(string $id, int $tenantId): ?array
    {
        $group = RingGroup::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)
            ->where('enabled', true)->find($id);

        if ($group === null) {
            return null;
        }

        $members = $group->extensions()->whereHas('extension', fn ($query) => $query
            ->withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true))
            ->orderBy('position')->orderBy('id')->pluck('extension_uuid');
        $accounts = $this->accounts($tenantId, $members->all())->groupBy('extension_id');
        $legs = [];

        foreach ($members as $member) {
            $leg = $this->extensionLeg($accounts->get($member, []), $tenantId);
            if ($leg !== null) {
                $legs[] = $leg;
            }
        }

        if ($legs === []) {
            return null;
        }

        $timeout = $group->ring_timeout > 0 ? $group->ring_timeout : 30;
        $separator = $group->strategy === 'sequential' ? '|' : ',';

        return $this->action('bridge', "{originate_timeout={$timeout},ignore_early_media=true}".implode($separator, $legs));
    }

    /** @return array{application: string, data: string}|null */
    private function voicemail(string $id, int $tenantId): ?array
    {
        $mailboxes = Voicemail::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true);
        $mailbox = Str::isUuid($id)
            ? $mailboxes->find($id)
            : ((clone $mailboxes)->where('mailbox', $id)->first() ?? $mailboxes->where('voicemail_id', $id)->first());
        if ($mailbox === null) {
            return null;
        }

        foreach ($this->accounts($tenantId, username: $mailbox->mailbox) as $account) {
            $realm = $this->accountRealm($account, $tenantId);
            if ($realm !== null) {
                return $this->action('voicemail', "default {$realm} {$mailbox->mailbox}");
            }
        }

        return null;
    }

    /**
     * @param  list<string>|null  $extensions
     * @return Collection<int, SipAccount>
     */
    private function accounts(int $tenantId, ?array $extensions = null, ?string $username = null): Collection
    {
        return SipAccount::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true)
            ->when($extensions !== null, fn ($query) => $query->whereIn('extension_id', $extensions))
            ->when($username !== null, fn ($query) => $query->where('auth_username', $username))
            ->with(['tenantDomain' => fn ($query) => $query->where('tenant_id', $tenantId)->where('enabled', true)])
            ->orderBy('created_at')->orderBy('id')->get();
    }

    /** @param iterable<SipAccount> $accounts */
    private function extensionLeg(iterable $accounts, int $tenantId): ?string
    {
        foreach ($accounts as $account) {
            $realm = $this->accountRealm($account, $tenantId);
            if ($realm !== null) {
                return "[tenant_id={$tenantId}]\${sofia_contact({$account->auth_username}@{$realm})}";
            }
        }

        return null;
    }

    /** Resolve the SIP account’s verified realm within the owning tenant. */
    private function accountRealm(SipAccount $account, int $tenantId): ?string
    {
        if (! preg_match('/\A[a-zA-Z0-9_.+-]+\z/', $account->auth_username)) {
            return null;
        }

        $realm = $account->tenantDomain?->domain;
        if ($account->tenant_domain_id === null && $account->identity_mode === 'global_username') {
            $realm = TenantDomain::query()->where('tenant_id', $tenantId)->where('purpose', 'sip_realm')
                ->where('enabled', true)->orderBy('created_at')->orderBy('id')->value('domain');
        }

        if (! is_string($realm) || (! preg_match('/\A[a-zA-Z0-9.-]+\z/', $realm)
            && filter_var(trim($realm, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)) {
            return null;
        }

        $identity = $this->identities->resolveFromSipAuth($account->auth_username, $realm);
        if ($identity === null && $account->identity_mode === 'global_username') {
            return $this->identities->resolveFromDomain($realm)?->tenantId === (string) $tenantId ? $realm : null;
        }

        return $identity?->tenantId === (string) $tenantId && $identity->sipAccountId === $account->id ? $realm : null;
    }

    /** @return array{application: string, data: string}|null */
    private function submenu(string $id, int $tenantId): ?array
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $menu = IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true)->find($id);

        return $this->action('menu-sub', $menu?->runtimeName());
    }

    /** Resolve a real file path confined to the FreeSWITCH sounds directory. */
    private function approvedSound(string $identifier): ?string
    {
        if ($identifier === '' || str_contains($identifier, "\0")) {
            return null;
        }

        $root = realpath($this->sounds->getSoundsDirectory());
        if ($root === false) {
            return null;
        }

        $prefix = '$${sounds_dir}/';
        $relative = str_starts_with($identifier, $prefix) ? substr($identifier, strlen($prefix)) : $identifier;
        if (str_contains($relative, '$') || str_contains($relative, '://')) {
            return null;
        }

        $path = realpath(str_starts_with($relative, '/') ? $relative : $root.'/'.$relative);

        return $path !== false && str_starts_with($path, $root.DIRECTORY_SEPARATOR) ? $path : null;
    }

    /** @return array{application: string, data: string}|null */
    private function playback(?string $path): ?array
    {
        return $path !== null && ! preg_match('/[\x00-\x1F\x7F$]/', $path) && is_file($path) && is_readable($path)
            ? $this->action('playback', $path)
            : null;
    }

    /** @return array{application: string, data: string}|null */
    private function action(string $application, ?string $data): ?array
    {
        return $data === null ? null : ['application' => $application, 'data' => $data];
    }
}
