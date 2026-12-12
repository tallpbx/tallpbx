<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Support;

use App\Services\DialplanContext;
use App\Support\Xml\XmlWriter;
use Modules\IvrMenus\Models\IvrMenu;

/** Renders the native menu and the tenant dialplan actions it can invoke. */
class IvrXmlRenderer
{
    public const string CustomRingbackPattern = '~\Atone_stream://[0-9(),.%;= ]+\z~';

    public const array Ringbacks = [
        'us-ring' => 'tone_stream://%(2000,4000,440,480)',
        'uk-ring' => 'tone_stream://%(400,200,400,450)',
        'fr-ring' => 'tone_stream://%(1500,3500,440)',
        'de-ring' => 'tone_stream://%(1000,4000,425)',
    ];

    /** Share the runtime compiler and tenant contexts across XML builders. */
    public function __construct(private readonly IvrRuntimeCompiler $compiler, private readonly DialplanContext $contexts) {}

    /** Build the native configuration for a single reachable menu tree. */
    public function configuration(?int $tenantId, string $root): string
    {
        $menus = $tenantId === null ? [] : $this->compiler->forRoot($tenantId, $root);
        $xml = (new XmlWriter)->startDocument()
            ->openTag('document', ['type' => 'freeswitch/xml'])
            ->openTag('section', ['name' => 'configuration'], 2)
            ->openTag('configuration', ['name' => 'ivr.conf', 'description' => 'IVR menus'], 4)
            ->openTag('menus', [], 6);

        foreach ($menus as $name => $compiled) {
            if ($compiled->isInteractive()) {
                $this->writeMenu($xml, $compiled, $menus, $name === $root);
            }
        }

        return $xml->closeTag('menus', 6)->closeTag('configuration', 4)->closeTag('section', 2)->closeTag('document', 0, false)->toString();
    }

    /** @param array<string, IvrRuntimeMenu> $menus */
    private function writeMenu(XmlWriter $xml, IvrRuntimeMenu $compiled, array $menus, bool $isRoot): void
    {
        $menu = $compiled->menu;
        $xml->openTag('menu', [
            'name' => $menu->runtimeName(),
            'greet-long' => $compiled->greeting,
            'greet-short' => $compiled->shortSound,
            'invalid-sound' => $compiled->invalidSound,
            'digit-len' => $compiled->digitLength(),
            'timeout' => ($menu->timeout > 0 ? $menu->timeout : 10) * 1000,
            'inter-digit-timeout' => ($menu->inter_digit_timeout > 0 ? $menu->inter_digit_timeout : 3) * 1000,
            'max-failures' => $menu->max_failures > 0 ? $menu->max_failures : 3,
            'max-timeouts' => $menu->max_timeouts > 0 ? $menu->max_timeouts : 3,
            'exec-on-max-failures' => 'transfer '.$this->transfer($menu, $compiled->actionName('invalid')),
            'exec-on-max-timeouts' => 'transfer '.$this->transfer($menu, $compiled->actionName('timeout')),
        ], 8);

        foreach ($compiled->options as $option) {
            $entry = $this->nativeEntry($compiled, $option, $menus, $isRoot);
            if ($entry !== null) {
                $xml->selfClosingTag('entry', $entry + ['digits' => $option['digit']], 10);
            }
        }

        foreach (array_keys($compiled->directDial) as $number) {
            $xml->selfClosingTag('entry', [
                'action' => 'menu-exec-app',
                'digits' => $number,
                'param' => 'transfer '.$this->transfer($menu, $compiled->actionName('direct_'.$number)),
            ], 10);
        }

        $xml->closeTag('menu', 8);
    }

