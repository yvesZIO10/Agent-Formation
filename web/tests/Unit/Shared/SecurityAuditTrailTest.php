<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Migrations\Sqlite\Version44200;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

final class SecurityAuditTrailTest extends TestCase
{
    private const BUILD_SHA = '0123456789abcdef0123456789abcdef01234567';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/sqlite/Version44200.php';
    }

    public function testRecordsPseudonymisedHmacChainedEvents(): void
    {
        $connection = $this->connection();
        $audit = $this->audit($connection);

        $first = $audit->record(
            'auth.login',
            'success',
            'user',
            'user-raw-id',
            'session',
            'session-raw-id',
            'workspace-raw-id',
            ['method' => 'password'],
        );
        $second = $audit->record(
            'billing.payment',
            'verified',
            'user',
            'user-raw-id',
            'order',
            'order-raw-id',
            'workspace-raw-id',
            ['gateway' => 'paystack'],
        );

        self::assertNotSame($first, $second);
        self::assertSame(2, $audit->verify());

        $rows = $connection->fetchAllAssociative(
            'SELECT * FROM security_audit_log ORDER BY sequence_id'
        );
        self::assertCount(2, $rows);
        self::assertSame(str_repeat('0', 64), $rows[0]['previous_hash']);
        self::assertSame($rows[0]['entry_hash'], $rows[1]['previous_hash']);
        self::assertSame(self::BUILD_SHA, $rows[0]['build_sha']);
        self::assertSame(1, (int) $rows[0]['key_version']);

        $encodedRows = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('user-raw-id', $encodedRows);
        self::assertStringNotContainsString('session-raw-id', $encodedRows);
        self::assertStringNotContainsString('workspace-raw-id', $encodedRows);
    }

    public function testDatabaseRejectsUpdateAndDelete(): void
    {
        $connection = $this->connection();
        $this->audit($connection)->record(
            'admin.decision',
            'approved',
            'admin',
            'admin-id',
            'request',
            'request-id',
        );

        try {
            $connection->executeStatement(
                "UPDATE security_audit_log SET outcome = 'changed'"
            );
            self::fail('The append-only update trigger did not run.');
        } catch (DbalException) {
            self::assertTrue(true);
        }

        $this->expectException(DbalException::class);
        $connection->executeStatement('DELETE FROM security_audit_log');
    }

    public function testVerifierDetectsTamperingEvenIfDatabaseDdlWasAbused(): void
    {
        $connection = $this->connection();
        $audit = $this->audit($connection);
        $audit->record(
            'role.change',
            'success',
            'admin',
            'admin-id',
            'membership',
            'membership-id',
        );
        $connection->executeStatement(
            'DROP TRIGGER security_audit_log_no_update'
        );
        $connection->executeStatement(
            "UPDATE security_audit_log SET outcome = 'tampered'"
        );

        $this->expectException(RuntimeException::class);
        $audit->verify();
    }

    public function testRejectsSensitiveOrUnboundedMetadata(): void
    {
        $audit = $this->audit($this->connection());

        $this->expectException(RuntimeException::class);
        $audit->record(
            'key.rotation',
            'success',
            'admin',
            'admin-id',
            'workspace',
            'workspace-id',
            metadata: ['api_key' => 'must-never-be-logged'],
        );
    }

    public function testFailsClosedWithoutAConfiguredKeyring(): void
    {
        $audit = new SecurityAuditTrail(
            $this->connection(),
            self::BUILD_SHA,
            [],
            1,
        );

        $this->expectException(RuntimeException::class);
        $audit->record(
            'auth.login',
            'failed',
            'anonymous',
            null,
            'account',
            null,
        );
    }

    public function testCriticalSecuritySurfacesAreConnectedToTheLedger(): void
    {
        $root = dirname(__DIR__, 3);
        $coverage = [
            'src/Presentation/RequestHandlers/Api/Auth/BasicAuthRequestHandler.php'
                => 'auth.login',
            'src/Presentation/RequestHandlers/AuthCallbackRequestHandler.php'
                => 'auth.oauth_callback',
            'src/Presentation/RequestHandlers/LogoutRequestHandler.php'
                => 'auth.logout',
            'src/User/Application/Services/PasswordResetWorkflow.php'
                => 'auth.password_reset',
            'src/Presentation/RequestHandlers/Admin/Api/Users/UpdateUserRequestHandler.php'
                => 'admin.account_change',
            'src/Presentation/RequestHandlers/Api/Workspaces/UpdateWorkspaceRequestHandler.php'
                => 'workspace.byok_change',
            'src/Presentation/RequestHandlers/Api/Workspaces/RemoveWorkspaceUserRequestHandler.php'
                => 'workspace.membership_remove',
            'src/Presentation/RequestHandlers/Api/Workspaces/DeleteWorkspaceRequestHandler.php'
                => 'workspace.delete',
            'src/Billing/Application/Services/OrderPaymentService.php'
                => 'billing.payment',
        ];

        foreach ($coverage as $path => $event) {
            $source = file_get_contents($root . '/' . $path);
            self::assertIsString($source, $path);
            self::assertStringContainsString($event, $source, $path);
        }
    }

    private function audit(Connection $connection): SecurityAuditTrail
    {
        return new SecurityAuditTrail(
            $connection,
            self::BUILD_SHA,
            [1 => str_repeat('audit-fixture-key-', 2)],
            1,
        );
    }

    private function connection(): Connection
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $migration = new Version44200($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement(
                $query->getStatement(),
                $query->getParameters(),
                $query->getTypes(),
            );
        }

        return $connection;
    }
}
