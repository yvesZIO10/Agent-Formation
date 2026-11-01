<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Governance\MicrosoftLocalReadiness;
use PHPUnit\Framework\TestCase;

final class MicrosoftLocalReadinessTest extends TestCase
{
    private array $environment;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->environment = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->environment;
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testReportsReadyWithDistinctAppsCertificatesAndMasterKey(): void
    {
        $report = $this->inspectWithCertificatesValidFor(365);

        self::assertTrue($report['ready']);
        self::assertCount(6, $report['checks']);
        self::assertStringContainsString('/', $report['checks'][2]['detail'], 'shows the expiry date');
    }

    /** Nothing read the expiry: SSO, Graph and sync would all have stopped the same day. */
    public function testACertificateExpiringWithinThirtyDaysRequiresAction(): void
    {
        $report = $this->inspectWithCertificatesValidFor(10);

        self::assertFalse($report['ready']);
        self::assertFalse($report['checks'][2]['ready']);
    }

    /** @return array{ready:bool,checks:list<array{key:string,label:string,ready:bool,detail:string}>} */
    private function inspectWithCertificatesValidFor(int $days): array
    {
        [$privateKey, $certificate] = \Microsoft\Infrastructure\Security\MicrosoftKeyMaterial::certificate('Readiness test', $days);
        foreach (['MICROSOFT_SSO', 'MICROSOFT_GRAPH_DELEGATED', 'MICROSOFT_GRAPH_SERVICE'] as $prefix) {
            $path = $this->temporary(json_encode([
                '1' => [
                    'private_key_b64' => base64_encode($privateKey),
                    'certificate_b64' => base64_encode($certificate),
                ],
            ], JSON_THROW_ON_ERROR));
            $_ENV[$prefix . '_CERTIFICATE_KEYRING'] = '';
            $_ENV[$prefix . '_CERTIFICATE_KEYRING_FILE'] = $path;
            $_ENV[$prefix . '_CERTIFICATE_CURRENT_VERSION'] = '1';
        }
        $master = $this->temporary(json_encode(['1' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR));
        $_ENV['MICROSOFT_TOKEN_MASTER_KEYRING_FILE'] = $master;
        $_ENV['MICROSOFT_TOKEN_MASTER_KEY_VERSION'] = '1';

        return (new MicrosoftLocalReadiness())->inspect(
            '11111111-1111-4111-8111-111111111111',
            '22222222-2222-4222-8222-222222222222',
            '33333333-3333-4333-8333-333333333333',
            'https://avatawork.localhost/microsoft/graph/callback',
        );
    }

    public function testReportsActionRequiredWithoutApplications(): void
    {
        $report = (new MicrosoftLocalReadiness())->inspect(null, null, null, null);

        self::assertFalse($report['ready']);
        self::assertFalse($report['checks'][0]['ready']);
    }

    private function temporary(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'microsoft-readiness-');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->files[] = $path;
        return $path;
    }
}
