<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Services;

use App\Services\ModuleState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\FileStores\Enums\MediaAssetStatus;
use Modules\FileStores\Enums\MediaCategory;
use Modules\FileStores\Models\MediaAsset;
use Modules\FileStores\Services\MediaStorageServiceInterface;
use Modules\IvrMenus\Jobs\CleanUpIvrMenuPrompt;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuPrompt;
use Modules\Recordings\Models\Recording;
use RuntimeException;
use Throwable;

/** Stores private prompt revisions and resolves the menu's selected prompt sources. */
class IvrPromptService
{
    public const array Slots = [
        'greeting' => ['greeting', MediaCategory::IvrGreeting],
        'short' => ['greet_short', MediaCategory::IvrShortGreeting],
        'invalid' => ['invalid_sound', MediaCategory::IvrInvalidPrompt],
        'exit' => ['exit_sound', MediaCategory::IvrExitPrompt],
    ];

    /** Resolve managed media and the availability of the recordings module. */
    public function __construct(
        private readonly MediaStorageServiceInterface $media,
        private readonly ModuleState $modules,
    ) {}

    /**
     * Stage uploads independently of the transaction that saves the menu.
     *
     * @param  array<string, array{source_path: string, original_filename: string, mime_type: string}>  $uploads
     * @return array<string, IvrMenuPrompt>
     */
    public function stage(int $tenantId, array $uploads): array
    {
        $pending = [];

        try {
            foreach ($uploads as $slot => $upload) {
                $this->assertSlot($slot);
                $prompt = IvrMenuPrompt::query()->create([
                    'tenant_id' => $tenantId,
                    'slot' => $slot,
                    'state' => IvrMenuPrompt::Pending,
                    'cleanup_at' => now()->addHour(),
                ]);
                $pending[$slot] = $prompt;
                $this->media->stageLocal($prompt, self::Slots[$slot][1], $upload['source_path'], $upload['original_filename'], $upload['mime_type']);
            }
        } catch (Throwable $error) {
            $this->abandon($pending);

            throw $error;
        }

        return $pending;
    }

    /**
     * Attach staged prompts to a locked menu and update the selected recordings.
     *
     * @param  array<string, IvrMenuPrompt>  $pending
     * @param  array<string, string>|null  $recordings
     * @param  array<string, string|null>  $replacements  Explicit changes to individual slots
     */
    public function applySources(IvrMenu $menu, array $pending, ?array $recordings, bool $replaceRecordings, array $replacements = []): void
    {
        $selected = $replaceRecordings ? ($recordings ?? []) : ($menu->prompt_recordings ?? []);
        $privateSlotsToRetire = array_keys($pending);

        foreach (array_keys($replacements) as $slot) {
            $this->assertSlot($slot);
        }

        foreach (self::Slots as $slot => [$field]) {
            if (isset($pending[$slot])) {
                unset($selected[$slot]);
            } elseif (array_key_exists($slot, $replacements)) {
                $recording = $replacements[$slot];
                if ($recording === null) {
                    unset($selected[$slot]);
                } else {
                    $source = $this->recording($menu->tenant_id, $recording, lock: true);
                    if ($source === null || $this->recordingPath($source) === null) {
                        throw ValidationException::withMessages(['promptRecordings.'.$slot => __('admin.ivr_editor_recording_invalid')]);
                    }

                    $selected[$slot] = $recording;
                }

                $privateSlotsToRetire[] = $slot;
            } elseif ($replaceRecordings && isset($selected[$slot])) {
                if ($this->recording($menu->tenant_id, $selected[$slot], lock: true) === null) {
                    throw ValidationException::withMessages(['prompt_recordings.'.$slot => 'Choose an enabled recording from this tenant.']);
                }

                $privateSlotsToRetire[] = $slot;
            } elseif ($menu->isDirty($field)) {
                unset($selected[$slot]);
                $privateSlotsToRetire[] = $slot;
            }
        }

        foreach (array_keys($selected) as $slot) {
            $this->assertSlot($slot);
        }

        if (isset($pending['greeting']) || isset($selected['greeting'])) {
            $this->retireLegacyGreeting($menu, clearManagedPath: true);
        } elseif (array_key_exists('greeting', $replacements) || $menu->isDirty('greeting')) {
            $this->retireLegacyGreeting($menu);
        }

        if ($replaceRecordings || $selected !== ($menu->prompt_recordings ?? [])) {
            $menu->prompt_recordings = $selected ?: null;
        }

        foreach ($menu->prompts()->withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)->whereIn('slot', $privateSlotsToRetire)->lockForUpdate()->get() as $previous) {
            $this->retire($previous);
        }

