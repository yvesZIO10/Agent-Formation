<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Backend;

use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\WatchResource;
use Presentation\Resources\Api\WatchSignalResource;
use Tests\Support\Fixtures;
use Watch\Domain\Entities\WatchEntity;
use Watch\Domain\Entities\WatchRunEntity;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\ValueObjects\WatchConfiguration;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSignalType;
use Watch\Domain\ValueObjects\WatchSourceAuthority;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchObjectiveAndArticleTest extends TestCase
{
    public function testTheObjectiveIsFreeProseAndBlankMeansNotFilledIn(): void
    {
        $watch = $this->watch('  Je conseille des PME industrielles.  ');
        self::assertSame('Je conseille des PME industrielles.', $watch->getObjective());

        // Clearing the field is a legitimate edit, not a no-op.
        $watch->reconfigure(objective: '   ');
        self::assertNull($watch->getObjective());

        $watch->reconfigure(objective: 'Anticiper ce qui change pour mes clients.');
        self::assertSame('Anticiper ce qui change pour mes clients.', $watch->getObjective());

        // A watch created without one stays generic rather than inventing a
        // reader profile.
        self::assertNull($this->watch(null)->getObjective());
    }

    public function testAnObjectiveIsBoundedWithoutRejectingTheEdit(): void
    {
        $watch = $this->watch(str_repeat('a', 900));
        self::assertSame(600, mb_strlen((string) $watch->getObjective()));
    }

    public function testTheApiExposesTheObjectiveAndTheArticleItMakesPossible(): void
    {
        $watch = $this->watch('Je conseille des PME industrielles.');
        self::assertSame(
            'Je conseille des PME industrielles.',
            (new WatchResource($watch))->jsonSerialize()['objective'],
        );

        $signal = $this->signal($watch);
        $payload = (new WatchSignalResource($signal))->jsonSerialize();
        // Before the editorial pass the reader still gets the verified claim.
        self::assertNull($payload['article']);
        self::assertSame('decision', $payload['signal_type']);

        $signal->publishArticle([
            'headline' => 'Bruxelles impose l’étiquetage des contenus générés par IA',
            'summary' => 'Les contenus générés par IA devront être signalés.',
            'analysis' => 'Le texte ferme une zone grise ouverte depuis deux ans.',
            'takeaways' => ['Anticiper la mise en conformité'],
            'so_what' => 'Vos clients devront revoir leurs supports.',
        ]);

        $published = (new WatchSignalResource($signal))->jsonSerialize();
        self::assertSame(
            'Bruxelles impose l’étiquetage des contenus générés par IA',
            $published['article']['headline'],
        );
        self::assertSame(['Anticiper la mise en conformité'], $published['article']['takeaways']);
    }

    private function watch(?string $objective): WatchEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);

        return new WatchEntity(
            $workspace,
            $folder,
            $user,
            'Réglementation IA',
            WatchMode::URL,
            new WatchConfiguration(objective: $objective),
        );
    }

    private function signal(WatchEntity $watch): WatchSignalEntity
    {
        $run = new WatchRunEntity($watch, 'objective-' . bin2hex(random_bytes(4)));

        return new WatchSignalEntity(
            $watch,
            $run,
            'L’étiquetage des contenus générés par IA devient obligatoire.',
            new WatchSignalAssessment(
                WatchSignalSeverity::HIGH,
                0.95,
                0.90,
                2,
                WatchSourceAuthority::PRIMARY,
            ),
            new WatchSignalEvidence(
                hash('sha256', (string) $run->getId()),
                ['proof/regulation'],
                ['eur-lex.example'],
                type: WatchSignalType::DECISION,
            ),
            WatchSignalDisposition::DIGEST,
        );
    }
}
