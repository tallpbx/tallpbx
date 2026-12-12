<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Livewire;

use App\Jobs\ReloadFreeSwitchXml;
use App\Services\ModuleState;
use App\Support\BaseEditComponent;
use App\Support\PanelActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Modules\Bridges\Models\Bridge;
use Modules\CallCenters\Models\Queue;
use Modules\Extensions\Models\Extension;
use Modules\IvrMenus\Enums\IvrDestinationKind;
use Modules\IvrMenus\Livewire\Validation\IvrMenuValidation;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuPrompt;
use Modules\IvrMenus\Services\IvrMenuServiceInterface;
use Modules\IvrMenus\Services\IvrPromptService;
use Modules\IvrMenus\Support\IvrDestinationRenderer;
use Modules\IvrMenus\Support\IvrRuntimeCompiler;
use Modules\IvrMenus\Support\IvrXmlRenderer;
use Modules\Recordings\Models\Recording;
use Modules\RingGroups\Models\RingGroup;
use Modules\Voicemails\Models\Voicemail;

/** Edit the menu, its prompt sources and its ordered keypad options together. */
class IvrMenusEdit extends BaseEditComponent
{
    use WithFileUploads;

    public string $name = '';

    public string $extension = '';

    public string $description = '';

    public ?int $timeout = 10;

    public ?int $interDigitTimeout = 3;

    public ?int $maxFailures = 3;

    public ?int $maxTimeouts = 3;

    public ?int $digitLength = 0;

    public bool $directDial = false;

    public string $ringback = 'default';

    public string $customRingback = '';

    public string $cidPrefix = '';

    /** @var array<string, string> */
    public array $promptSources = ['greeting' => 'keep', 'short' => 'keep', 'invalid' => 'keep', 'exit' => 'keep'];

    /** @var array<string, string|null> */
    public array $promptRecordings = [];

    /** @var array<string, string|null> */
    public array $promptSounds = [];

    /** @var array<string, TemporaryUploadedFile|null> */
    public array $promptUploads = [];

    /** @var array<string, array{action: string, action_data: string}> */
    public array $fallbacks = [
        'exit' => ['action' => '', 'action_data' => ''],
        'invalid' => ['action' => '', 'action_data' => ''],
        'timeout' => ['action' => '', 'action_data' => ''],
    ];

    /** @var array<array-key, array<string, mixed>> */
    public array $options = [];

    #[Locked]
    public ?string $menuUuid = null;

    #[Locked]
    public ?string $optionsRevision = null;

    /** @var array<string, array{kind: string, label: string}> */
    #[Locked]
    public array $currentPrompts = [];

    /** Load an existing menu and its owner-scoped prompt sources. */
    public function mount(?string $menuUuid = null): void
    {
        $this->loadTenants();
        $this->menuUuid = $menuUuid;
        $menu = $this->existingMenu();
        if ($menu === null) {
            return;
        }

        $this->optionsRevision = $menu->optionsRevision();
        $this->tenantId = $menu->tenant_id;
        $this->name = $menu->name;
        $this->extension = $menu->extension ?? '';
        $this->description = $menu->description ?? '';
        $this->timeout = $menu->timeout;
        $this->interDigitTimeout = $menu->inter_digit_timeout;
        $this->maxFailures = $menu->max_failures;
        $this->maxTimeouts = $menu->max_timeouts;
        $this->digitLength = $menu->digit_length;
        $this->directDial = $menu->direct_dial;
        $this->ringback = $menu->ringback ?? 'default';
        if (! in_array($this->ringback, ['default', ...array_keys(IvrXmlRenderer::Ringbacks)], true)) {
            $this->customRingback = $this->ringback;
            $this->ringback = 'custom';
        }
        $this->cidPrefix = $menu->cid_prefix ?? '';
        $this->enabled = $menu->enabled;

        $this->loadCurrentPrompts($menu);
        foreach (['exit', 'invalid', 'timeout'] as $slot) {
            $this->fallbacks[$slot] = ['action' => $menu->{$slot.'_kind'} ?? '', 'action_data' => $menu->{$slot.'_data'} ?? ''];
        }
        foreach ($menu->options as $option) {
            $this->options[$option->id] = [
                'digit' => $option->digit,
                'action' => $option->action,
                'action_data' => $option->action_data ?? '',
                'description' => $option->description ?? '',
                'return_to_menu' => $option->return_to_menu,
                'enabled' => $option->enabled,
            ];
        }
    }

    /** Determine whether the editor is opened on an existing menu. */
    public function getIsEditProperty(): bool
    {
        return $this->menuUuid !== null;
    }

    /** Append a keypad option with a stable identifier for Livewire. */
    public function addOption(): void
    {
        $this->options[(string) Str::uuid()] = [
            'digit' => '',
            'action' => '',
            'action_data' => '',
            'description' => '',
            'return_to_menu' => false,
            'enabled' => true,
        ];
    }

    /** Remove an option from the pending form. */
    public function removeOption(string $key): void
    {
        unset($this->options[$key]);
        $this->resetValidation();
    }

