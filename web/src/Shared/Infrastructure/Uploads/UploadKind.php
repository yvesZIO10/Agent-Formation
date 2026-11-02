<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

enum UploadKind: string
{
    case CHAT = 'chat';
    case SOURCE = 'source';
    case AUDIO = 'audio';
    /** A meeting for Réunions: prepared with ffmpeg when it exceeds the provider's 25 MB (t05). */
    case MEETING = 'meeting';
    case AVATAR = 'avatar';
}
