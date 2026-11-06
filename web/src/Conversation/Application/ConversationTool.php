<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;

/**
 * What Claude can do from the thread. A tool acts in the company of the
 * thread and with the rights of its creator, nothing more: `call` gets both.
 *
 * Whether a tool waits for a click is not the tool's to say: see
 * ConversationToolbox::CONFIRMED.
 */
interface ConversationTool
{
    /** The name Claude calls, as in the brief: `start_recording`. */
    public function name(): string;

    /** The `tools` entry of the Messages API: name, description, input_schema. */
    public function definition(): array;

    /**
     * @param array<string,mixed> $input What Claude asked, untrusted.
     * @return array<string,mixed> What Claude reads back.
     */
    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array;
}
