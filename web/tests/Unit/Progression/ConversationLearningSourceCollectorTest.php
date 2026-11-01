<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ConversationLearningSourceCollector;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;

final class ConversationLearningSourceCollectorTest extends TestCase
{
    public function testCollectsConversationMessagesWhenSourceTypeIsAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $message = Fixtures::userMessage($conversation, $user, 'Je dois revoir le budget marketing.');
        Fixtures::assistantMessage($conversation, $message);

        $library = new InMemoryLibraryItemRepository();
        $library->add($conversation);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve professional English',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );

        $sources = (new ConversationLearningSourceCollector($library))->collect($goal);

        self::assertCount(1, $sources);
        self::assertSame(ActivityLearningSourceType::AI_CONVERSATION, $sources[0]->getSourceType());
        self::assertStringContainsString('user: Je dois revoir le budget marketing.', $sources[0]->getSourceText());
    }

    public function testNeverCollectsTemporaryConversationMessages(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->markTemporary(new DateTimeImmutable('+1 day'), \Ai\Domain\ValueObjects\PrivateSessionId::generate());
        $message = Fixtures::userMessage(
            $conversation,
            $user,
            'Sensitive incognito information.'
        );
        Fixtures::assistantMessage($conversation, $message);

        $library = new InMemoryLibraryItemRepository();
        $library->add($conversation);
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve job skills',
            GoalType::JOB_SKILLS,
            CoachType::SKILL
        );

        $sources = (new ConversationLearningSourceCollector($library))->collect($goal);

        self::assertSame([], $sources);
    }

    public function testSkipsConversationCollectionWhenSourceTypeIsNotAllowed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $library = new InMemoryLibraryItemRepository();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Improve job skills',
            GoalType::JOB_SKILLS,
            CoachType::SKILL
        );
        $goal->setAllowedSourceTypes(['task']);

        $sources = (new ConversationLearningSourceCollector($library))->collect($goal);

        self::assertSame([], $sources);
    }
}