    /** Shift one option by a position while keeping its inputs keyed to that row. */
    public function moveOption(string $key, int $direction): void
    {
        $keys = array_keys($this->options);
        $index = array_search($key, $keys, true);
        if ($index === false || ! in_array($direction, [-1, 1], true) || ! isset($keys[$index + $direction])) {
            return;
        }

        $next = $index + $direction;
        [$keys[$index], $keys[$next]] = [$keys[$next], $keys[$index]];
        $this->options = array_replace(array_fill_keys($keys, null), $this->options);
    }

    /** Reset dependent option and fallback values when an operator changes the destination type. */
    public function updated(string $property): void
    {
        parent::updated($property);

        [$group, $key, $field] = array_pad(explode('.', $property, 3), 3, null);
        if ($field === 'action' && in_array($group, ['options', 'fallbacks'], true)) {
            $this->{$group}[$key]['action_data'] = '';
            $this->resetValidation("{$group}.{$key}.action_data");
            if ($group === 'options') {
                $this->options[$key]['return_to_menu'] = false;
            }
        }
    }

    /**
     * Expose enabled choices in the effective tenant, grouped by destination type.
     *
     * @return array<string, array<string, string>>
     */
    #[Computed]
    public function destinationChoices(): array
    {
        $tenantId = $this->resolveTenantId();
        $modules = app(ModuleState::class);
        $choices = [];
        $used = array_column([...$this->options, ...$this->fallbacks], 'action');

        foreach ([
            'extension' => ['extensions', Extension::class, 'extension_number'],
            'ring_group' => ['ring-groups', RingGroup::class, 'name'],
            'voicemail' => ['voicemails', Voicemail::class, 'mailbox'],
            'conference' => ['bridges', Bridge::class, 'bridge_name'],
            'queue' => ['call-centers', Queue::class, 'name'],
            'playback' => ['recordings', Recording::class, 'name'],
            'submenu' => ['ivr-menus', IvrMenu::class, 'name'],
        ] as $type => [$module, $model, $label]) {
            $choices[$type] = [];
            if ($tenantId === null || ! class_exists($model) || ! $modules->isEnabled($module)
                || (! in_array($type, $used, true) && ($type !== 'playback' || ! in_array('recording', $this->promptSources, true)))) {
                continue;
            }

            $choices[$type] = $model::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true)
                ->when($type === 'submenu' && $this->menuUuid !== null, fn ($query) => $query->whereKeyNot($this->menuUuid))
                ->orderBy($label)->orderBy('id')->pluck($label, 'id')->all();
        }