    /**
     * @param  array{id: string, digit: string, application: string, data: string, returns: bool}  $option
     * @param  array<string, IvrRuntimeMenu>  $menus
     * @return array{action: string, param?: string}|null
     */
    private function nativeEntry(IvrRuntimeMenu $compiled, array $option, array $menus, bool $isRoot): ?array
    {
        $application = $option['application'];
        $data = $option['data'];

        if (in_array($application, ['menu-back', 'menu-top'], true) || ($application === 'menu-exit' && $isRoot)) {
            return ['action' => $application];
        }

        if ($application === 'menu-exit') {
            $action = $compiled->actionName('exit');
        } elseif ($application === 'menu-sub') {
            if (! isset($menus[$data])) {
                return null;
            }
            if ($menus[$data]->isInteractive()) {
                return ['action' => 'menu-sub', 'param' => $data];
            }
            $action = $compiled->actionName($option['id']);
        } elseif ($application === 'playback' && $option['returns']) {
            return ['action' => 'menu-play-sound', 'param' => $data];
        } else {
            $action = $compiled->actionName($option['id']);
        }

        return ['action' => 'menu-exec-app', 'param' => 'transfer '.$this->transfer($compiled->menu, $action)];
    }

    /** Render entries only into the owning tenant’s internal context. */
    public function dialplan(int $tenantId, string $context): ?string
    {
        if ($context !== $this->contexts->internal((string) $tenantId)) {
            return null;
        }

        $menus = $this->compiler->forTenant($tenantId);
        if ($menus === []) {
            return null;
        }

        $xml = new XmlWriter;
        foreach ($menus as $compiled) {
            $this->writeDialplan($xml, $compiled, $menus);
        }

        return $xml->toString();
    }

    /** @param array<string, IvrRuntimeMenu> $menus */
    private function writeDialplan(XmlWriter $xml, IvrRuntimeMenu $compiled, array $menus): void
    {
        $menu = $compiled->menu;
        $aliases = [$menu->entryName()];

        if ($menu->extension !== null) {
            $aliases[] = $menu->extension;
        }
        // Menus created by the existing, unnumbered editor remain reachable until it requires a number.
        $legacy = $menu->legacy_name ?? ($menu->extension === null ? $menu->name : null);
        if ($legacy !== null && $legacy !== '') {
            $aliases[] = $legacy;
        }

        $patterns = array_map(preg_quote(...), array_unique($aliases));
        $expression = count($patterns) === 1 ? '^'.$patterns[0].'$' : '^(?:'.implode('|', $patterns).')$';
        $xml->openTag('extension', ['name' => $menu->entryName()], 6)
            ->openTag('condition', ['field' => 'destination_number', 'expression' => $expression], 8);
        $this->application($xml, 'answer');
        $this->application($xml, 'set', 'tallpbx_ivr_tenant='.$menu->tenant_id);
        $this->presentation($xml, $menu);

        if ($compiled->isInteractive()) {
            // Reserve D as the terminator so '*' and '#' remain ordinary selectable keys.
            $this->application($xml, 'set', 'ivr_menu_terminator=D');
            $this->application($xml, 'ivr', $menu->runtimeName());
        } elseif ($compiled->greeting !== null) {
            $this->application($xml, 'playback', $compiled->greeting);
        }

        $this->application($xml, 'transfer', $this->transfer($menu, $compiled->actionName('exit')));
        $xml->closeTag('condition', 8)->closeTag('extension', 6);

        $exit = $this->terminalActions($compiled->exit);
        if ($compiled->exitSound !== null) {
            array_unshift($exit, ['application' => 'playback', 'data' => $compiled->exitSound]);
        }
        $this->writeAction($xml, $compiled, 'exit', $exit);

        if (! $compiled->isInteractive()) {
            return;
        }

        $this->writeAction($xml, $compiled, 'invalid', $compiled->invalid === null ? $exit : $this->terminalActions($compiled->invalid));
        $this->writeAction($xml, $compiled, 'timeout', $compiled->timeout === null ? $exit : $this->terminalActions($compiled->timeout));
        foreach ($compiled->directDial as $number => $leg) {
            $this->writeAction($xml, $compiled, 'direct_'.$number, $this->terminalActions(['application' => 'bridge', 'data' => $leg]));
        }
        foreach ($compiled->options as $option) {
            $actions = $this->optionActions($compiled, $option, $menus);
            if ($actions !== []) {
                $this->writeAction($xml, $compiled, $option['id'], $actions);
            }
        }
    }

