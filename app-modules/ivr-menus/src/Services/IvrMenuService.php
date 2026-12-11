<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Services;

use App\Contracts\ContextWideDialplanXmlContributor;
use App\Models\Tenant;
use App\Support\TenantMutationGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\FileStores\Services\MediaStorageServiceInterface;
use Modules\IvrMenus\Models\IvrMenu;
use Throwable;

/**
 * Service implementing IVR menu CRUD operations with
 * tenant-scoped uniqueness validation and FreeSWITCH
 * dialplan XML generation.
 */
class IvrMenuService implements ContextWideDialplanXmlContributor, IvrMenuServiceInterface
{
    public const int DialplanPriority = 70;

    public function __construct(
        private readonly MediaStorageServiceInterface $mediaStorage,
        private readonly IvrPromptService $prompts,
        private readonly IvrMenuNumberValidator $numbers,
    ) {}

    /**
     * Feature-level routing — IVR menus run after emergency/blocks/DID matching.
     */
    public function getDialplanPriority(): int
    {
        return self::DialplanPriority;
    }

    /**
     * Create a new IVR menu, rejecting duplicate names within the tenant.
     */
    public function create(array $data, array $options = [], array $promptUploads = []): IvrMenu
    {
        return $this->write(new IvrMenu, $data, $options, $promptUploads);
    }

    /**
     * Update an existing IVR menu and return the fresh copy.
     */
    public function update(IvrMenu $menu, array $data, ?array $options = null, array $promptUploads = []): IvrMenu
    {
        return $this->write($menu, $data, $options, $promptUploads);
    }

    /**
     * Delete an IVR menu and retire its private media for delayed cleanup.
     */
    public function delete(IvrMenu $menu): void
    {
        DB::transaction(function () use ($menu): void {
            $current = $this->lockMenu($menu);
            TenantMutationGuard::assertCanMutate($current);
            $this->prompts->retireForMenu($current);

            foreach ($current->options as $option) {
                $option->delete();
            }

            $current->delete();
        });
    }

    /**
     * Get every IVR menu for one tenant, ordered by name.
     */
    public function getByTenant(int $tenantId): Collection
    {
        return IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get();
    }

    /**
     * Stage uploads, then save all database changes together.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>|null  $options
     * @param  array<string, array{source_path: string, original_filename: string, mime_type: string}>  $uploads
     */
    private function write(IvrMenu $menu, array $data, ?array $options, array $uploads): IvrMenu
    {
        $tenantId = (int) ($data['tenant_id'] ?? $menu->tenant_id);
        $replaceRecordings = array_key_exists('prompt_recordings', $data);
        $recordings = $data['prompt_recordings'] ?? null;
        unset($data['prompt_recordings']);

        Validator::make(['options' => $options, 'prompt_recordings' => $recordings, 'extension' => $data['extension'] ?? null], [
            'options' => ['nullable', 'array', 'list'],
            'options.*.digit' => ['required', 'string', 'regex:/\A[0-9*#]{1,10}\z/', 'distinct:strict'],
            'options.*.action' => ['required', 'string', 'max:255'],
            'options.*.action_data' => ['nullable', 'string', 'max:255'],
            'options.*.description' => ['nullable', 'string'],
            'options.*.return_to_menu' => ['boolean'],
            'options.*.order' => ['integer', 'min:0'],
            'options.*.enabled' => ['boolean'],
            'prompt_recordings' => ['nullable', 'array'],
            'prompt_recordings.*' => ['required', 'string', 'uuid'],
            'extension' => ['nullable', 'string', 'regex:/\A[0-9]{1,20}\z/'],
        ])->validate();

        if ($menu->exists) {
            TenantMutationGuard::assertCanMutate($menu);
        }
        TenantMutationGuard::assertCanMutate(new IvrMenu(['tenant_id' => $tenantId]));
        $pending = $this->prompts->stage($tenantId, $uploads);

        try {
            return DB::transaction(function () use ($menu, $tenantId, $data, $options, $pending, $recordings, $replaceRecordings): IvrMenu {
                // Serialize reservations made by IVR writers, including aliases.
                Tenant::query()->whereKey([$tenantId, $menu->tenant_id ?? $tenantId])->orderBy('id')->lockForUpdate()->get();

                $current = $menu->exists ? $this->lockMenu($menu) : new IvrMenu;
                if ($current->exists && $current->tenant_id !== $tenantId
                    && ($current->prompt_recordings || $current->prompts()->withoutGlobalScope('tenant')->where('tenant_id', $current->tenant_id)->exists()
                        || $current->mediaAsset()->where('tenant_id', $current->tenant_id)->exists())) {
                    throw ValidationException::withMessages(['tenant_id' => 'Remove the existing prompt sources before moving this IVR menu to another tenant.']);
                }

                $current->fill([...$data, 'tenant_id' => $tenantId]);
                $this->numbers->validate($current);

                if (! $current->exists) {
                    $current->save();
                }

                if ($options !== null) {
                    $this->syncOptions($current, $options);
                }

                $this->prompts->applySources($current, $pending, $recordings, $replaceRecordings);
                if ($menu->exists || $current->isDirty()) {
                    $current->save();
                }

                return $current->refresh();
            });
        } catch (Throwable $error) {
            $this->prompts->abandon($pending);

            if ($error instanceof UniqueConstraintViolationException
                && (str_contains($error->getMessage(), 'ivr_menus_tenant_id_extension_unique')
                    || str_contains($error->getMessage(), 'ivr_menus.tenant_id, ivr_menus.extension'))) {
                throw ValidationException::withMessages(['extension' => 'This extension is already assigned to another IVR menu in this tenant.']);
            }

            throw $error;
        }
    }

