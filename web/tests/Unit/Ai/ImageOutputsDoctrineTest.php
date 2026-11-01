<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use Tests\Support\Fixtures;

final class ImageOutputsDoctrineTest extends TestCase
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
        // Exercise the actual upgrade SQL, not only SchemaTool's fresh schema.
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DROP TABLE library_image_output_file');
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version20260919095000.php';
        $migration = new \Migrations\Sqlite\Version20260919095000($connection, new \Psr\Log\NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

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

    public function testAdditionalOutputsSurviveReloadAndAreRemovedWithTheirGeneration(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = Fixtures::image($workspace, $user, 'Multiple outputs');
        $makeFile = static fn (int $index) => new \File\Domain\Entities\ImageFileEntity(
            new \File\Domain\ValueObjects\Storage('local'),
            new \File\Domain\ValueObjects\ObjectKey("outputs/$index.png"),
            new \File\Domain\ValueObjects\Url("https://cdn.test/$index.png"),
            new \File\Domain\ValueObjects\Size(100),
            new \File\Domain\ValueObjects\Width(1),
            new \File\Domain\ValueObjects\Height(1),
            new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        );
        $image->addInputFile($makeFile(9));
        $first = $makeFile(0);
        $image->setOutputFile($first);
        // Deliberately add out of order to check ordering after hydration.
        foreach ([2, 1] as $index) {
            $file = $makeFile($index);
            $file->addMeta('output_index', $index);
            $image->addOutputFile($file);
        }
        $id = $image->getId();
        $fileIds = array_map(static fn ($file) => $file->getId(), $image->getOutputFiles());
        $this->entityManager->persist($user);
        $this->entityManager->persist($image);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $loaded = $this->entityManager->find(\Ai\Domain\Entities\ImageEntity::class, $id);
        self::assertSame(['outputs/0.png', 'outputs/1.png', 'outputs/2.png'], array_map(static fn ($file) => $file->getObjectKey()->value, $loaded->getOutputFiles()));
        self::assertCount(4, iterator_to_array($loaded->getFiles()));
        self::assertCount(3, (new \Presentation\Resources\Api\ImageResource($loaded))->jsonSerialize()['output_files']);
        $this->entityManager->remove($loaded);
        $this->entityManager->flush();
        $this->entityManager->clear();
        foreach ($fileIds as $fileId) {
            self::assertNull($this->entityManager->find(\File\Domain\Entities\ImageFileEntity::class, $fileId));
        }
    }
}
