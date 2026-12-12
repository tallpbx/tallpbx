<?php

declare(strict_types=1);

namespace Modules\FileStores\Services;

use App\Models\User;
use App\Services\TenantManager;
use App\Support\PanelActor;
use Modules\FileStores\Enums\MediaAssetStatus;
use Modules\FileStores\Enums\MediaCategory;
use Modules\FileStores\Models\MediaAsset;

/**
 * Authorizes private media access without exposing inaccessible assets.
 */
class MediaAssetAuthorizationService
{
    /** @var array<string, string> */
    private const CategoryPermissions = [
        MediaCategory::VoicemailMessage->value => 'voicemail-messages.view',
        MediaCategory::CallRecording->value => 'call-recordings.view',
        MediaCategory::FaxInbound->value => 'fax.view',
        MediaCategory::FaxOutbound->value => 'fax.view',
        MediaCategory::Recording->value => 'recordings.view',
        MediaCategory::MusicOnHold->value => 'music-on-hold.view',
        MediaCategory::VoicemailGreeting->value => 'voicemails.view',
        MediaCategory::IvrGreeting->value => 'ivr-menus.view',
        MediaCategory::IvrShortGreeting->value => 'ivr-menus.view',
        MediaCategory::IvrInvalidPrompt->value => 'ivr-menus.view',
        MediaCategory::IvrExitPrompt->value => 'ivr-menus.view',
        MediaCategory::ConferenceGreeting->value => 'conference-centers.view',
    ];

    /**
     * Return an available asset only when the active panel actor may view it.
     */
    public function authorize(string $mediaAssetId): MediaAsset
    {
        $asset = MediaAsset::withoutGlobalScope('tenant')->find($mediaAssetId);

        if ($asset === null || $asset->status !== MediaAssetStatus::Available) {
            abort(404);
        }

        $actor = PanelActor::resolve();
        abort_if($actor === null, 404);

        if ($actor instanceof User) {
            $activeTenantId = app(TenantManager::class)->getTenantId();
            abort_unless($activeTenantId === (string) $asset->tenant_id, 404);
            abort_unless(
                $actor->tenants()->whereKey($activeTenantId)->where('tenants.enabled', true)->exists(),
                404,
            );
        }

        abort_unless($actor->hasPermission(self::CategoryPermissions[$asset->category->value]), 403);

        return $asset;
    }
}
