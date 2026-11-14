<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;

/**
 * A tool that waits for a click in some cases only, said by what is stored
 * (a course already published), never by what Claude writes.
 */
interface ConfirmedWhen
{
    /** @param array<string,mixed> $input What Claude asked, untrusted. */
    public function needsConfirmation(ConversationEntity $conversation, array $input): bool;
}
