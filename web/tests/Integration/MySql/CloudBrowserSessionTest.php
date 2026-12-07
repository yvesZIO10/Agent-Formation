<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\CloudBrowserSessions;
use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Doctrine\DBAL\ParameterType;
use RuntimeException;

/**
 * Lot 12, PR 12.1: Encrypted Cloud Capture Web sessions (`cloud_browser_session`),
 * WrappedDek envelope encryption bound to workspace AAD, 30-day TTL expiration,
 * 1-click revocation wiping ciphertext, PlanEntitlements guard, and multi-tenant isolation.
 */
final class CloudBrowserSessionTest extends PaystackTestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->company('cloud-capture-co');
    }

    public function testWrappedDekEncryptionRoundTripAndRevocationWipesCiphertext(): void
    {
        $service = $this->service(CloudBrowserSessions::class);
        $session = new CloudBrowserSessionEntity(
            $this->company->workspace,
            $this->company->creator,
            'erp.example.com',
            'https://erp.example.com/login',
            'ERP Principal',
        );

        $state = [
            'cookies' => [
                ['name' => 'sid', 'value' => 'super-secret-session-cookie', 'domain' => 'erp.example.com'],
            ],
            'origins' => [],
        ];
        $service->encryptAndStore($session, $state, 1, 30);
        $this->em()->persist($session);
        $this->em()->flush();

        // Raw DB blob must NOT contain plaintext cookie value.
        $rawBlob = $this->connection()->fetchOne(
            'SELECT state_ciphertext FROM cloud_browser_session WHERE id = ?',
            [$session->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertIsString($rawBlob);
        self::assertStringNotContainsString('super-secret-session-cookie', $rawBlob);

        // Decryption restores exact Playwright storageState.
        $decrypted = $service->decryptState($session);
        self::assertSame($state, $decrypted);
        self::assertSame('active', $session->getStatus());
        self::assertTrue($session->isUsable());

        // Public workspace listing NEVER exposes cookies, tokens or ciphertexts.
        $listRes = $this->request('GET', "/api/workspaces/{$this->company->id()}/cloud-sessions", $this->company->creator);
        self::assertSame(200, $listRes->getStatusCode(), (string) $listRes->getBody());
        $body = (string) $listRes->getBody();
        self::assertStringNotContainsString('super-secret-session-cookie', $body);
        $items = $this->json($listRes)['data'];
        self::assertCount(1, $items);
        self::assertSame('erp.example.com', $items[0]['domain']);
        self::assertSame('active', $items[0]['status']);
        self::assertIsInt($items[0]['created_at']);
        self::assertIsInt($items[0]['expires_at']);

        // Cross-tenant isolation: another workspace cannot see or revoke this session.
        $other = $this->company('intruder-cloud');
        $crossDelete = $this->request(
            'DELETE',
            "/api/workspaces/{$other->id()}/cloud-sessions/{$session->getId()}",
            $other->creator,
        );
        self::assertSame(404, $crossDelete->getStatusCode());

        // 1-click revocation wipes all encrypted columns and marks revoked.
        $revokeRes = $this->request(
            'DELETE',
            "/api/workspaces/{$this->company->id()}/cloud-sessions/{$session->getId()}",
            $this->company->creator,
        );
        self::assertSame(200, $revokeRes->getStatusCode(), (string) $revokeRes->getBody());
        self::assertSame('revoked', $this->json($revokeRes)['data']['status']);

        $row = $this->connection()->fetchAssociative(
            'SELECT status, state_ciphertext, wrapped_dek, state_nonce, wrapped_dek_nonce, kek_version FROM cloud_browser_session WHERE id = ?',
            [$session->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame('revoked', $row['status']);
        self::assertNull($row['state_ciphertext']);
        self::assertNull($row['wrapped_dek']);
        self::assertNull($row['state_nonce']);
        self::assertNull($row['wrapped_dek_nonce']);
        self::assertNull($row['kek_version']);
    }

    public function testExpiredSessionIsRejectedAndNeedsReauthFlagWorks(): void
    {
        $service = $this->service(CloudBrowserSessions::class);
        $session = new CloudBrowserSessionEntity(
            $this->company->workspace,
            $this->company->creator,
            'crm.example.com',
            'https://crm.example.com',
        );
        $service->encryptAndStore($session, ['cookies' => [], 'origins' => []], 0, 30);
        $this->em()->persist($session);
        $this->em()->flush();

        // Backdate expires_at past 30 days.
        $this->connection()->executeStatement(
            "UPDATE cloud_browser_session SET expires_at = '2020-01-01 00:00:00' WHERE id = ?",
            [$session->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $this->em()->clear();

        $reloaded = $this->em()->find(CloudBrowserSessionEntity::class, $session->getId()->getValue());
        self::assertInstanceOf(CloudBrowserSessionEntity::class, $reloaded);
        self::assertSame('expired', $reloaded->getStatus());
        self::assertFalse($reloaded->isUsable());

        $this->expectException(RuntimeException::class);
        $service->decryptState($reloaded);
    }

    public function testPlanEntitlementsBlocksCloudCaptureWhenDisabled(): void
    {
        $snapId = $this->company->subscription->getPlan()->getId()->getValue()->getBytes();
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET feature_flags = ? WHERE id = ?',
            [json_encode(['cloud_capture' => false]), $snapId],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->clear();

        $res = $this->request('POST', "/api/workspaces/{$this->company->id()}/cloud-sessions", $this->company->creator, [
            'target_url' => 'https://erp.example.com/login',
        ]);
        self::assertSame(403, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('feature_not_included', $this->json($res)['code']);
    }

    public function testPrivateAndLoopbackUrlsAreRejectedWith422(): void
    {
        foreach (['http://127.0.0.1:8000', 'http://localhost:8000', 'http://169.254.169.254/latest/meta-data/'] as $badUrl) {
            $res = $this->request('POST', "/api/workspaces/{$this->company->id()}/cloud-sessions", $this->company->creator, [
                'target_url' => $badUrl,
            ]);
            self::assertSame(422, $res->getStatusCode(), "Expected 422 for {$badUrl}: " . $res->getBody());
            self::assertSame('invalid_url', $this->json($res)['code']);
        }
    }
}
