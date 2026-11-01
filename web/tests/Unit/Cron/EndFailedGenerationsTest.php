<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\{Model, State};
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\EndFailedGenerations;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;

/**
 * Une génération d'une heure n'a pas forcément échoué : on demande d'abord à
 * son fournisseur, et seule une tâche vraiment perdue est abandonnée.
 */
final class EndFailedGenerationsTest extends TestCase
{
    public function testAGenerationStillRunningAtItsProviderIsNotDeclaredFailed(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $workspace->allocate(new CreditCount(400));
        $item = fn (string $age, ?string $falId) => $this->video($workspace, $user, $age, $falId);

        $running = $item('-2 hours', 'fal-running');
        $done = $item('-3 hours', 'fal-done');
        $lost = $item('-25 hours', 'fal-lost');
        $orphan = $item('-2 hours', null);

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnCallback(function (AbstractLibraryItemEntity $video) {
            // fal répond « terminé » pour une seule d'entre elles ; le traitement la facture.
            if ($video->getMeta('falai_id') === 'fal-done') { $video->setState(State::COMPLETED); }
            return $video;
        });
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new \ArrayIterator([$running, $done, $lost, $orphan]));

        (new EndFailedGenerations($dispatcher, $fal))(new CronEvent());

        self::assertSame(State::QUEUED, $running->getState(), 'encore en cours chez fal : on attend');
        self::assertTrue($running->hasMeta('provider_checked_at'));
        self::assertSame(State::COMPLETED, $done->getState(), 'terminée chez fal : le résultat gagne');
        self::assertSame(State::FAILED, $lost->getState(), 'au-delà de 24 h : abandonnée comme avant');
        self::assertSame(State::FAILED, $orphan->getState(), 'sans fournisseur à interroger : comme avant');
        // Seules les deux abandonnées rendent leur réservation (100 chacune).
        self::assertEqualsWithDelta(200.0, (float) $workspace->getAllocatedCreditCount()->value, 0.0001);
    }

    private function video($workspace, $user, string $age, ?string $falId): VideoEntity
    {
        $video = new VideoEntity($workspace, $user, new Model('fal-ai/kling-video'));
        $video->setState(State::QUEUED);
        $video->addMeta('reserved_credit', 100);
        if ($falId !== null) { $video->addMeta('falai_id', $falId); }
        $created = new \ReflectionProperty(AbstractLibraryItemEntity::class, 'createdAt');
        $created->setValue($video, new \DateTimeImmutable($age));

        return $video;
    }
}
