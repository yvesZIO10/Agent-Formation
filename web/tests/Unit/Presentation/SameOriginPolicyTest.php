<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Security\SameOriginPolicy;

final class SameOriginPolicyTest extends TestCase
{
    public function testAcceptsEquivalentExplicitDefaultPort(): void
    {
        $request = (new ServerRequest(uri: 'https://app.avatawork.test/reset'))
            ->withHeader('Origin', 'https://app.avatawork.test:443');

        self::assertTrue((new SameOriginPolicy())->allows($request));
    }

    /**
     * @dataProvider deceptiveOriginProvider
     */
    public function testRejectsDeceptiveOrigin(string $origin): void
    {
        $request = (new ServerRequest(uri: 'https://app.avatawork.test/reset'))
            ->withHeader('Origin', $origin);

        self::assertFalse((new SameOriginPolicy())->allows($request));
    }

    /** @return iterable<string,array{string}> */
    public static function deceptiveOriginProvider(): iterable
    {
        yield 'different host' => ['https://attacker.example'];
        yield 'host suffix' => ['https://app.avatawork.test.attacker.example'];
        yield 'userinfo' => ['https://app.avatawork.test@attacker.example'];
        yield 'path' => ['https://app.avatawork.test/reset'];
        yield 'query' => ['https://app.avatawork.test?next=attacker'];
        yield 'fragment' => ['https://app.avatawork.test#attacker'];
        yield 'wrong port' => ['https://app.avatawork.test:444'];
        yield 'unsupported scheme' => ['ftp://app.avatawork.test'];
    }

    public function testRequiresSameOriginFetchMetadataWithoutOrigin(): void
    {
        $policy = new SameOriginPolicy();
        $request = new ServerRequest(uri: 'https://app.avatawork.test/reset');

        self::assertFalse(
            $policy->allows($request->withHeader('Sec-Fetch-Site', 'cross-site'))
        );
        self::assertTrue(
            $policy->allows($request->withHeader('Sec-Fetch-Site', 'same-origin'))
        );
    }
}
