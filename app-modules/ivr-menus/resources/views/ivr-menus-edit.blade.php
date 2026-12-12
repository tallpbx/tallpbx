<div class="card bg-base-100 shadow-xl">
    <div class="card-body">
        <x-page-header :title="$this->isEdit ? __('admin.edit_ivr_menu') : __('admin.create_ivr_menu')" />

        <form wire:submit="save" class="space-y-6">
            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                @if ($this->tenants->isNotEmpty())
                    <div class="form-control">
                        <label for="tenantId" class="label text-sm font-medium">{{ __('admin.tenant') }}</label>
                        <select wire:model.live="tenantId" id="tenantId" class="select select-sm w-full">
                            <option value="">{{ __('admin.select_tenant') }}</option>
                            @foreach ($tenants as $tenant)
                                <option value="{{ $tenant->id }}">{{ $tenant->name }}</option>
                            @endforeach
                        </select>
                        <x-form-error name="tenantId" />
                        <x-form-error name="tenant_id" />
                    </div>
                @endif
                <div class="form-control">
                    <label for="name" class="label text-sm font-medium">{{ __('admin.name') }}</label>
                    <input wire:model="name" id="name" type="text" class="input input-sm w-full" maxlength="255" required />
                    <x-form-error name="name" />
                </div>
                <div class="form-control">
                    <label for="extension" class="label justify-start gap-2 text-sm font-medium">
                        {{ __('admin.ivr_editor_extension') }}
                        <x-tooltip :tip="__('admin.ivr_editor_extension_help')" position="right">
                            <x-heroicon-o-information-circle class="h-4 w-4 cursor-help text-base-content/60" />
                        </x-tooltip>
                    </label>
                    <input wire:model="extension" id="extension" type="text" inputmode="numeric" pattern="[0-9]{1,20}" maxlength="20" class="input input-sm w-full font-mono" required />
                    <x-form-error name="extension" />
                </div>
            </div>
            <div class="form-control">
                <label for="description" class="label text-sm font-medium">{{ __('admin.description') }}</label>
                <textarea wire:model="description" id="description" class="textarea textarea-sm w-full" rows="2"></textarea>
                <x-form-error name="description" />
            </div>

            <section aria-labelledby="ivr-settings-heading" class="space-y-3">
                <h2 id="ivr-settings-heading" class="text-lg font-semibold">{{ __('admin.ivr_editor_call_settings') }}</h2>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    @foreach ([
                        'timeout' => ['ivr_menu_timeout', 1, 300],
                        'interDigitTimeout' => ['ivr_editor_inter_digit_timeout', 1, 300],
                        'maxFailures' => ['ivr_editor_invalid_limit', 1, 100],
                        'maxTimeouts' => ['ivr_editor_timeout_limit', 1, 100],
                        'digitLength' => ['ivr_editor_min_digits', 0, 20],
                    ] as $field => [$label, $min, $max])
                        <div class="form-control">
                            <label for="{{ $field }}" class="label text-sm font-medium">{{ __('admin.'.$label) }}</label>
                            <input wire:model="{{ $field }}" id="{{ $field }}" type="number" min="{{ $min }}" max="{{ $max }}" class="input input-sm w-full" />
                            <x-form-error :name="$field" />
                        </div>
                    @endforeach

                    <div class="form-control">
                        <label for="cidPrefix" class="label text-sm font-medium">{{ __('admin.ivr_editor_cid_prefix') }}</label>
                        <input wire:model="cidPrefix" id="cidPrefix" type="text" maxlength="20" class="input input-sm w-full" />
                        <x-form-error name="cidPrefix" />
                    </div>
                    <div class="form-control">
                        <label for="ringback" class="label text-sm font-medium">{{ __('admin.ivr_editor_ringback') }}</label>
                        <select wire:model.live="ringback" id="ringback" class="select select-sm w-full">
                            @foreach (['default', ...array_keys(\Modules\IvrMenus\Support\IvrXmlRenderer::Ringbacks), 'custom'] as $preset)
                                <option value="{{ $preset }}">{{ __('admin.ivr_editor_ringback_'.$preset) }}</option>
                            @endforeach
                        </select>
                        <x-form-error name="ringback" />
                    </div>
                    @if ($ringback === 'custom')
                        <div class="form-control">
                            <label for="customRingback" class="label text-sm font-medium">{{ __('admin.ivr_editor_custom_tone') }}</label>
                            <input wire:model="customRingback" id="customRingback" type="text" maxlength="255" class="input input-sm w-full font-mono" />
                            <x-form-error name="customRingback" />
                        </div>
                    @endif
                </div>

                <div class="flex flex-wrap gap-4" wire:loading.class="opacity-70 pointer-events-none" wire:target="save">
                    <label class="label cursor-pointer gap-2 text-sm font-medium">
                        <input wire:model="directDial" wire:loading.attr="disabled" wire:target="save" type="checkbox" class="toggle toggle-sm toggle-success" />
                        {{ __('admin.ivr_editor_direct_dial') }}
                    </label>
                    <label class="label cursor-pointer gap-2 text-sm font-medium">
                        <input wire:model="enabled" wire:loading.attr="disabled" wire:target="save" type="checkbox" class="toggle toggle-sm toggle-success" />
                        {{ __('admin.enabled') }}
                    </label>
                </div>
            </section>

            <section aria-labelledby="ivr-prompts-heading" class="space-y-3">
                <h2 id="ivr-prompts-heading" class="text-lg font-semibold">{{ __('admin.ivr_editor_prompts') }}</h2>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    @foreach (['greeting', 'short', 'invalid', 'exit'] as $slot)
                        <fieldset class="space-y-2 rounded-box border border-base-300 p-3">
                            <legend class="px-1 text-sm font-medium">{{ __('admin.ivr_editor_prompt_'.$slot) }}</legend>
                            @if (isset($currentPrompts[$slot]))
                                <p class="text-xs text-base-content/60">
                                    {{ __('admin.ivr_editor_current_source', ['source' => __('admin.ivr_editor_source_'.$currentPrompts[$slot]['kind'])]) }}
                                    {{ $currentPrompts[$slot]['label'] }}
                                </p>
                            @endif

                            <label for="prompt-source-{{ $slot }}" class="sr-only">{{ __('admin.ivr_editor_prompt_'.$slot) }} {{ __('admin.ivr_editor_source') }}</label>
                            <select wire:model.live="promptSources.{{ $slot }}" id="prompt-source-{{ $slot }}" class="select select-sm w-full">
                                <option value="keep">{{ isset($currentPrompts[$slot]) ? __('admin.ivr_editor_keep_source') : __('admin.none') }}</option>
                                @if ($this->recordingsAvailable)
                                    <option value="recording">{{ __('admin.ivr_editor_source_recording') }}</option>
                                @endif
                                <option value="upload">{{ __('admin.ivr_editor_source_upload') }}</option>
                                <option value="sound">{{ __('admin.ivr_editor_source_sound') }}</option>
                                @if ($slot !== 'greeting' && isset($currentPrompts[$slot]))
                                    <option value="clear">{{ __('admin.ivr_editor_clear_source') }}</option>
                                @endif
                            </select>
                            <x-form-error :name="'promptSources.'.$slot" />

                            @switch($promptSources[$slot] ?? 'keep')
                                @case('recording')
                                    <label for="prompt-recording-{{ $slot }}" class="sr-only">{{ __('admin.ivr_editor_source_recording') }}</label>
                                    <select wire:model="promptRecordings.{{ $slot }}" id="prompt-recording-{{ $slot }}" class="select select-sm w-full">
                                        <option value="">{{ __('admin.ivr_editor_choose_recording') }}</option>
                                        @foreach ($this->destinationChoices['playback'] as $id => $label)
                                            <option value="{{ $id }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    <x-form-error :name="'promptRecordings.'.$slot" />
                                    @break
                                @case('upload')
                                    <label for="prompt-upload-{{ $slot }}" class="sr-only">{{ __('admin.ivr_editor_source_upload') }}</label>
                                    <input wire:model="promptUploads.{{ $slot }}" id="prompt-upload-{{ $slot }}" type="file"
                                        accept="audio/wav,audio/mpeg,audio/ogg,.wav,.mp3,.ogg" class="file-input file-input-sm w-full" />
                                    <x-form-error :name="'promptUploads.'.$slot" />
                                    @break
                                @case('sound')
                                    <label for="prompt-sound-{{ $slot }}" class="sr-only">{{ __('admin.ivr_editor_source_sound') }}</label>
                                    <input wire:model="promptSounds.{{ $slot }}" id="prompt-sound-{{ $slot }}" type="text" maxlength="255"
                                        class="input input-sm w-full font-mono" />
                                    <p class="text-xs text-base-content/60">{{ __('admin.ivr_editor_sound_help') }}</p>
                                    <x-form-error :name="'promptSounds.'.$slot" />
                                    @break
                            @endswitch
                        </fieldset>
                    @endforeach
                </div>
            </section>

            <section aria-labelledby="ivr-fallbacks-heading" class="space-y-3">
                <h2 id="ivr-fallbacks-heading" class="text-lg font-semibold">{{ __('admin.ivr_editor_fallbacks') }}</h2>
                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                    @foreach (['exit', 'invalid', 'timeout'] as $slot)
                        <fieldset class="space-y-2 rounded-box border border-base-300 p-3">
                            <legend class="px-1 text-sm font-medium">{{ __('admin.ivr_editor_fallback_'.$slot) }}</legend>
                            @include('ivr-menus::partials.editor-destination', [
                                'path' => 'fallbacks.'.$slot,
                                'destination' => $fallbacks[$slot] ?? [],
                                'fallback' => true,
                            ])
                        </fieldset>
                    @endforeach
                </div>
            </section>

            <section aria-labelledby="ivr-options-heading" class="space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <h2 id="ivr-options-heading" class="text-lg font-semibold">{{ __('admin.ivr_menu_options') }}</h2>
                    <button type="button" wire:click="addOption" wire:loading.attr="disabled" wire:target="addOption" class="btn btn-outline btn-sm">
                        <span wire:loading.remove wire:target="addOption" class="inline-flex items-center gap-1.5">
                            <x-heroicon-o-plus class="h-4 w-4" />
                            {{ __('admin.ivr_editor_add_option') }}
                        </span>
                        <span wire:loading wire:target="addOption" class="inline-flex items-center gap-1.5">
                            <span class="loading loading-spinner loading-xs"></span>
                            {{ __('admin.ivr_editor_adding_option') }}
                        </span>
                    </button>
                </div>
                @foreach ($options as $key => $option)
                    <fieldset wire:key="ivr-option-{{ $key }}" class="space-y-3 rounded-box border border-base-300 p-3">
                        <legend class="sr-only">{{ __('admin.ivr_menu_options') }} {{ $loop->iteration }}</legend>
                        <div class="grid grid-cols-1 items-start gap-3 md:grid-cols-4">
                            <div>
                                <label for="ivr-digit-{{ $key }}" class="label text-sm font-medium">{{ __('admin.ivr_editor_dtmf') }}</label>
                                <input wire:model="options.{{ $key }}.digit" id="ivr-digit-{{ $key }}" type="text"
                                    pattern="[0-9*#]{1,10}" maxlength="10" class="input input-sm w-full font-mono" />
                                <x-form-error :name="'options.'.$key.'.digit'" />
                            </div>
                            @include('ivr-menus::partials.editor-destination', [
                                'path' => 'options.'.$key,
                                'destination' => $option,
                                'fallback' => false,
                            ])
                            <div>
                                <label for="ivr-description-{{ $key }}" class="label text-sm font-medium">{{ __('admin.description') }}</label>
                                <input wire:model="options.{{ $key }}.description" id="ivr-description-{{ $key }}" type="text" class="input input-sm w-full" />
                                <x-form-error :name="'options.'.$key.'.description'" />
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-3" wire:loading.class="opacity-70 pointer-events-none" wire:target="save, moveOption, removeOption">
                            <div class="flex flex-wrap gap-4">
                                <label class="label cursor-pointer gap-2 text-sm font-medium">
                                    <input wire:model="options.{{ $key }}.enabled" wire:loading.attr="disabled" wire:target="save, moveOption, removeOption" type="checkbox" class="toggle toggle-sm toggle-success" />
                                    {{ __('admin.enabled') }}
                                </label>
                                @if (\Modules\IvrMenus\Enums\IvrDestinationKind::tryFrom($option['action'] ?? '')?->supportsReturn())
                                    <label class="label cursor-pointer gap-2 text-sm font-medium">
                                        <input wire:model="options.{{ $key }}.return_to_menu" wire:loading.attr="disabled" wire:target="save, moveOption, removeOption" type="checkbox" class="toggle toggle-sm toggle-success" />
                                        {{ __('admin.ivr_editor_return') }}
                                    </label>
                                @endif
                            </div>
                            <div class="flex gap-1">
                                <button type="button" wire:click="moveOption(@js((string) $key), -1)" wire:loading.attr="disabled" class="btn btn-ghost btn-xs btn-square"
                                    aria-label="{{ __('admin.ivr_editor_move_up') }}" @disabled($loop->first)>
                                    <x-heroicon-o-chevron-up class="h-4 w-4" />
                                </button>
                                <button type="button" wire:click="moveOption(@js((string) $key), 1)" wire:loading.attr="disabled" class="btn btn-ghost btn-xs btn-square"
                                    aria-label="{{ __('admin.ivr_editor_move_down') }}" @disabled($loop->last)>
                                    <x-heroicon-o-chevron-down class="h-4 w-4" />
                                </button>
                                <button type="button" wire:click="removeOption(@js((string) $key))" wire:loading.attr="disabled" class="btn btn-ghost btn-xs btn-square text-error"
                                    aria-label="{{ __('admin.ivr_editor_remove_option') }}">
                                    <x-heroicon-o-x-mark class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                    </fieldset>
                @endforeach
                <x-form-error name="options" />
            </section>

            <div class="flex items-center gap-3">
                <fieldset wire:loading.attr="disabled" wire:target="promptUploads.greeting, promptUploads.short, promptUploads.invalid, promptUploads.exit, moveOption, removeOption, addOption, tenantId">
                    <x-form-submit-button>
                        {{ $this->isEdit ? __('admin.save') : __('admin.create_ivr_menu') }}
                    </x-form-submit-button>
                </fieldset>
                <a href="{{ route('panel.ivr-menus.index') }}" wire:navigate class="btn btn-ghost btn-sm">{{ __('client.cancel') }}</a>
            </div>
        </form>
    </div>
</div>
