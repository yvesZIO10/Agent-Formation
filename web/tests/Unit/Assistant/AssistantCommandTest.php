<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Assistant\Application\Commands\UpdateAssistantCommand;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;

final class AssistantCommandTest extends TestCase
{
    public function testUpdateAssistantCursorSettersAcceptNull(): void
    {
        $cmd = new UpdateAssistantCommand(new Id());

        $cmd->setBefore(null);
        $cmd->setAfter(null);

        self::assertNull($cmd->before);
        self::assertNull($cmd->after);
    }
}
