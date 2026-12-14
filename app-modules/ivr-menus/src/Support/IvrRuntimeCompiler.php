<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Support;

use App\Services\DialplanContext;
use App\Services\FreeSwitchSoundManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\IvrMenus\Enums\IvrDestinationKind;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Services\IvrPromptService;

/** Compiles effective destinations and keeps traversal inside the owning tenant. */
class IvrRuntimeCompiler
{
    /** Set up destination and prompt resolution for both XML builders. */
    public function __construct(
        private readonly IvrDestinationRenderer $destinations,
        private readonly IvrPromptService $prompts,
        private readonly FreeSwitchSoundManager $sounds,
        private readonly DialplanContext $contexts,
    ) {}

    /** @return array<string, IvrRuntimeMenu> keyed by native menu name */
    public function forTenant(int $tenantId): array
    {
        $numbers = null;
        $menus = [];

        foreach ($this->menus($tenantId)->orderBy('id')->get() as $menu) {
            $menus[$menu->runtimeName()] = $this->compile($menu, $numbers);
        }

        return $menus;
    }

    /** @return array<string, IvrRuntimeMenu> keyed by native menu name, root first */
    public function forRoot(int $tenantId, string $root): array
    {
        $pending = [$root];
        $visited = [];
        $numbers = null;
        $menus = [];

        for ($offset = 0; isset($pending[$offset]); $offset++) {
            $name = $pending[$offset];
            if (isset($visited[$name]) || ! str_starts_with($name, 'ivr_') || ! Str::isUuid(substr($name, 4))) {
                continue;
            }

            $visited[$name] = true;
            $menu = $this->menus($tenantId)->find(substr($name, 4));
            if ($menu === null) {
                continue;
            }

            $compiled = $menus[$name] = $this->compile($menu, $numbers);
            if ($compiled->isInteractive()) {
                foreach ($compiled->options as $option) {
                    if ($option['application'] === 'menu-sub') {
                        $pending[] = $option['data'];
                    }
                }
            }
        }

        return $menus;
    }

    /** @return Builder<IvrMenu> */
    private function menus(int $tenantId): Builder
    {
        return IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $tenantId)->where('enabled', true)
            ->with(['options' => fn ($query) => $query->where('enabled', true)->orderBy('order')->orderBy('digit')]);
    }

    /** @param array<int|string, string>|null $numbers */
    private function compile(IvrMenu $menu, ?array &$numbers): IvrRuntimeMenu
    {
        $options = [];
        $configuredDigits = [];
        foreach ($menu->options as $option) {
            if (! preg_match('/\A[0-9*#]{1,10}\z/', $option->digit)) {
                continue;
            }

            // Reserve every enabled configured digit, even when its target is stale,
            // so a configured option cannot silently become a direct-dial bridge.
            $configuredDigits[$option->digit] = true;

            $kind = IvrDestinationKind::tryFrom($option->action);
            if ($kind === null) {
                continue;
            }

            $action = $this->destinations->resolve($kind, $option->action_data ?? '', $menu->tenant_id, $option->id);
            if ($action === null || ($kind === IvrDestinationKind::Submenu && $action['data'] === $menu->runtimeName())) {
                continue;
            }

            $options[] = $action + [
                'id' => $option->id,
                'digit' => $option->digit,
                'returns' => $option->return_to_menu && $kind->supportsReturn(),
            ];
        }

        $directDial = [];
        if ($menu->direct_dial) {
            $numbers ??= $this->destinations->directDialLegs($menu->tenant_id);
            $directDial = array_diff_key($numbers, array_column($options, 'digit', 'digit'), $configuredDigits);
        }

        return new IvrRuntimeMenu(
            $menu,
            $this->playablePrompt($menu, 'greeting'),
            $this->playablePrompt($menu, 'short'),
            $this->playablePrompt($menu, 'invalid'),
            $this->playablePrompt($menu, 'exit'),
            $options,
            $directDial,
            $this->fallback($menu, $menu->exit_kind, $menu->exit_data),
            $this->fallback($menu, $menu->invalid_kind, $menu->invalid_data),
            $this->fallback($menu, $menu->timeout_kind, $menu->timeout_data),
        );
    }

    /** @return array{application: string, data: string}|null */
    private function fallback(IvrMenu $menu, ?string $kind, ?string $data): ?array
    {
        $kind = $kind === null ? null : IvrDestinationKind::tryFrom($kind);
        if ($kind === null || $kind->isNavigation()) {
            return null;
        }

        $action = $this->destinations->resolve($kind, $data ?? '', $menu->tenant_id, $menu->id);
        if ($action !== null && $kind === IvrDestinationKind::Submenu) {
            return $action['data'] === $menu->runtimeName() ? null : [
                'application' => 'transfer',
                'data' => 'ivr_entry_'.substr($action['data'], 4).' XML '.$this->contexts->internal((string) $menu->tenant_id),
            ];
        }

        return $action;
    }

    /** Resolve a readable prompt to a path FreeSWITCH can play. */
    public function playablePrompt(IvrMenu $menu, string $slot): ?string
    {
        $path = $this->prompts->resolvePath($menu, $slot);
        if ($path === null || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return null;
        }

        // The bundled silence generator is also used by local test announcements.
        if (preg_match('~\Asilence_stream://[0-9]+\z~', $path)) {
            return $path;
        }

        $prefix = '$${sounds_dir}/';
        $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
        if (str_contains($relative, '://') || str_contains($relative, '$')) {
            return null;
        }

        $root = realpath($this->sounds->getSoundsDirectory());
        $absolute = str_starts_with($path, '/');
        $file = $absolute ? realpath($path) : ($root === false ? false : realpath($root.'/'.$relative));
        if ($file === false || (! $absolute && ! str_starts_with($file, $root.DIRECTORY_SEPARATOR))) {
            return null;
        }

        return is_file($file) && is_readable($file) && ! preg_match('/[\x00-\x1f\x7f$]/', $file) ? $file : null;
    }
}
