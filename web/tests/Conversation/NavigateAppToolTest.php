<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\Tools\NavigateAppTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

final class NavigateAppToolTest extends TestCase
{
    public function testRegisteredAndNavigatesToAllowedScreens(): void
    {
        self::assertContains(NavigateAppTool::class, ConversationModuleBootstrapper::TOOLS);

        $tool = new NavigateAppTool();
        $conv = $this->createStub(ConversationEntity::class);
        $conv->method('getId')->willReturn(new Id('01a21744-93a9-7287-92b3-4307cba51de7'));
        $user = $this->createStub(UserEntity::class);

        $paths = $tool->call($conv, $user, ['page' => 'paths']);
        self::assertTrue($paths['navigated']);
        self::assertSame('/app/paths', $paths['route']);
        self::assertSame('Parcours', $paths['label']);

        $course = $tool->call($conv, $user, ['page' => 'courses', 'item_id' => '01a1df16-466c-73ab-9312-b18e6a3af4a8']);
        self::assertSame('/app/courses/01a1df16-466c-73ab-9312-b18e6a3af4a8', $course['route']);

        $insp = $tool->call($conv, $user, ['page' => 'inspiration', 'tab' => 'made']);
        self::assertSame('/app/inspiration?tab=made', $insp['route']);

        $chat = $tool->call($conv, $user, ['page' => 'chat']);
        self::assertSame('/app/chat/01a21744-93a9-7287-92b3-4307cba51de7', $chat['route']);
    }

    public function testRejectsUnknownPageAndInvalidItemId(): void
    {
        $tool = new NavigateAppTool();
        $conv = $this->createStub(ConversationEntity::class);
        $user = $this->createStub(UserEntity::class);

        try {
            $tool->call($conv, $user, ['page' => 'admin']);
            self::fail('Expected unknown page to throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Page inconnue', $e->getMessage());
        }

        try {
            $tool->call($conv, $user, ['page' => 'paths', 'item_id' => '../secret']);
            self::fail('Expected invalid UUID to throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('UUID invalide', $e->getMessage());
        }
    }
}
