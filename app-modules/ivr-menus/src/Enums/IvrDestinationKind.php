<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Enums;

/** Destination types accepted by the native IVR renderer. */
enum IvrDestinationKind: string
{
    case Extension = 'extension';
    case RingGroup = 'ring_group';
    case Voicemail = 'voicemail';
    case Conference = 'conference';
    case Queue = 'queue';
    case External = 'external';
    case Playback = 'playback';
    case Sound = 'sound';
    case Submenu = 'submenu';
    case Back = 'back';
    case Top = 'top';
    case Exit = 'exit';

    /** Determine whether an option can keep or return the caller to this menu. */
    public function supportsReturn(): bool
    {
        return in_array($this, [self::Extension, self::RingGroup, self::Playback, self::Sound], true);
    }

    /** Determine whether the destination only makes sense inside a native menu. */
    public function isNavigation(): bool
    {
        return in_array($this, [self::Back, self::Top, self::Exit], true);
    }
}
