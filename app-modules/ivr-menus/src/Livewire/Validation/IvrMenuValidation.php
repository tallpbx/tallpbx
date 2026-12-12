<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Livewire\Validation;

use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\IvrMenus\Enums\IvrDestinationKind;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Support\IvrDestinationRenderer;
use Modules\IvrMenus\Support\IvrXmlRenderer;

/** Validate IVR settings and destinations in the menu's owning tenant. */
class IvrMenuValidation
{
    public const string Dtmf = '/\A[0-9*#]{1,10}\z/';

    /** @return array<string, list<mixed>> */
    public static function rules(?string $menuUuid, ?int $tenantId): array
    {
        $name = Rule::unique('ivr_menus', 'name')->where('tenant_id', $tenantId);
        if ($menuUuid !== null) {
            $name->ignore($menuUuid);
        }

        return [
            'tenantId' => ['required', 'integer', 'exists:tenants,id'],
            'name' => ['required', 'string', 'max:255', $name],
            'extension' => ['required', 'string', 'regex:/\A[0-9]{1,20}\z/'],
            'description' => ['nullable', 'string', 'max:65535'],
            'timeout' => ['required', 'integer', 'min:1', 'max:300'],
            'interDigitTimeout' => ['required', 'integer', 'min:1', 'max:300'],
            'maxFailures' => ['required', 'integer', 'min:1', 'max:100'],
            'maxTimeouts' => ['required', 'integer', 'min:1', 'max:100'],
            'digitLength' => ['required', 'integer', 'min:0', 'max:20'],
            'ringback' => ['required', Rule::in(['default', 'custom', ...array_keys(IvrXmlRenderer::Ringbacks)])],
            'customRingback' => ['exclude_unless:ringback,custom', 'required', 'string', 'max:255', 'regex:'.IvrXmlRenderer::CustomRingbackPattern],
            'cidPrefix' => ['nullable', 'string', 'max:20', 'not_regex:/[\x00-\x1f\x7f$]/'],
            'promptSources' => ['array:greeting,short,invalid,exit'],
            'promptSources.*' => ['required', Rule::in(['keep', 'upload', 'recording', 'sound', 'clear'])],
            'promptUploads' => ['array:greeting,short,invalid,exit'],
            'promptUploads.*' => ['exclude_unless:promptSources.*,upload', 'nullable', 'file', 'mimes:wav,mp3,ogg', 'max:25600'],
            'promptRecordings' => ['array:greeting,short,invalid,exit'],
            'promptRecordings.*' => ['exclude_unless:promptSources.*,recording', 'nullable', 'uuid'],
            'promptSounds' => ['array:greeting,short,invalid,exit'],
            'promptSounds.*' => ['exclude_unless:promptSources.*,sound', 'nullable', 'string', 'max:255'],
            'fallbacks' => ['array:exit,invalid,timeout'],
            'fallbacks.*' => ['array:action,action_data'],
            'fallbacks.*.action' => ['nullable', 'string', 'max:255'],
            'fallbacks.*.action_data' => ['nullable', 'string', 'max:255'],
            'options' => ['array'],
            'options.*' => ['required', 'array:digit,action,action_data,description,return_to_menu,enabled'],
            'options.*.digit' => ['required', 'string', 'regex:'.self::Dtmf, 'distinct:strict'],
            'options.*.action' => ['required', 'string', 'max:255'],
            'options.*.action_data' => ['nullable', 'string', 'max:255'],
            'options.*.description' => ['nullable', 'string', 'max:65535'],
            'options.*.return_to_menu' => ['boolean'],
            'options.*.enabled' => ['boolean'],
        ];
    }

    /**
     * Check the same concrete targets the switch can resolve. Retain an unmapped
     * legacy action only if it matches the original row on this menu.
     *
     * @param  array<array-key, array<string, mixed>>  $options
     * @param  array<string, array<string, mixed>>  $fallbacks
     */
    public static function validateDestinations(array $options, array $fallbacks, int $tenantId, ?IvrMenu $menu): void
    {
        $resolver = app(IvrDestinationRenderer::class);
        $errors = [];

        foreach ($fallbacks as $slot => $destination) {
            $action = $destination['action'] ?? '';
            if ($action === '') {
                continue;
            }

            $kind = IvrDestinationKind::tryFrom($action);
            if ($kind === null || $kind->isNavigation()) {
                $errors["fallbacks.{$slot}.action"] = __('admin.ivr_editor_destination_invalid');
            } elseif (! self::resolves($resolver, $kind, $destination['action_data'] ?? '', $tenantId, $menu)) {
                $errors["fallbacks.{$slot}.action_data"] = __('admin.ivr_editor_target_invalid');
            }
        }

        foreach ($options as $key => $option) {
            $kind = IvrDestinationKind::tryFrom($option['action']);
            $identifier = $option['action_data'] ?? '';
            if ($kind === null || ($menu?->legacy_name !== null && self::isRawPlayback($kind, $identifier))) {
                $original = $tenantId === $menu?->tenant_id ? $menu->options->firstWhere('id', $key) : null;
                if ($original === null || $original->digit !== $option['digit'] || $original->action !== $option['action']
                    || ($original->action_data ?? '') !== $identifier) {
                    $errors["options.{$key}.action"] = __('admin.ivr_editor_destination_invalid');
                }
            } elseif (! self::resolves($resolver, $kind, $identifier, $tenantId, $menu)) {
                $errors["options.{$key}.action_data"] = __('admin.ivr_editor_target_invalid');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Identify saved playback paths that need remapping to a supported source. */
    public static function isRawPlayback(?IvrDestinationKind $kind, string $identifier): bool
    {
        return $kind === IvrDestinationKind::Playback && $identifier !== '' && ! Str::isUuid($identifier);
    }

    /** Reject a menu pointing to itself and resolve all other targets through the runtime contract. */
    private static function resolves(IvrDestinationRenderer $resolver, IvrDestinationKind $kind, string $identifier, int $tenantId, ?IvrMenu $menu): bool
    {
        return ($kind !== IvrDestinationKind::Submenu || $identifier !== $menu?->id)
            && $resolver->resolve($kind, $identifier, $tenantId) !== null;
    }
}
