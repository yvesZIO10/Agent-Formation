<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Easy\Http\Message\StatusCode;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\WebPageRetrievalException;

/**
 * A remote page answering 403 is an ordinary outcome. Uncaught it reached the
 * generic handler as a 500 telling the user to try again — advice that can
 * never work for a host that refuses automated access on purpose.
 */
final class WebPageRetrievalExceptionTest extends TestCase
{
    /** @dataProvider refusalProvider */
    public function testAnAnsweredRefusalIsNamedAsOne(int $status): void
    {
        $exception = new WebPageRetrievalException(
            new WebResearchRequestException('Remote server returned HTTP ' . $status . '.', $status),
        );

        self::assertSame(StatusCode::UNPROCESSABLE_ENTITY, $exception->statusCode);
        self::assertSame('web_page_access_denied', $exception->errorCode);
        self::assertSame('This page refuses automated access.', $exception->getMessage());
    }

    /** @return array<string,array{int}> */
    public static function refusalProvider(): array
    {
        return [
            'unauthorized' => [401],
            'payment required' => [402],
            'forbidden' => [403],
            'method not allowed' => [405],
            'rate limited' => [429],
            'unavailable for legal reasons' => [451],
        ];
    }

    public function testATransportFailureIsNotPresentedAsARefusal(): void
    {
        // No status means the host never answered — a different thing to tell
        // the user, and a different thing to retry.
        $exception = new WebPageRetrievalException(
            new WebResearchRequestException('This URL is not allowed for web reading.'),
        );

        self::assertSame('web_page_unreachable', $exception->errorCode);
        self::assertSame('This page could not be retrieved.', $exception->getMessage());
    }

    public function testAServerSideFailureIsNotPresentedAsARefusal(): void
    {
        $exception = new WebPageRetrievalException(
            new WebResearchRequestException('Remote server returned HTTP 503.', 503),
        );

        self::assertSame('web_page_unreachable', $exception->errorCode);
    }

    public function testTheRemoteTextNeverReachesTheClient(): void
    {
        $exception = new WebPageRetrievalException(
            new WebResearchRequestException(
                'Blocked: token sk-secret rejected for account 4471.',
                403,
            ),
        );

        self::assertStringNotContainsString('sk-secret', $exception->getMessage());
        self::assertStringNotContainsString('4471', $exception->getMessage());
    }
}
