<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachContext;
use Progression\Application\Services\CoachEvidencePackBuilder;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;
use Tests\Support\Fixtures;

final class CoachEvidencePackBuilderTest extends TestCase
{
    public function testEvidencePackFiltersOtherUsersDeduplicatesAndLimitsVolume(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$otherUser] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Booster ma productivite client',
            GoalType::PRODUCTIVITY,
            CoachType::PRODUCTIVITY
        );

        $sources = [];
        for ($i = 1; $i <= 14; $i++) {
            $sources[] = (new ActivityLearningSourceEntity(
                $workspace,
                $user,
                ActivityLearningSourceType::DOCUMENT,
                str_repeat("Plan client ADS action priorite budget arbitrer livraison $i. ", 8),
                'doc-' . $i
            ))->setSourceTitle('Document action client ' . $i);
        }

        $sources[] = new ActivityLearningSourceEntity(
            $workspace,
            $user,
            ActivityLearningSourceType::DOCUMENT,
            $sources[0]->getSourceText(),
            'doc-1'
        );
        $sources[] = new ActivityLearningSourceEntity(
            $workspace,
            $otherUser,
            ActivityLearningSourceType::TASK,
            'Autre utilisateur: ce contenu ne doit jamais entrer dans le pack.',
            'other-user-task'
        );

        $pack = (new CoachEvidencePackBuilder())->build(
            new CoachContext($sources, LearningGoalEntity::defaultAllowedSourceTypes(), ['document' => 15, 'task' => 1]),
            $goal
        );

        self::assertSame(12, $pack->count());
        self::assertSame(['document' => 12], $pack->typeCounts());
        self::assertLessThanOrEqual(6500, array_sum(array_map(
            static fn(array $evidence): int => mb_strlen((string) $evidence['excerpt']),
            $pack->evidence()
        )));

        foreach ($pack->evidence() as $evidence) {
            self::assertStringStartsWith('document:', $evidence['evidence_id']);
            self::assertLessThanOrEqual(800, mb_strlen((string) $evidence['excerpt']));
            self::assertStringNotContainsString('Autre utilisateur', (string) $evidence['excerpt']);
        }
    }

    public function testEvidencePackStatusReflectsSaleReadinessThresholds(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $goal = new LearningGoalEntity(
            $workspace,
            $user,
            'Maitriser l anglais professionnel',
            GoalType::PROFESSIONAL_ENGLISH,
            CoachType::ENGLISH
        );
        $builder = new CoachEvidencePackBuilder();

        self::assertSame('weak', $builder->build(
            new CoachContext($this->sources($workspace, $user, 4), LearningGoalEntity::defaultAllowedSourceTypes(), ['document' => 4]),
            $goal
        )->status());

        self::assertSame('usable', $builder->build(
            new CoachContext($this->sources($workspace, $user, 5), LearningGoalEntity::defaultAllowedSourceTypes(), ['document' => 5]),
            $goal
        )->status());

        self::assertSame('strong', $builder->build(
            new CoachContext($this->sources($workspace, $user, 10), LearningGoalEntity::defaultAllowedSourceTypes(), ['document' => 10]),
            $goal
        )->status());
    }

    /**
     * @return list<ActivityLearningSourceEntity>
     */
    private function sources(mixed $workspace, mixed $user, int $count): array
    {
        $sources = [];

        for ($i = 1; $i <= $count; $i++) {
            $sources[] = (new ActivityLearningSourceEntity(
                $workspace,
                $user,
                ActivityLearningSourceType::DOCUMENT,
                "Projet client charte graphique ambassadeur revenu complementaire action priorite decision $i.",
                'document-' . $i
            ))->setSourceTitle('Document client ' . $i);
        }

        return $sources;
    }
}
