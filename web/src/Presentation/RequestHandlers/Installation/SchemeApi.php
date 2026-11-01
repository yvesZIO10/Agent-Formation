<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Installation;

use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Migrations\Version\ExecutionResult;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Infrastructure\Migrations\MigrationDependencyFactory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

#[Route(path: '/database/scheme', method: RequestMethod::POST)]
class SchemeApi extends InstallationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        #[Inject('config.dirs.root')]
        private string $rootDir,
        private SafeFileRemover $files,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->migrateScheme($request);
        } catch (Throwable $th) {
            $this->files->removeFile($this->rootDir . '/.env', FileRemovalPurpose::INSTALLER);

            throw $th;
        }

        return new EmptyResponse();
    }

    private function migrateScheme(ServerRequestInterface $request): void
    {
        $payload = $request->getParsedBody();

        $df = MigrationDependencyFactory::create($this->rootDir, $this->em);

        $sm = $this->em->getConnection()->createSchemaManager();

        if (
            $this->em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform
            && $sm->listTableNames() === []
        ) {
            $this->createFreshSqliteSchema($df);
            return;
        }

        if (!$payload->migrate) {
            $this->dropTables($sm);
        }

        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $output = new BufferedOutput();

        $cmd = new MigrateCommand($df);
        $cmd->run($input, $output);
    }

    /**
     * SQLite distributions do not contain the historic pre-4.0 schema
     * migrations. A fresh installation therefore creates the current ORM
     * schema atomically and records every bundled migration as applied.
     */
    private function createFreshSqliteSchema(DependencyFactory $df): void
    {
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        (new SchemaTool($this->em))->createSchema($metadata);

        $storage = $df->getMetadataStorage();
        $storage->ensureInitialized();
        $executeOnFresh = [
            'Migrations\\Sqlite\\Version43400',
            'Migrations\\Sqlite\\Version43600',
            'Migrations\\Sqlite\\Version44000',
            'Migrations\\Sqlite\\Version44100',
            'Migrations\\Sqlite\\Version44200',
            'Migrations\\Sqlite\\Version44300',
            'Migrations\\Sqlite\\Version44400',
            'Migrations\\Sqlite\\Version44500',
            'Migrations\\Sqlite\\Version44810',
            'Migrations\\Sqlite\\Version46600',
            'Migrations\\Sqlite\\Version46610',
            'Migrations\\Sqlite\\Version46620',
            'Migrations\\Sqlite\\Version46680',
            // The bell's table has no entity, so the schema tool never makes it.
            'Migrations\\Sqlite\\Version46697',
        ];

        foreach ($df->getMigrationRepository()->getMigrations()->getItems() as $migration) {
            if (in_array((string) $migration->getVersion(), $executeOnFresh, true)) {
                continue;
            }
            $storage->complete(new ExecutionResult($migration->getVersion()));
        }

        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        $status = (new MigrateCommand($df))->run($input, $output);
        if ($status !== 0) {
            throw new RuntimeException(trim($output->fetch()));
        }
    }

    private function dropTables(AbstractSchemaManager $sm)
    {
        $tables = $sm->listTableNames();

        foreach ($tables as $table) {
            // Remove all foreign keys
            $fk = $sm->listTableForeignKeys("`" . $table . "`");
            foreach ($fk as $f) {
                $sm->dropForeignKey($f->getName(), "`" . $table . "`");
            }
        }

        foreach ($tables as $table) {
            // Drop table
            $sm->dropTable("`" . $table . "`");
        }
    }
}
