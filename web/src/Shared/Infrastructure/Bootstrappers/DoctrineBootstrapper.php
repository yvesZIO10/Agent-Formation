<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Easy\Container\Attributes\Inject;
use ErrorException;
use Exception;
use Psr\Cache\CacheItemPoolInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use RuntimeException;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Shared\Infrastructure\Performance\SqlQueryCountingLogger;
use Shared\Infrastructure\Tenancy\WorkspaceFilter;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

class DoctrineBootstrapper implements BootstrapperInterface
{
    /**
     * @param Application $app
     * @param string $srcDir
     * @param string $proxyDir
     * @return void
     */
    public function __construct(
        private Application $app,
        private CacheItemPoolInterface $cache,
        #[Inject('config.dirs.src')]
        private string $srcDir,
        #[Inject('config.dirs.cache')]
        private string $proxyDir,
        #[Inject('config.enable_debugging')]
        private bool $isDebug = false,
        #[Inject('config.enable_caching')]
        private bool $isCache = false,
        private ?PerformanceRecorder $performance = null,
    ) {
    }

    /** @inheritDoc */
    public function bootstrap(): void
    {
        $params = $this->getConnectionParams();

        if ($params) {
            // Doctrine types are process-global. Test workers, long-running
            // commands and embedded bootstrap flows may initialize the
            // application more than once in the same PHP process.
            $typeRegistry = Type::getTypeRegistry();
            if (!$typeRegistry->has('uuid_binary')) {
                $typeRegistry->register(
                    'uuid_binary',
                    new UuidBinaryType(),
                );
            }

            $em = $this->getEntityManager($params);
            $platform = $em->getConnection()->getDatabasePlatform();
            $platform->registerDoctrineTypeMapping('uuid_binary', 'binary');

            $this->app
                ->set(EntityManagerInterface::class, $em)
                ->set(Connection::class, $em->getConnection())
                ->set(WorkspaceScope::class, new WorkspaceScope($em));
        }
    }

    /**
     * @param array $params
     * @return EntityManagerInterface
     * @throws RuntimeException
     * @throws ErrorException
     * @throws DBALException
     */
    private function getEntityManager(array $params): EntityManagerInterface
    {
        $isDevMode = ($this->isDebug || !$this->isCache);

        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [$this->srcDir],
            isDevMode: $isDevMode,
            proxyDir: $this->proxyDir,
            cache: $this->isCache ? $this->cache : null
        );

        // Counted only when this request's measures are kept: the logger wrapped every query of every request (27/09).
        if ($this->performance?->isSampled()) {
            $config->setMiddlewares([
                new \Doctrine\DBAL\Logging\Middleware(
                    new SqlQueryCountingLogger($this->performance),
                ),
            ]);
        }

        // Native lazy objects (PHP 8.4+): no proxy class on disk to generate.
        $config->enableNativeLazyObjects(true);
        $config->addFilter(WorkspaceFilter::NAME, WorkspaceFilter::class);

        $connection = DriverManager::getConnection($params, $config);
        $em = new EntityManager($connection, $config);

        // On for the whole process: leaving it is an explicit act (WorkspaceScope).
        $em->getFilters()->enable(WorkspaceFilter::NAME);

        return $em;
    }

    /**
     * @return null|array
     * @throws Exception
     */
    private function getConnectionParams(): ?array
    {
        $driver = env('DB_DRIVER');
        if (!$driver) {
            return null;
        }

        if ($driver !== 'mysql') {
            throw new Exception('Value of the DB_DRIVER env var is not valid.');
        }

        return $this->getMysqlConnection();
    }

    /**
     * Get connection config to create MySQL connection
     *
     * @return array
     */
    private function getMysqlConnection(): array
    {
        $connection = [
            'driver' => 'pdo_mysql',
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'dbname' => env('DB_NAME'),
            'charset' => env('DB_CHARSET'),
            'driverOptions' => [
                // MySQL refuses to sort a row bigger than its sort buffer, 256 KB by default: an answer that read many web
                // pages closed its whole thread. The buffer grows only as needed, up to here: no request of the agent is bigger.
                \Pdo\Mysql::ATTR_INIT_COMMAND => "SET NAMES " . env('DB_CHARSET', 'utf8mb4') . ', SESSION sort_buffer_size = 33554432'
            ]
        ];

        if (env('DB_UNIX_SOCKET')) {
            $connection['unix_socket'] = env('DB_UNIX_SOCKET');
            return $connection;
        }

        $connection['host'] = env('DB_HOST');
        $connection['port'] = env('DB_PORT');

        return $connection;
    }
}
