<?php

declare(strict_types=1);

namespace Conversation\Domain\ValueObjects;

/** A call of Claude to a tool. PENDING: it needs the click of the creator before it runs. */
enum ToolCallStatus: string
{
    case PENDING = 'pending';
    case DONE = 'done';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
}
