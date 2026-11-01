<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMedia, MissionMembership, PageFilm};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Ai\Application\CommandHandlers\GenerateCompositionCommandHandler;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\{CompositionService, QueueItemSynchronizer};
use Billing\Domain\Services\BillingService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Application\Editing\Timeline;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\Fixtures;

/** A page's film without an Agent (e24): the page's order, the voice over the music. */
final class PageFilmTest extends TestCase
{
    public function testShotsAndPicturesFollowThePageAndTheFirstVoiceGoesOverTheFirstMusic(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $shot = new VideoEntity($workspace, $user, new Model('kling'));
        $picture = Fixtures::image($workspace, $user, 'Bouteille');
        $music = $this->bare(CompositionEntity::class);
        $voice = $this->bare(SpeechEntity::class);
        $other = $this->bare(SpeechEntity::class);

        $timeline = Timeline::normalize(PageFilm::timeline([$music, $shot, $voice, $picture, $other]));

        self::assertSame([(string) $shot->getId(), (string) $picture->getId()], array_column($timeline['clips'], 'take'));
        self::assertNull($timeline['clips'][0]['transition']);
        self::assertSame('dissolve', $timeline['clips'][1]['transition']['type']);
        self::assertSame(4.0, $timeline['clips'][1]['out']);
        self::assertSame([(string) $music->getId(), (string) $voice->getId()], array_column($timeline['audio'], 'take'));

        self::assertSame([1920, 1080], [$timeline['format']['width'], $timeline['format']['height']]);
        // Upright shots, an upright film (02/10).
        $upright = Timeline::normalize(PageFilm::timeline([$shot, $picture], true));
        self::assertSame([1080, 1920], [$upright['format']['width'], $upright['format']['height']]);

        $this->expectException(MissionException::class);
        PageFilm::timeline([$music, $voice]);
    }