    private function lockMenu(IvrMenu $menu): IvrMenu
    {
        return IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)->lockForUpdate()->findOrFail($menu->id);
    }

    /** @param list<array<string, mixed>> $options */
    private function syncOptions(IvrMenu $menu, array $options): void
    {
        $existing = $menu->options()->get()->keyBy('digit');

        foreach ($options as $position => $row) {
            $digit = $row['digit'];
            $option = $existing->pull($digit) ?? $menu->options()->make(['digit' => $digit]);
            $option->fill([
                'action' => $row['action'],
                'action_data' => $row['action_data'] ?? null,
                'description' => $row['description'] ?? null,
                'return_to_menu' => $row['return_to_menu'] ?? false,
                'order' => $row['order'] ?? $position,
                'enabled' => $row['enabled'] ?? true,
            ]);

            if (! $option->exists || $option->isDirty()) {
                $option->save();
            }
        }

        foreach ($existing as $option) {
            $option->delete();
        }
    }

    /**
     * Generate dialplan XML for IVR menus.
     *
     * Each enabled IVR menu contributes an extension that plays the greeting.
     * Interactive menus bind digit actions and wait for input, while
     * announcement-only menus play their prompt and immediately hang up.
     */
    public function generateDialplanXml(int $tenantId, string $context, string $destination): ?string
    {
        $menus = IvrMenu::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->where('enabled', true)
            ->with(['options', 'mediaAsset'])
            ->orderBy('name')
            ->get();

        if ($menus->isEmpty()) {
            return null;
        }

        $xml = '';

        foreach ($menus as $menu) {
            $safeName = htmlspecialchars($menu->name, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $digitLen = $menu->digit_length > 0 ? $menu->digit_length : 1;
            $timeout = $menu->timeout > 0 ? $menu->timeout * 1000 : 5000; // Convert seconds to ms
            $enabledOptions = $menu->options->filter(fn ($option): bool => $option->enabled);

            $xml .= "      <extension name=\"ivr_{$safeName}\">\n";
            $xml .= "        <condition field=\"destination_number\" expression=\"^{$safeName}$\">\n";

            $xml .= "          <action application=\"answer\"/>\n";

            if ($enabledOptions->isNotEmpty()) {
                $xml .= "          <action application=\"sleep\" data=\"1000\"/>\n";
            }

            $greeting = $this->resolveGreetingPath($menu->mediaAsset?->id, $menu->greeting);

            if ($greeting !== null) {
                $safeGreeting = htmlspecialchars($greeting, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $xml .= "          <action application=\"playback\" data=\"{$safeGreeting}\"/>\n";
            }

            if ($enabledOptions->isNotEmpty()) {
                foreach ($enabledOptions as $option) {
                    $safeDigit = htmlspecialchars($option->digit, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $safeAction = htmlspecialchars($option->action, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $safeData = $option->action_data !== null
                        ? htmlspecialchars($option->action_data, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                        : '';

                    if ($safeData !== '') {
                        $xml .= "          <action application=\"bind_digit_action\" data=\"{$safeDigit}~~{$safeAction}~~{$safeData}\"/>\n";
                    } else {
                        $xml .= "          <action application=\"bind_digit_action\" data=\"{$safeDigit}~~{$safeAction}\"/>\n";
                    }
                }

                $xml .= "          <action application=\"read\" data=\"{$digitLen} {$digitLen} 'touchexec/' {$digitLen} {$timeout}\"/>\n";
            }

            $xml .= "          <action application=\"hangup\" data=\"NORMAL_CLEARING\"/>\n";

            $xml .= "        </condition>\n";
            $xml .= "      </extension>\n";
        }

        return $xml;
    }

    /** Resolve a managed greeting first while preserving legacy paths during migration. */
    private function resolveGreetingPath(?string $mediaAssetId, ?string $legacyPath): ?string
    {
        if ($mediaAssetId !== null) {
            try {
                return $this->mediaStorage->resolveLocalPath($mediaAssetId);
            } catch (\RuntimeException) {
                return null;
            }
        }

        return $legacyPath !== '' ? $legacyPath : null;
    }
}
