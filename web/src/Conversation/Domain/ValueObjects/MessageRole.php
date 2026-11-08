<?php

declare(strict_types=1);

namespace Conversation\Domain\ValueObjects;

/** Who wrote a message. Tool results go to Claude as a user message, hidden from the thread. */
enum MessageRole: string
{
    case USER = 'user';
    case ASSISTANT = 'assistant';
}