    public function testAFilmThatCannotBeRenderedLeavesAFailedWorkNotAnEmptySuccess(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        // No renderer on this server.
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class), $this->createMock(BillingService::class), $em,
            $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(CompositionService::class),
            $this->createMock(GenerateCompositionCommandHandler::class));
        $films = new PageFilm($store, $media, $em, new RuntimeProfile([], $store));

        try {
            $films->mount(Fixtures::document($workspace, $user, 'Campagne'), $workspace, $user, [Fixtures::image($workspace, $user, 'Bouteille')]);
            self::fail();
        } catch (MissionException $error) {
            self::assertSame('media_render_unavailable', $error->reason);
        }
        $work = iterator_to_array($store->all('mission', (string) $workspace->getId()), false);
        self::assertSame(['failed', 'media_render_unavailable'], [$work[0]['status'], $work[0]['payload']['error']]);
    }

    /** « Monter en vidéo » (t27): an edit opened at once, without a render, kept out of the Agents' works. */
    public function testADraftMontageHasAVersionWithoutFilmAndNoAgent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class), $this->createMock(BillingService::class), $em,
            $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(CompositionService::class),
            $this->createMock(GenerateCompositionCommandHandler::class));
        $films = new PageFilm($store, $media, $em, new RuntimeProfile([], $store));
        $picture = Fixtures::image($workspace, $user, 'affiche.png');
        $em->method('find')->willReturnCallback(fn ($class, $id) => $id === (string) $picture->getId() ? $picture : null);

        $edit = $films->draft($workspace, $user, [$picture]);

        $version = $store->get($edit['timeline_id'], (string) $workspace->getId());
        self::assertSame(['affiche', 1, null], [$version['payload']['name'], $version['payload']['revision'], $version['payload']['take_id']]);
        self::assertSame(4.0, (float) $version['payload']['timeline']['clips'][0]['out']);
        $work = $store->get($edit['mission_id'], (string) $workspace->getId());
        self::assertTrue($work['payload']['montage']);
        self::assertSame(0, $work['payload']['credit_cap']);
        // « Dans 1 montage » on the picture, leading back to this version.
        self::assertSame([['mission_id' => $edit['mission_id'], 'timeline_id' => $edit['timeline_id'], 'name' => 'affiche']], array_values($picture->getMeta('montages')));

        // « Mes créations » (lot 5): another creation joins the montage's sources, once.
        $other = Fixtures::image($workspace, $user, 'logo.png');
        $films->addSources($work, [$other, $other, $picture]);
        $sources = $store->get($edit['mission_id'], (string) $workspace->getId())['payload']['sources'];
        self::assertSame([(string) $picture->getId(), (string) $other->getId()], array_column($sources, 'id'));
        // An Agent's work keeps the sources it was given.
        $this->expectException(MissionException::class);
        $films->addSources(['payload' => []] + $work, [$other]);
    }

    /** Work left on an edit (t30): kept apart from the versions, replaced not stacked, ended by the next version. */
    public function testADraftIsKeptApartFromTheVersionsAndEndsWithTheNextOne(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $ws = (string) $workspace->getId();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class), $this->createMock(BillingService::class), $em,
            $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(CompositionService::class),
            $this->createMock(GenerateCompositionCommandHandler::class));
        $films = new PageFilm($store, $media, $em, new RuntimeProfile([], $store));

        $edit = $films->draft($workspace, $user, [Fixtures::image($workspace, $user, 'affiche.png')]);
        $mission = $store->get($edit['mission_id'], $ws);
        $first = $store->get($edit['timeline_id'], $ws);
        $own = $first['payload']['timeline'];
        $changed = $own; $changed['clips'][0]['out'] = 2.5;

        // Saved, and again: one draft, the latest words, still one version.
        self::assertTrue($media->saveDraft($mission, $first, $changed, 'u1')['saved']);
        $changed['clips'][0]['out'] = 3.0;
        self::assertTrue($media->saveDraft($mission, $first, $changed, 'u1')['saved']);
        self::assertSame(3.0, (float) $media->draftOf($mission, $first['payload']['name'])['payload']['timeline']['clips'][0]['out']);
        self::assertCount(1, iterator_to_array($store->all(MissionMedia::DRAFT, $ws), false));
        self::assertCount(1, iterator_to_array($store->all('timeline', $ws), false));

        // Put back as the version was: nothing left to keep.
        self::assertTrue($media->saveDraft($mission, $first, $own, 'u1')['cleared']);
        self::assertNull($media->draftOf($mission, $first['payload']['name']));

        // A new version ends the draft, and an older version takes none.
        $media->saveDraft($mission, $first, $changed, 'u1');
        $second = MissionMedia::recordVersion($store, $mission, $first['payload']['name'], ['timeline' => $changed, 'take_id' => null, 'duration' => null, 'author' => 'person', 'loudness' => null]);
        self::assertNull($media->draftOf($mission, $first['payload']['name']));
        self::assertSame(['saved' => false, 'reason' => 'not_latest'], $media->saveDraft($mission, $first, $own, 'u1'));
        self::assertSame($second['payload']['revision'], 2);
    }

    /** Thrown away from the list of drafts (t30): the changes of a rendered edit, or a montage never rendered that the person started. */
    public function testDiscardingADraftKeepsTheFilmAndOnlyDeletesAMontageTheyStarted(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $ws = (string) $workspace->getId();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $em = $this->createMock(EntityManagerInterface::class);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $access = new MissionAccess($em, new AccessDecisionService($this->createMock(ResourceAccessGrantRepositoryInterface::class), new AccessResourceDescriptorFactory()), $membership,
            new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class), $this->createMock(BillingService::class), $em,
            $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(CompositionService::class),
            $this->createMock(GenerateCompositionCommandHandler::class));
        $films = new PageFilm($store, $media, $em, new RuntimeProfile([], $store));

        $edit = $films->draft($workspace, $user, [Fixtures::image($workspace, $user, 'affiche.png')]);
        $mission = $store->get($edit['mission_id'], $ws);
        $first = $store->get($edit['timeline_id'], $ws);
        $changed = $first['payload']['timeline']; $changed['clips'][0]['out'] = 2.5;
        $media->saveDraft($mission, $first, $changed, 'u1');

        // Never rendered and started by the person: the montage goes, with its draft.
        self::assertSame(['discarded' => 'montage'], $media->discard($mission, $first));
        self::assertCount(0, iterator_to_array($store->all('timeline', $ws), false));
        self::assertCount(0, iterator_to_array($store->all(MissionMedia::DRAFT, $ws), false));

        // Rendered once, then changed: only the changes go; the version stays.
        $edit = $films->draft($workspace, $user, [Fixtures::image($workspace, $user, 'logo.png')]);
        $mission = $store->get($edit['mission_id'], $ws);
        $own = $store->get($edit['timeline_id'], $ws);
        $rendered = MissionMedia::recordVersion($store, $mission, $own['payload']['name'], ['timeline' => $own['payload']['timeline'], 'take_id' => 'film', 'duration' => 4.0, 'author' => 'person', 'loudness' => null]);
        $media->saveDraft($mission, $rendered, $changed, 'u1');
        self::assertSame(['discarded' => 'changes'], $media->discard($mission, $rendered));
        self::assertNull($media->draftOf($mission, $own['payload']['name']));
        self::assertNotNull($store->get($rendered['id'], $ws));

        // An older version is not the edit any more.
        try { $media->discard($mission, $own); self::fail('An older version must not be discarded.'); }
        catch (MissionException $error) { self::assertSame('timeline_not_latest', $error->reason); }

        // An Agent's prepared montage is not thrown away from here.
        $agentMission = ['payload' => []] + $mission;
        self::assertSame('', MissionMedia::discardable($agentMission, ['payload' => ['take_id' => null]]));
    }

    /** A sound item with only its id: the edit only reads its kind and id. */
    private function bare(string $class): AbstractLibraryItemEntity
    {
        $item = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AbstractLibraryItemEntity::class, 'id'))->setValue($item, new Id());

        return $item;
    }
}