        foreach ($pending as $staged) {
            $prompt = IvrMenuPrompt::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)
                ->where('state', IvrMenuPrompt::Pending)->where('cleanup_at', '>', now())
                ->lockForUpdate()->findOrFail($staged->id);
            $asset = $this->asset($prompt);

            if ($asset === null || $asset->status !== MediaAssetStatus::Pending) {
                throw new RuntimeException('The staged IVR prompt is no longer available.');
            }

            $asset->update(['status' => MediaAssetStatus::Available, 'synced_at' => now()]);
            $prompt->update(['ivr_menu_id' => $menu->id, 'state' => IvrMenuPrompt::Active, 'cleanup_at' => null]);
        }
    }

    /** Keep private prompt and legacy greeting assets through the routing cache lifetime. */
    public function retireForMenu(IvrMenu $menu): void
    {
        foreach ($menu->prompts()->withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)->lockForUpdate()->get() as $prompt) {
            $this->retire($prompt);
        }

        $this->retireLegacyGreeting($menu);
    }

    /** Keep superseded greeting bytes available until cached routes expire. */
    private function retireLegacyGreeting(IvrMenu $menu, bool $clearManagedPath = false): void
    {
        $legacy = $menu->mediaAsset()->where('tenant_id', $menu->tenant_id)->first();
        if ($legacy !== null) {
            if ($clearManagedPath && $menu->greeting !== null) {
                $root = $legacy->fileStore->settings['root'] ?? null;
                $objectPath = is_string($root) ? rtrim($root, '/').'/'.$legacy->object_key : null;
                if ($menu->greeting === $objectPath || $menu->greeting === $this->assetPath($legacy)) {
                    $menu->greeting = null;
                }
            }

            $owner = IvrMenuPrompt::query()->create([
                'tenant_id' => $menu->tenant_id,
                'slot' => 'greeting',
                'state' => IvrMenuPrompt::Retired,
                'cleanup_at' => CleanUpIvrMenuPrompt::retirementDeadline(),
            ]);
            $legacy->update(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id]);
            $this->queueCleanup($owner);
        }
    }

    /** @param array<string, IvrMenuPrompt> $pending */
    public function abandon(array $pending): void
    {
        foreach ($pending as $prompt) {
            try {
                $abandoned = IvrMenuPrompt::withoutGlobalScope('tenant')->whereKey($prompt->id)->where('tenant_id', $prompt->tenant_id)
                    ->where('state', IvrMenuPrompt::Pending)->update(['cleanup_at' => now()]);
                if ($abandoned > 0) {
                    $prompt->cleanup_at = now();
                    $this->queueCleanup($prompt);
                }
            } catch (Throwable $error) {
                // The original pending deadline still allows scheduled recovery.
                report($error);
            }
        }
    }

    /** Resolve the chosen source without substituting an old path for unavailable managed media. */
    public function resolvePath(IvrMenu $menu, string $slot): ?string
    {
        $this->assertSlot($slot);
        $recordingId = $menu->prompt_recordings[$slot] ?? null;

        if ($recordingId !== null) {
            return $this->resolveRecordingPath($menu->tenant_id, $recordingId);
        }

        $prompt = $menu->prompts()->withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)
            ->where('slot', $slot)->where('state', IvrMenuPrompt::Active)->first();

        if ($prompt !== null) {
            return $this->assetPath($this->asset($prompt));
        }

        if ($slot === 'greeting' && ($legacy = $menu->mediaAsset()->where('tenant_id', $menu->tenant_id)->first()) !== null) {
            return $this->assetPath($legacy);
        }

        $path = $menu->getAttribute(self::Slots[$slot][0]);

        return is_string($path) && $path !== '' ? $path : null;
    }

    /** Resolve playable media for an enabled recording in the owning tenant. */
    public function resolveRecordingPath(int $tenantId, string $recordingId): ?string
    {
        $recording = $this->recording($tenantId, $recordingId);

        return $recording === null ? null : $this->recordingPath($recording);
    }

    /** Requeue due revisions, including those whose original dispatch failed. */
    public function reconcile(): void
    {
        $this->reconcileSupersededGreetings();

        IvrMenuPrompt::withoutGlobalScope('tenant')->where(fn ($query) => $query
            ->where('cleanup_at', '<=', now())
            ->orWhere(fn ($query) => $query->where('state', IvrMenuPrompt::Active)->whereNull('ivr_menu_id')))
            ->eachById(fn (IvrMenuPrompt $prompt) => $this->queueCleanup($prompt));
    }

    /** Retire menu-owned assets superseded before the native renderer was enabled. */
    private function reconcileSupersededGreetings(): void
    {
        $activeGreeting = fn ($query) => $query->withoutGlobalScope('tenant')->whereColumn('ivr_menu_prompts.tenant_id', 'ivr_menus.tenant_id')
            ->where('slot', 'greeting')->where('state', IvrMenuPrompt::Active);
        IvrMenu::withoutGlobalScope('tenant')->whereHas('mediaAsset', fn ($query) => $query->whereColumn('media_assets.tenant_id', 'ivr_menus.tenant_id'))
            ->where(fn ($query) => $query->whereNotNull('prompt_recordings->greeting')->orWhereHas('prompts', $activeGreeting))
            ->eachById(function (IvrMenu $menu): void {
                DB::transaction(function () use ($menu): void {
                    $current = IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)->lockForUpdate()->find($menu->id);
                    if ($current === null) {
                        return;
                    }

                    if (isset($current->prompt_recordings['greeting']) || $current->prompts()->withoutGlobalScope('tenant')
                        ->where('tenant_id', $current->tenant_id)->where('slot', 'greeting')->where('state', IvrMenuPrompt::Active)->exists()) {
                        $this->retireLegacyGreeting($current, clearManagedPath: true);
                        if ($current->isDirty()) {
                            $current->save();
                        }
                    }
                });
            });
    }

    /** Detach a prompt revision and schedule its delayed cleanup. */
    private function retire(IvrMenuPrompt $prompt): void
    {
        $prompt->update(['state' => IvrMenuPrompt::Retired, 'ivr_menu_id' => null, 'cleanup_at' => CleanUpIvrMenuPrompt::retirementDeadline()]);
        $this->queueCleanup($prompt);
    }

    /** Dispatch the retryable cleanup job after the write commits. */
    private function queueCleanup(IvrMenuPrompt $prompt): void
    {
        DB::afterCommit(static function () use ($prompt): void {
            try {
                CleanUpIvrMenuPrompt::dispatch($prompt->id, $prompt->tenant_id)->delay($prompt->cleanup_at);
            } catch (Throwable $error) {
                // The saved cleanup deadline lets the scheduler retry the dispatch.
                report($error);
            }
        });
    }

    /** Reject unsupported IVR prompt slots. */
    private function assertSlot(string $slot): void
    {
        if (! isset(self::Slots[$slot])) {
            throw ValidationException::withMessages(['prompts' => 'Choose a supported IVR prompt slot.']);
        }
    }

    /** Find the private media asset belonging to the prompt and its tenant. */
    private function asset(IvrMenuPrompt $prompt): ?MediaAsset
    {
        return $prompt->mediaAsset()->where('tenant_id', $prompt->tenant_id)->first();
    }

    /** Find an enabled recording in the owning tenant and optionally lock it. */
    private function recording(int $tenantId, string $id, bool $lock = false): ?Recording
    {
        if (! class_exists(Recording::class) || ! $this->modules->isEnabled('recordings')) {
            return null;
        }

        return Recording::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true)
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
    }

    /** Resolve managed or legacy local media for the selected recording. */
    private function recordingPath(Recording $recording): ?string
    {
        $asset = $recording->mediaAsset()->where('tenant_id', $recording->tenant_id)->first();
        if ($asset !== null) {
            return $this->assetPath($asset);
        }

        $disk = Storage::disk('public');
        $root = realpath($disk->path(''));
        $path = realpath($disk->path($recording->file_path));

        return $root !== false && $path !== false && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path) ? $path : null;
    }

    /** Resolve an available local media path, treating missing media as unavailable. */
    private function assetPath(?MediaAsset $asset): ?string
    {
        try {
            return $asset === null ? null : $this->media->resolveLocalPath($asset->id);
        } catch (RuntimeException) {
            return null;
        }
    }
}
