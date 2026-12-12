<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\TenantDomain;
use App\Support\RoutingCacheVersion;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Modules\CallCenters\Models\Queue;
use Modules\Dialplans\Models\Dialplan;
use Modules\Extensions\Models\Extension;
use Modules\FileStores\Models\MediaAsset;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\RingGroups\Models\RingGroup;
use Modules\SipAccounts\Models\SipAccount;

/**
 * Observer that bumps the tenant's RoutingCacheVersion whenever any
 * dialplan-contributing or routing model changes.
 *
 * This guarantees immediate zero-delay invalidation of:
 * - Full dialplan XML caches
 * - Standard dialplan XML caches
 * - Dialplan contributor fragment caches
 * - Directory XML caches
 *
 * Eliminates stale routing across all PBX feature modules without manual
 * cache flushing or waiting for TTL expiry.
 *
 * Invalidation waits for the transaction to commit: a concurrent FreeSWITCH
 * XML lookup could otherwise repopulate the cache from pre-commit state and
 * leave a stale dialplan behind even though the write eventually succeeded.
 */
class RoutingCacheObserver implements ShouldHandleEventsAfterCommit
{
    /**
     * Handle the Model "saved" event (created or updated).
     */
    public function saved(Model $model): void
    {
        $this->invalidate($model);

        // Eloquent has already synced the original attributes when an after-commit handler runs.
        $previousTenantId = (int) ($model->getPrevious()['tenant_id'] ?? 0);
        if ($previousTenantId > 0 && $previousTenantId !== (int) $model->getAttribute('tenant_id')) {
            RoutingCacheVersion::bump($previousTenantId);
        }
    }

    /**
     * Handle the Model "deleted" event.
     */
    public function deleted(Model $model): void
    {
        $this->invalidate($model);
    }

    /**
     * Handle the Model "restored" event.
     */
    public function restored(Model $model): void
    {
        $this->invalidate($model);
    }

    /**
     * Invalidate routing cache for the model's tenant.
     */
    protected function invalidate(Model $model): void
    {
        if ($model instanceof MediaAsset && ! in_array($model->owner_type, ['ivr-menu', 'ivr-menu-prompt', 'recording'], true)) {
            return;
        }

        $tenantId = $this->resolveTenantId($model);

        if ($tenantId !== null && $tenantId > 0) {
            RoutingCacheVersion::bump($tenantId);
        }

        // The tenant revision cannot cover an ownership change: the cached
        // identity answer is "which tenant owns this username", and it is read
        // before any tenant is known. The global revision is the only epoch
        // that can move for every tenant at once, so an account or domain
        // write moves it and every cached identity answer becomes unreachable.
        if ($this->affectsIdentityOwnership($model)) {
            RoutingCacheVersion::bumpGlobal();
        }
    }

    /**
     * Whether a write to this model can change which tenant owns an identity.
     *
     * Only SIP accounts (username, domain, mode, enabled state) and tenant
     * domains (realm and owning tenant) decide that answer. Every other
     * observed model changes routing output inside one known tenant.
     */
    protected function affectsIdentityOwnership(Model $model): bool
    {
        return $model instanceof SipAccount || $model instanceof TenantDomain;
    }

    /**
     * Resolve the tenant ID from the model or its parent relationship.
     */
    protected function resolveTenantId(Model $model): ?int
    {
        if (isset($model->tenant_id) && $model->tenant_id !== null) {
            return (int) $model->tenant_id;
        }

        // DialplanDetail -> Dialplan
        if (isset($model->dialplan_id) && class_exists(Dialplan::class)) {
            $dialplan = Dialplan::withoutGlobalScope('tenant')->find($model->dialplan_id);
            if ($dialplan !== null) {
                return (int) $dialplan->tenant_id;
            }
        }

        // RingGroupExtension -> RingGroup
        if (isset($model->ring_group_id) && class_exists(RingGroup::class)) {
            $ringGroup = RingGroup::withoutGlobalScope('tenant')->find($model->ring_group_id);
            if ($ringGroup !== null) {
                return (int) $ringGroup->tenant_id;
            }
        }

        // IvrMenuOption -> IvrMenu
        if (isset($model->ivr_menu_id) && class_exists(IvrMenu::class)) {
            $ivrMenu = IvrMenu::withoutGlobalScope('tenant')->find($model->ivr_menu_id);
            if ($ivrMenu !== null) {
                return (int) $ivrMenu->tenant_id;
            }
        }

        // Tier -> Queue
        if (isset($model->queue_id) && class_exists(Queue::class)) {
            $queue = Queue::withoutGlobalScope('tenant')->find($model->queue_id);
            if ($queue !== null) {
                return (int) $queue->tenant_id;
            }
        }

        // ExtensionSetting -> Extension
        if (isset($model->extension_id) && class_exists(Extension::class)) {
            $extension = Extension::withoutGlobalScope('tenant')->find($model->extension_id);
            if ($extension !== null && isset($extension->tenant_id)) {
                return (int) $extension->tenant_id;
            }
        }

        return null;
    }
}
