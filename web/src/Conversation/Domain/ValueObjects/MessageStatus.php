<?php

declare(strict_types=1);

namespace Conversation\Domain\ValueObjects;

/** Where an assistant message stands. WAITING: a tool call waits for the click of the creator. */
enum MessageStatus: string
{
    case STREAMING = 'streaming';
    case COMPLETE = 'complete';
    case WAITING = 'waiting';
    case FAILED = 'failed';
}
