<?php

declare(strict_types=1);

namespace Tests\Unit\Plugin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Laminas\Diactoros\ServerRequest;
use Migrations\Sqlite\Version44200;
use PHPUnit\Framework\TestCase;
use Plugin\Application\CommandHandlers\UninstallPluginCommandHandler;
use Plugin\Application\Commands\UninstallPluginCommand;
use Plugin\Application\Services\PluginHookRunner;
use Plugin\Domain\Context;
use Plugin\Domain\PluginWrapper;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Infrastructure\Helpers\ComposerHelper;
use Plugin\Infrastructure\PluginHealthStore;
use Presentation\RequestHandlers\Admin\Api\Plugins\DeletePluginRequesthandler;
use Psr\Log\NullLogger;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CacheManager;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;

/**
 * C2-15: the deletion log names the administrator who removed an
 * extension. Before this correction every caller of SafeFileRemover
 * logged "system", so a sensitive deletion could not be attributed.
 */
final class UninstallPluginActorTest extends TestCase
{
    public function testTheRequestHandlerPassesTheAdministratorToTheCommand(): void
    {
        [$admin] = Fixtures::userAndWorkspace();
        $commands = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $command) use (&$commands) {
            $commands[] = $command;

            return null;
        });

        (new DeletePluginRequesthandler($dispatcher))->handle(
            (new ServerRequest())
                ->withAttribute('vendor', 'vendor')
                ->withAttribute('package', 'demo')
                ->withAttribute(UserEntity::class, $admin),
        );

        self::assertInstanceOf(UninstallPluginCommand::class, $commands[0]);
        self::assertSame('vendor/demo', $commands[0]->name->value);
        self::assertSame((string) $admin->getId()->getValue(), $commands[0]->actorId);
    }

    public function testTheExtensionRemovalIsAuditedWithTheAdministrator(): void
    {
        $extensions = sys_get_temp_dir() . '/portia-extensions-' . bin2hex(random_bytes(4));
        mkdir($extensions . '/vendor/demo', 0700, true);
        file_put_contents($extensions . '/vendor/demo/composer.json', '{}');
        $connection = $this->auditConnection();
        $remover = SafeFileRemover::forRoots(
            ['extensions' => $extensions],
            null,
            new SecurityAuditTrail(
                $connection,
                '0123456789abcdef0123456789abcdef01234567',
                [1 => str_repeat('plugin-audit-key-', 2)],
                1,
            ),
        );
        $context = new Context(json_encode([
            'name' => 'vendor/demo',
            'type' => 'avatawork-plugin',
            'version' => '1.0.0',
            'require' => ['avatawork/composer' => '*'],
            'extra' => ['title' => 'Demo', 'entry-class' => 'Vendor\\Demo\\Plugin'],
        ], JSON_THROW_ON_ERROR));
        $repository = $this->createMock(PluginRepositoryInterface::class);
        $repository->method('ofName')->willReturn(new PluginWrapper($context));
        $composer = $this->createMock(ComposerHelper::class);
        $composer->method('remove')->willReturn(0);
        $handler = new UninstallPluginCommandHandler(
            $repository,
            $composer,
            $this->createStub(CacheManager::class),
            $remover,
            $this->createStub(PluginHealthStore::class),
            $this->createStub(PluginHookRunner::class),
            $extensions,
        );

        try {
            $handler->handle(new UninstallPluginCommand('vendor/demo', 'admin-7'));
            self::assertDirectoryDoesNotExist($extensions . '/vendor/demo');
        } finally {
            @unlink($extensions . '/vendor/demo/composer.json');
            @rmdir($extensions . '/vendor/demo');
            @rmdir($extensions . '/vendor');
            @rmdir($extensions);
        }
        // The actor is recorded as a user, under a pseudonymised reference.
        $rows = $connection->fetchAllAssociative(
            "SELECT actor_type, actor_ref FROM security_audit_log WHERE event_type = 'file.delete'"
        );
        self::assertCount(1, $rows);
        self::assertSame('user', $rows[0]['actor_type']);
        self::assertNotEmpty($rows[0]['actor_ref']);
    }

    private function auditConnection(): Connection
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version44200.php';
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migration = new Version44200($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        return $connection;
    }
}
