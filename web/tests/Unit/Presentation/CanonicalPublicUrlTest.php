<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;

final class CanonicalPublicUrlTest extends TestCase
{
    public function testConfiguredOriginBuildsPathAndTokenFragment(): void
    {
        $urls = new CanonicalPublicUrl('app.avatawork.test:8443', true);

        self::assertSame(
            'https://app.avatawork.test:8443/p/token#review_approved=secret',
            $urls->forPath('/p/token', 'review_approved=secret')
        );
    }

    /** @dataProvider invalidPathProvider */
    public function testExternalOrAmbiguousPathIsRejected(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CanonicalPublicUrl('app.avatawork.test', true))->forPath($path);
    }

    public function testInvalidConfiguredDomainIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CanonicalPublicUrl('attacker.test@app.avatawork.test', true);
    }

    public static function invalidPathProvider(): array
    {
        return [
            'absolute' => ['https://attacker.test/path'],
            'protocol relative' => ['//attacker.test/path'],
            'backslash' => ['/\\attacker.test/path'],
            'fragment in path' => ['/path#unexpected'],
        ];
    }
}
