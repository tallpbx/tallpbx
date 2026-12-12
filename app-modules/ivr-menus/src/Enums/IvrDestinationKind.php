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
}
