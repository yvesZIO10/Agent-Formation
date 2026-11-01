<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Config\EnvironmentBoolean;

final class SecurityContainmentContractTest extends TestCase
{
    private const FLAGS = [
        'SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED',
        'SECURITY_PROVIDER_WEBHOOKS_ENABLED',
        'SECURITY_PROVIDER_METADATA_WRITES_ENABLED',
        'SECURITY_OFFLINE_PAYMENTS_ENABLED',
    ];

    public function testCriticalIntegrationSurfacesAreFailClosedByDefault(): void
    {
        $environment = $this->read('.env.example');

        foreach (self::FLAGS as $flag) {
            self::assertMatchesRegularExpression(
                '/^' . preg_quote($flag, '/') . '=false$/m',
                $environment,
                $flag . ' must remain disabled in the distributed defaults.'
            );
        }
    }

    public function testEveryContainmentFlagUsesTheStrictFailClosedParser(): void
    {
        $container = $this->read('bootstrap/container.php');

        $fallback = (new \ReflectionMethod(EnvironmentBoolean::class, 'read'))
            ->getParameters()[1]
            ->getDefaultValue();
        self::assertFalse($fallback);

        foreach (self::FLAGS as $flag) {
            self::assertMatchesRegularExpression(
                "/EnvironmentBoolean::read\\(\\s*'"
                . preg_quote($flag, '/')
                . "'(?:,\\s*false)?\\s*,?\\s*\\)/s",
                $container,
                $flag . ' must use the strict parser with its false fallback.'
            );
        }
    }

    private function read(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $relativePath);
        self::assertIsString($contents);

        return $contents;
    }
}