    /**
     * @param  array{id: string, digit: string, application: string, data: string, returns: bool}  $option
     * @param  array<string, IvrRuntimeMenu>  $menus
     * @return list<array{application: string, data: string}>
     */
    private function optionActions(IvrRuntimeMenu $compiled, array $option, array $menus): array
    {
        $application = $option['application'];
        if ($application === 'menu-sub') {
            $submenu = $menus[$option['data']] ?? null;

            return $submenu === null || $submenu->isInteractive() ? [] : [[
                'application' => 'transfer',
                'data' => $this->transfer($submenu->menu, $submenu->menu->entryName()),
            ]];
        }

        if (str_starts_with($application, 'menu-') || ($application === 'playback' && $option['returns'])) {
            return [];
        }

        $action = ['application' => $application, 'data' => $option['data']];
        if ($application === 'bridge' && $option['returns']) {
            return [
                ['application' => 'set', 'data' => 'hangup_after_bridge=false'],
                ['application' => 'set', 'data' => 'continue_on_fail=USER_BUSY,NO_ANSWER,NO_USER_RESPONSE,USER_NOT_REGISTERED,SUBSCRIBER_ABSENT'],
                $action,
                ['application' => 'transfer', 'data' => $this->transfer($compiled->menu, $compiled->menu->entryName())],
            ];
        }

        return $this->terminalActions($action);
    }

    /**
     * @param  array{application: string, data: string}|null  $action
     * @return list<array{application: string, data: string}>
     */
    private function terminalActions(?array $action): array
    {
        $actions = [];
        if ($action !== null) {
            if ($action['application'] === 'callcenter') {
                $actions[] = ['application' => 'set', 'data' => 'cc_export_vars=tenant_id'];
            }
            $actions[] = $action;
        }
        if (($action['application'] ?? null) !== 'transfer') {
            $actions[] = ['application' => 'hangup', 'data' => 'NORMAL_CLEARING'];
        }

        return $actions;
    }

    /** @param list<array{application: string, data: string}> $actions */
    private function writeAction(XmlWriter $xml, IvrRuntimeMenu $compiled, string $action, array $actions): void
    {
        $name = $compiled->actionName($action);
        $xml->openTag('extension', ['name' => $name], 6)
            ->selfClosingTag('condition', ['field' => 'destination_number', 'expression' => '^'.preg_quote($name).'$', 'break' => 'on-false'], 8)
            ->openTag('condition', ['field' => '${tallpbx_ivr_tenant}', 'expression' => '^'.$compiled->menu->tenant_id.'$'], 8);

        foreach ($actions as $definition) {
            $this->application($xml, $definition['application'], $definition['data']);
        }

        $xml->selfClosingTag('anti-action', ['application' => 'hangup', 'data' => 'CALL_REJECTED'], 10)
            ->closeTag('condition', 8)->closeTag('extension', 6);
    }

    /** Apply the menu presentation settings on entry. */
    private function presentation(XmlWriter $xml, IvrMenu $menu): void
    {
        $ringback = self::Ringbacks[$menu->ringback] ?? null;
        if ($ringback === null && $menu->ringback !== null && preg_match(self::CustomRingbackPattern, $menu->ringback)) {
            $ringback = $menu->ringback;
        }
        if ($ringback !== null) {
            $this->application($xml, 'set', 'ringback='.$ringback);
            $this->application($xml, 'set', 'transfer_ringback='.$ringback);
        }
        if ($menu->cid_prefix !== null && $menu->cid_prefix !== '' && ! preg_match('/[\x00-\x1f\x7f$]/', $menu->cid_prefix)) {
            // Read the channel caller profile each time, never the prefixed effective value.
            $this->application($xml, 'set', 'effective_caller_id_name='.$menu->cid_prefix.'${caller_id_name}');
        }
    }

    /** Build a transfer within the owning tenant’s internal context. */
    private function transfer(IvrMenu $menu, string $destination): string
    {
        return $destination.' XML '.$this->contexts->internal((string) $menu->tenant_id);
    }

    /** Write a dialplan application and its arguments. */
    private function application(XmlWriter $xml, string $application, ?string $data = null): void
    {
        $xml->selfClosingTag('action', ['application' => $application, 'data' => $data], 10);
    }
}
