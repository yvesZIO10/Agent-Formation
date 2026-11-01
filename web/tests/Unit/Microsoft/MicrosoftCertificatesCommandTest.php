<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Infrastructure\Security\MicrosoftKeyMaterial;
use PHPUnit\Framework\TestCase;
use Presentation\Commands\MicrosoftCertificatesCommand;
use Symfony\Component\Console\Tester\CommandTester;

/** Certificates used to come only from a « local » one-year command that also rewrote the site domain. */
final class MicrosoftCertificatesCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/avw-ms-certs-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        file_put_contents($this->root . '/.env', "APP_NAME=\"Avatawork\"\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/var/microsoft/*') ?: [] as $file) { unlink($file); }
        @rmdir($this->root . '/var/microsoft');
        @rmdir($this->root . '/var');
        @unlink($this->root . '/.env');
        @rmdir($this->root);
    }

    public function testCreatesTwoYearCertificatesThenRotatesWithoutCuttingTheCurrentOne(): void
    {
        $tester = new CommandTester(new MicrosoftCertificatesCommand($this->root));

        self::assertSame(0, $tester->execute([]));
        $first = $this->env('MICROSOFT_GRAPH_SERVICE_CERTIFICATE_CURRENT_VERSION');
        self::assertNotNull($first);
        self::assertStringNotContainsString('PRIVATE KEY', $tester->getDisplay());
        $keyring = json_decode((string) file_get_contents($this->root . '/var/microsoft/service-certificate-keyring.json'), true);
        $expires = MicrosoftKeyMaterial::expiresAt($keyring[$first]['certificate_b64']);
        self::assertGreaterThan(new \DateTimeImmutable('+700 days'), $expires);
        self::assertStringContainsString('APP_NAME="Avatawork"', (string) file_get_contents($this->root . '/.env'));

        sleep(1); // versions are stamped to the second
        self::assertSame(0, $tester->execute(['--rotate' => true]));
        self::assertSame($first, $this->env('MICROSOFT_GRAPH_SERVICE_CERTIFICATE_CURRENT_VERSION'), 'still signing with the current one');
        preg_match('/--activate=(\S+)/', $tester->getDisplay(), $next);

        self::assertSame(0, $tester->execute(['--activate' => $next[1]]));
        self::assertSame($next[1], $this->env('MICROSOFT_GRAPH_SERVICE_CERTIFICATE_CURRENT_VERSION'));
        self::assertSame(1, $tester->execute(['--activate' => 'v-unknown']));
    }

    private function env(string $name): ?string
    {
        preg_match('/^' . $name . '="([^"]*)"\r?$/m', (string) file_get_contents($this->root . '/.env'), $match);

        return $match[1] ?? null;
    }
}
