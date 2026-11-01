<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMetadataPolicy;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Library\UpdateItemRequestHandler;
use Presentation\Validation\Validator;
use ReflectionClass;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

final class ProviderMetadataWriteSecurityTest extends TestCase
{
    /** @dataProvider featureStates */
    public function testPublicUpdateRejectsReservedProviderMetadata(
        bool $containmentReleased,
        StatusCode $expectedStatus,
    ): void {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $accessControl = $this->createMock(LibraryItemAccessControl::class);
        $accessControl->expects(self::once())->method('denyUnlessGranted');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        /** @var LegacyContentMigrator $legacyMigrator */
        $legacyMigrator = (new ReflectionClass(
            LegacyContentMigrator::class,
        ))->newInstanceWithoutConstructor();
        $handler = new UpdateItemRequestHandler(
            $accessControl,
            $validator,
            $dispatcher,
            $legacyMigrator,
            new ProviderMetadataPolicy(),
            $containmentReleased,
        );
        $id = '11111111-1111-4111-8111-111111111111';
        $request = (new ServerRequestFactory())
            ->createServerRequest('PATCH', '/api/library/' . $id)
            ->withAttribute('id', $id)
            ->withAttribute(
                UserEntity::class,
                $this->createMock(UserEntity::class),
            )
            ->withParsedBody([
                'meta' => [
                    'falai_status_url' => 'https://attacker.example/steal',
                ],
            ]);

        try {
            $handler->handle($request);
            self::fail('Reserved metadata must be rejected.');
        } catch (HttpException $error) {
            self::assertSame($expectedStatus, $error->statusCode);
            self::assertSame('reserved_provider_metadata', $error->errorCode);
            self::assertSame('meta.falai_status_url', $error->param);
        }
    }

    /** @return iterable<string,array{bool,StatusCode}> */
    public static function featureStates(): iterable
    {
        yield 'containment enabled' => [false, StatusCode::SERVICE_UNAVAILABLE];
        yield 'permanent policy' => [true, StatusCode::FORBIDDEN];
    }
}
