<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\ValueObjects\Content;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachDocumentLearningSourceCollector;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;

final class CoachDocumentLearningSourceCollectorTest extends TestCase
{
    public function testCollectsOnlyCurrentUsersNonEmptyDocuments(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser, $otherWorkspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Prioriser mon travail',
            GoalType::PRODUCTIVITY,
            CoachType::PRODUCTIVITY
        );

        $repo = new InMemoryLibraryItemRepository();
        $document = Fixtures::document($workspace, $user, 'Plan ADS');
        $document->setContent(new Content('Livrer la priorisation ADS avant vendredi.'));
        $repo->add($document);

        $editorOnly = Fixtures::document($workspace, $user, 'Brief client');
        $editorOnly->setEditorValue([
            'blocks' => [
                ['type' => 'paragraph', 'data' => ['text' => 'Clarifier le budget client ADS.']],
            ],
        ]);
        $repo->add($editorOnly);

        $empty = Fixtures::document($workspace, $user, 'Vide');
        $repo->add($empty);

        $other = Fixtures::document($otherWorkspace, $otherUser, 'Autre utilisateur');
        $other->setContent(new Content('Ce contenu ne doit pas sortir.'));
        $repo->add($other);

        $sources = (new CoachDocumentLearningSourceCollector($repo, new EditorDocumentFormatter()))
            ->collect($goal);

        self::assertCount(2, $sources);
        self::assertSame(ActivityLearningSourceType::DOCUMENT, $sources[0]->getSourceType());
        self::assertStringContainsString('Livrer la priorisation ADS', $sources[0]->getSourceText());
        self::assertStringContainsString('Clarifier le budget client ADS', $sources[1]->getSourceText());
    }
}
