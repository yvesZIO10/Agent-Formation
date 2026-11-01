<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Bootstrappers;

use Application;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Easy\Container\Attributes\Inject;
use ErrorException;
use Exception;
use PDO;
use Psr\Cache\CacheItemPoolInterface;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use RuntimeException;
use Shared\Infrastructure\BootstrapperInterface;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Shared\Infrastructure\Performance\SqlQueryCountingLogger;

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

            if ($platform instanceof SQLitePlatform) {
                $platform->registerDoctrineTypeMapping('json', Types::JSON);
            }

            $this->app
                ->set(EntityManagerInterface::class, $em)
                ->set(Connection::class, $em->getConnection());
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

        if ($isDevMode && DIRECTORY_SEPARATOR === '\\') {
            // On Windows, regenerating file-based Doctrine proxies during
            // development can fail with "Access denied" when PHP still holds
            // an existing proxy file. Using eval() avoids proxy file rewrites
            // while preserving a smooth local dev workflow.
            $config->setAutoGenerateProxyClasses(
                ProxyFactory::AUTOGENERATE_EVAL
            );
        } elseif (!$isDevMode) {
            $config->setAutoGenerateProxyClasses(
                ProxyFactory::AUTOGENERATE_FILE_NOT_EXISTS
            );
        }

        $connection = DriverManager::getConnection($params, $config);

        return new EntityManager($connection, $config);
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

        switch ($driver) {
            case 'mysql':
                $connection = $this->getMysqlConnection();
                break;
            case 'sqlite':
                $connection = $this->getSqliteConnection();
                break;
            default:
                throw new Exception('Value of the DB_DRIVER env var is not valid.');
        }

        return $connection;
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
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . env('DB_CHARSET', 'utf8mb4')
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

    /**
     * Get connection config to create SQLite connection
     *
     * @return array
     */
    private function getSqliteConnection(): array
    {
        return [
            'driver' => 'pdo_sqlite',
            'user' => env('DB_USER'),
            'password' => env('DB_PASSWORD'),
            'path' => env('SQLITE_PATH')
        ];
    }
}
