<?php

declare(strict_types=1);

namespace Ai\Application;

use Doctrine\DBAL\Connection;
use Learning\Application\Certificates;

/**
 * The model and the effort of each chat, set in the back office: nobody else chooses, and no client reads them.
 * Read at each question: an option injected stays as it was in a long process.
 */
final readonly class ChatModels
{
    public const CREATOR = 'creator';
    public const SOP = 'sop';
    /** Its model alone: a quiz is written at once. Nothing set: the fast model. */
    public const QUIZ = 'quiz';

    /** The newest Sonnet, until the back office says otherwise. */
    public const CREATOR_DEFAULT = 'demobox-standard';

    public function __construct(private Connection $db)
    {
    }

    /** @return array{?string, ?string} The key of the model and the effort; null: the one by default. */
    public function of(string $chat): array
    {
        $set = Certificates::platform($this->db, 'ai');
        $read = static fn(string $key): ?string => trim((string) ($set[$key] ?? '')) ?: null;

        return [$read("{$chat}_model"), $read("{$chat}_effort")];
    }
}
