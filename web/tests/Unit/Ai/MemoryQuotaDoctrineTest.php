<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\Memory\MemoryQuotaService;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Infrastructure\Repositories\DoctrineOrm\LibraryItemRepository;
use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class MemoryQuotaDoctrineTest extends TestCase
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

    public function testPersistedMemoryCountsTowardsWorkspaceQuota(): void
    {
        $user = new UserEntity(
            new Email('memory-quota-doctrine@example.test'),
            new FirstName('Memory'),
            new LastName('Owner'),
        );
        $workspace = $user->getCurrentWorkspace();
        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Remember the authenticated release contract.'),
        );

        $this->entityManager->persist($user);
        $this->entityManager->persist($memory);
        $this->entityManager->flush();

        $usage = (new MemoryQuotaService(
            new LibraryItemRepository($this->entityManager),
        ))->usageFor($user, $workspace);

        self::assertSame(1, $usage->used);
    }
}
