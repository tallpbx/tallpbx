<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\FileStores\Jobs\DeleteMediaAsset;
use Modules\FileStores\Services\FileStoreServiceInterface;
use Modules\IvrMenus\Models\IvrMenuPrompt;

/** Removes a retired or abandoned prompt revision after its cleanup deadline. */
class CleanUpIvrMenuPrompt implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 3600, 14400, 43200, 86400];

    public int $uniqueFor = 172800;

    /** Identify the prompt and its owning tenant for cleanup. */
    public function __construct(public readonly string $promptId, public readonly int $tenantId) {}

    /** Deduplicate cleanup jobs for a prompt revision. */
    public function uniqueId(): string
    {
        return $this->promptId;
    }

    /** Keep retired audio long enough for the routing caches to expire. */
    public static function retirementDeadline(): Carbon
    {
        return now()->addSeconds(max(
            0,
            (int) config('freeswitch.xml_handler.dialplan_cache_ttl'),
            (int) config('freeswitch.xml_handler.dialplan_contributor_cache_ttl'),
        ));
    }

    /** Remove due, unreferenced prompt media and its revision under a lock. */
    public function handle(FileStoreServiceInterface $fileStores): void
    {
        DB::transaction(function () use ($fileStores): void {
            $prompt = IvrMenuPrompt::withoutGlobalScope('tenant')->where('tenant_id', $this->tenantId)->lockForUpdate()->find($this->promptId);

            if ($prompt === null || $prompt->ivr_menu_id !== null) {
                return;
            }

            if ($prompt->state === IvrMenuPrompt::Active) {
                // A direct database deletion unlinked the active prompt without a deadline.
                $prompt->update(['state' => IvrMenuPrompt::Retired, 'cleanup_at' => self::retirementDeadline()]);

                return;
            }

            if ($prompt->cleanup_at === null || $prompt->cleanup_at->isFuture()) {
                return;
            }

            $asset = $prompt->mediaAsset()->where('tenant_id', $this->tenantId)->first();
            if ($asset !== null) {
                // The prompt row lock serializes deletion with upload and attachment.
                (new DeleteMediaAsset($asset->id))->handle($fileStores);
            }

            $prompt->delete();
        });
    }
}
