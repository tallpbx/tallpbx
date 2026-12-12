@php
    $action = $destination['action'] ?? '';
    $identifier = $destination['action_data'] ?? '';
    $kind = \Modules\IvrMenus\Enums\IvrDestinationKind::tryFrom($action);
    $targetChoices = $this->destinationChoices[$action] ?? null;
    $rawPlayback = ! $fallback && \Modules\IvrMenus\Livewire\Validation\IvrMenuValidation::isRawPlayback($kind, $identifier);
@endphp

<div>
    <label for="{{ $path }}-action" class="label text-sm font-medium">{{ __('admin.ivr_editor_destination') }}</label>
    <select wire:model.live="{{ $path }}.action" id="{{ $path }}-action" class="select select-sm w-full">
        <option value="">{{ $fallback ? __('admin.none') : __('admin.ivr_editor_choose_destination') }}</option>
        @if ($action !== '' && $kind === null)
            <option value="{{ $action }}">{{ __('admin.ivr_editor_legacy_action', ['action' => $action]) }}</option>
        @endif
        @foreach (\Modules\IvrMenus\Enums\IvrDestinationKind::cases() as $candidate)
            @if ((! $fallback || ! $candidate->isNavigation()) && ($candidate->value !== 'playback' || $this->recordingsAvailable || $action === 'playback'))
                <option value="{{ $candidate->value }}">{{ __('admin.ivr_editor_kind_'.$candidate->value) }}</option>
            @endif
        @endforeach
    </select>
    @if ($rawPlayback)
        <p class="text-xs text-base-content/60">{{ __('admin.ivr_editor_legacy_action', ['action' => $action]) }}</p>
    @endif
    <x-form-error :name="$path.'.action'" />
</div>

<div wire:key="{{ $path }}-target-{{ $action }}">
    @if ($kind !== null && ! $kind->isNavigation())
        <label for="{{ $path }}-data" class="label text-sm font-medium">{{ __('admin.ivr_editor_target') }}</label>
        @if ($targetChoices !== null)
            <select wire:model="{{ $path }}.action_data" id="{{ $path }}-data" class="select select-sm w-full">
                <option value="">{{ __('admin.ivr_editor_choose_target') }}</option>
                @if ($identifier !== '' && ! isset($targetChoices[$identifier]))
                    <option value="{{ $identifier }}">{{ __('admin.ivr_editor_saved_target', ['target' => $identifier]) }}</option>
                @endif
                @foreach ($targetChoices as $id => $label)
                    <option value="{{ $id }}">{{ $label }}</option>
                @endforeach
            </select>
        @else
            <input wire:model="{{ $path }}.action_data" id="{{ $path }}-data" type="text" maxlength="255"
                class="input input-sm w-full font-mono" @if ($action === 'external') inputmode="tel" @endif />
            @if ($action === 'sound')
                <p class="text-xs text-base-content/60">{{ __('admin.ivr_editor_sound_help') }}</p>
            @endif
        @endif
    @elseif ($action !== '' && $kind === null)
        <p class="text-xs text-base-content/60">{{ __('admin.ivr_editor_legacy_action_help') }}</p>
        @if ($identifier !== '')
            <p class="break-all font-mono text-xs text-base-content/60">{{ $identifier }}</p>
        @endif
    @endif
    <x-form-error :name="$path.'.action_data'" />
</div>
