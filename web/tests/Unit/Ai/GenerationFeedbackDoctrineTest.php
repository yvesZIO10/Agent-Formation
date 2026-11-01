<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\GenerationFeedbackEntity;
use Ai\Domain\ValueObjects\GenerationFeedbackCategory;
use Ai\Domain\ValueObjects\GenerationFeedbackSentiment;
use Ai\Domain\ValueObjects\GenerationFeedbackSurface;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Repositories\DoctrineOrm\GenerationFeedbackRepository;
use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use Tests\Support\Fixtures;

final class GenerationFeedbackDoctrineTest extends TestCase
{
    private EntityManagerInterface $entityManager;

    /** @var array<string,?string> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['DB_DRIVER', 'SQLITE_PATH'] as $key) {
            $this->previousEnvironment[$key] = $_ENV[$key] ?? null;
        }
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';

        $container = new Container();
        $application = new Application($container, true);
        (new DoctrineBootstrapper(
            $application,
            $this->createMock(CacheItemPoolInterface::class),
            dirname(__DIR__, 3) . '/src',
            sys_get_temp_dir(),
            true,
            false,
        ))->bootstrap();
        $this->entityManager = $container->get(EntityManagerInterface::class);

        (new SchemaTool($this->entityManager))->createSchema(
            $this->entityManager->getMetadataFactory()->getAllMetadata(),
        );
    }

    protected function tearDown(): void
    {
        $this->entityManager->close();
        foreach ($this->previousEnvironment as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                continue;
            }
            $_ENV[$key] = $value;
        }

        parent::tearDown();
    }

    public function testFeedbackCanBePersistedAndListedForTriage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($workspace, $user, 'Feedback image');
        $image->setState(State::FAILED);
        $feedback = new GenerationFeedbackEntity(
            $image,
            $user,
            GenerationFeedbackSentiment::PROBLEM,
            GenerationFeedbackCategory::PERFORMANCE,
            GenerationFeedbackSurface::IMAGINE,
            ItemType::IMAGE,
            '4.1.1',
            'test-image-model',
            'generation_failed',
            State::FAILED,
            'La génération a échoué.',
        );

        $this->entityManager->persist($user);
        $this->entityManager->persist($image);
        $this->entityManager->persist($feedback);
        $this->entityManager->flush();

        $repository = new GenerationFeedbackRepository($this->entityManager);
        self::assertSame($feedback, $repository->forItemAndUser($image, $user));
        self::assertSame([$feedback], $repository->listForTriage(null, null, 'échoué', 20, 0));
        self::assertSame(1, $repository->countForTriage(null, null, null));
        self::assertSame(1, $repository->statusSummary()['new']);
    }
}