        return $choices;
    }

    /** Determine whether the optional recording library can be selected. */
    #[Computed]
    public function recordingsAvailable(): bool
    {
        return class_exists(Recording::class) && app(ModuleState::class)->isEnabled('recordings');
    }

    /** Resolve and save the form in one service write, then return to the list. */
    public function save(IvrMenuServiceInterface $menus): void
    {
        if ($this->isAdminGuard()) {
            abort_unless(PanelActor::can($this->menuUuid === null ? 'ivr-menus.create' : 'ivr-menus.edit'), 403);
        }

        $menu = $this->existingMenu();
        $tenantId = $this->resolveTenantId();
        $this->tenantId = $tenantId;
        $validated = $this->validate(IvrMenuValidation::rules($this->menuUuid, $tenantId));
        [$promptData, $uploads, $promptErrors] = $this->promptChanges($menu, $tenantId);

        try {
            IvrMenuValidation::validateDestinations($this->options, $this->fallbacks, $tenantId, $menu);
        } catch (ValidationException $error) {
            $promptErrors += $error->errors();
        }
        if ($promptErrors !== []) {
            throw ValidationException::withMessages($promptErrors);
        }

        $data = $promptData + [
            'tenant_id' => $tenantId,
            'name' => $this->name,
            'extension' => $this->extension,
            'description' => $this->description !== '' ? $this->description : null,
            'timeout' => $this->timeout,
            'inter_digit_timeout' => $this->interDigitTimeout,
            'max_failures' => $this->maxFailures,
            'max_timeouts' => $this->maxTimeouts,
            'digit_length' => $this->digitLength,
            'direct_dial' => $this->directDial,
            'ringback' => match ($this->ringback) {
                'default' => null,
                'custom' => $validated['customRingback'],
                default => $this->ringback,
            },
            'cid_prefix' => $this->cidPrefix !== '' ? $this->cidPrefix : null,
            'enabled' => $this->enabled,
        ];

        foreach (['exit', 'invalid', 'timeout'] as $slot) {
            $destination = $this->fallbacks[$slot] ?? [];
            $data[$slot.'_kind'] = ($destination['action'] ?? '') !== '' ? $destination['action'] : null;
            $data[$slot.'_data'] = $data[$slot.'_kind'] !== null ? ($destination['action_data'] ?? null) : null;
        }

        $options = [];
        foreach ($this->options as $row) {
            $kind = IvrDestinationKind::tryFrom($row['action']);
            $row['return_to_menu'] = ($kind === null || $kind->supportsReturn()) && ($row['return_to_menu'] ?? false);
            foreach (['action_data', 'description'] as $field) {
                $row[$field] = ($row[$field] ?? '') !== '' ? $row[$field] : null;
            }
            $options[] = $row;
        }

        if ($menu === null) {
            $menus->create($data, $options, $uploads);
        } else {
            $menus->update($menu, $data, $options, $uploads, $this->optionsRevision);
        }

        DB::afterCommit(static fn () => ReloadFreeSwitchXml::dispatch('IVR menu saved'));
        $this->redirect(route('panel.ivr-menus.index'));
    }

    /** Load the persisted menu, authorizing each edit request before reading child rows. */
    private function existingMenu(): ?IvrMenu
    {
        if ($this->menuUuid === null) {
            return null;
        }

        $menu = IvrMenu::withoutGlobalScope('tenant')
            ->when(! $this->isAdminGuard(), fn ($query) => $query->where('tenant_id', $this->resolveTenantId()))
            ->findOrFail($this->menuUuid);
        $this->assertCanAccessTenantRecord($menu);
        $menu->load(['options' => fn ($query) => $query->orderBy('order')->orderBy('digit')]);

        return $menu;
    }

    /** Describe the saved source without exposing private file paths. */
    private function loadCurrentPrompts(IvrMenu $menu): void
    {
        $active = $menu->prompts()->withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)
            ->where('state', IvrMenuPrompt::Active)->get()->keyBy('slot');
        $recordings = $this->recordingsAvailable && $menu->prompt_recordings
            ? Recording::withoutGlobalScope('tenant')->where('tenant_id', $menu->tenant_id)
                ->whereIn('id', array_values($menu->prompt_recordings))->pluck('name', 'id')
            : collect();

        foreach (IvrPromptService::Slots as $slot => [$field]) {
            $recording = $menu->prompt_recordings[$slot] ?? null;
            $asset = isset($active[$slot])
                ? $active[$slot]->mediaAsset()->where('tenant_id', $menu->tenant_id)->first()
                : ($slot === 'greeting' ? $menu->mediaAsset()->where('tenant_id', $menu->tenant_id)->first() : null);

            if ($recording !== null) {
                $this->currentPrompts[$slot] = ['kind' => 'recording', 'label' => $recordings->get($recording, '')];
            } elseif (isset($active[$slot]) || $asset !== null) {
                $this->currentPrompts[$slot] = ['kind' => 'upload', 'label' => $asset?->original_filename ?? ''];
            } elseif ($menu->{$field} !== null && $menu->{$field} !== '') {
                $this->currentPrompts[$slot] = ['kind' => 'sound', 'label' => basename($menu->{$field})];
            }
        }
    }

    /**
     * Build an explicit slot patch so omitted inputs leave saved sources intact.
     *
     * @return array{array<string, mixed>, array<string, array{source_path: string, original_filename: string, mime_type: string}>, array<string, string>}
     */
    private function promptChanges(?IvrMenu $menu, int $tenantId): array
    {
        $destinations = app(IvrDestinationRenderer::class);
        $data = [];
        $uploads = [];
        $errors = [];

        foreach (IvrPromptService::Slots as $slot => [$field]) {
            $source = $this->promptSources[$slot] ?? 'keep';
            $upload = $this->promptUploads[$slot] ?? null;
            if ($source === 'upload' && $upload !== null) {
                $data[$field] = null;
                $uploads[$slot] = [
                    'source_path' => $upload->getRealPath(),
                    'original_filename' => $upload->getClientOriginalName(),
                    'mime_type' => $upload->getMimeType() ?? 'application/octet-stream',
                ];
            } elseif ($source === 'recording') {
                $identifier = $this->promptRecordings[$slot] ?? '';
                if ($destinations->resolve(IvrDestinationKind::Playback, $identifier, $tenantId) === null) {
                    $errors["promptRecordings.{$slot}"] = __('admin.ivr_editor_recording_invalid');
                } else {
                    $data[$field] = null;
                    $data['prompt_replacements'][$slot] = $identifier;
                }
            } elseif ($source === 'sound') {
                $identifier = $this->promptSounds[$slot] ?? '';
                if ($destinations->resolve(IvrDestinationKind::Sound, $identifier, $tenantId) === null) {
                    $errors["promptSounds.{$slot}"] = __('admin.ivr_editor_sound_invalid');
                } else {
                    $data[$field] = $identifier;
                    $data['prompt_replacements'][$slot] = null;
                }
            } elseif ($source === 'clear' && $slot !== 'greeting') {
                $data[$field] = null;
                $data['prompt_replacements'][$slot] = null;
            } elseif ($slot === 'greeting' && ($source === 'clear' || $menu === null
                || app(IvrRuntimeCompiler::class)->playablePrompt($menu, $slot) === null)) {
                $errors["promptSources.{$slot}"] = __('admin.ivr_editor_greeting_required');
            }
        }

        return [$data, $uploads, $errors];
    }
}
