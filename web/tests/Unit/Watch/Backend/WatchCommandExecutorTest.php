<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Backend;

use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Easy\Http\Message\StatusCode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Services\WatchCommandExecutor;

final class WatchCommandExecutorTest extends TestCase
{
    public function testUnresolvableSourceUrlIsTheCallersFaultNotAServerError(): void
    {
        try {
            (new WatchCommandExecutor())->execute(static function (): never {
                throw new WebResearchRequestException('URL host could not be resolved.');
            });
            self::fail('The URL guard refusal must become an HTTP error.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::UNPROCESSABLE_ENTITY, $error->statusCode);
            self::assertSame('watch_invalid_source_url', $error->errorCode);
            self::assertStringContainsString('URL host could not be resolved.', $error->getMessage());
        }
    }

    public function testHandlerWordingReachesThePerson(): void
    {
        try {
            (new WatchCommandExecutor())->execute(static function (): never {
                throw new InvalidArgumentException('Une veille par URL exige au moins une URL.');
            });
            self::fail('Invalid configuration must become an HTTP error.');
        } catch (HttpException $error) {
            self::assertSame('watch_invalid_configuration', $error->errorCode);
            self::assertSame('Une veille par URL exige au moins une URL.', $error->getMessage());
        }
    }
}
