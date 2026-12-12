<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Support;

use Modules\IvrMenus\Models\IvrMenu;

/** Resolved prompts and actions shared by the native menu and dialplan renderers. */
final readonly class IvrRuntimeMenu
{
    /**
     * @param  list<array{id: string, digit: string, application: string, data: string, returns: bool}>  $options
     * @param  array<int|string, string>  $directDial
     * @param  array{application: string, data: string}|null  $exit
     * @param  array{application: string, data: string}|null  $invalid
     * @param  array{application: string, data: string}|null  $timeout
     */
    public function __construct(
        public IvrMenu $menu,
        public ?string $greeting,
        public ?string $shortSound,
        public ?string $invalidSound,
        public ?string $exitSound,
        public array $options,
        public array $directDial,
        public ?array $exit,
        public ?array $invalid,
        public ?array $timeout,
    ) {}

    /** Require a greeting and at least one effective digit sequence. */
    public function isInteractive(): bool
    {
        return $this->greeting !== null && ($this->options !== [] || $this->directDial !== []);
    }

    /** Size the collector for the longest effective digit sequence. */
    public function digitLength(): int
    {
        return max(1, $this->menu->digit_length, ...array_map(strlen(...), [...array_column($this->options, 'digit'), ...array_map(strval(...), array_keys($this->directDial))]));
    }

    /** Return the stable destination for a protected dialplan action. */
    public function actionName(string $action): string
    {
        return 'ivr_action_'.$this->menu->id.'_'.$action;
    }
}
