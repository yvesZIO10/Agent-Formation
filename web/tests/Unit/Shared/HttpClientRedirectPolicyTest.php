<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

final class HttpClientRedirectPolicyTest extends TestCase
{
    public function testSharedAuthenticatedPsrClientDisablesRedirects(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
            . '/src/Shared/Infrastructure/Providers/HttpClientServiceProvider.php',
        );
        self::assertIsString($source);
        self::assertMatchesRegularExpression(
            "/'max_redirects'\s*=>\s*0/",
            $source,
        );
    }
}
