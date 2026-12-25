<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;

/** A tool whose card must say what is about to happen in the words of the server, never in those of the model. */
interface ShownByServer
{
    /**
     * @param array<string,mixed> $input What the model asked, untrusted.
     * @return array<string,mixed> What is kept, shown on the card, then run. It throws when there is nothing to agree to.
     */
    public function shown(ConversationEntity $conversation, array $input): array;
}
