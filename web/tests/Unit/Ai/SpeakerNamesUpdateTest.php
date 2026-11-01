<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMetadataPolicy;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\RequestHandlers\Api\Library\UpdateItemRequestHandler;
use Presentation\Validation\Validator;
use ReflectionClass;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/** The names typed above a meeting reach the server (27/10): they used to vanish on reload. */
final class SpeakerNamesUpdateTest extends TestCase
{
    public function testSpeakerNamesSentAsAnObjectAreKept(): void
    {
        $sent = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (object $cmd) use (&$sent): never {
                $sent = $cmd;
                throw new RuntimeException('stop');
            },
        );
        /** @var LegacyContentMigrator $migrator */
        $migrator = (new ReflectionClass(LegacyContentMigrator::class))->newInstanceWithoutConstructor();
        $handler = new UpdateItemRequestHandler(
            $this->createMock(LibraryItemAccessControl::class),
            $this->createMock(Validator::class),
            $dispatcher,
            $migrator,
            new ProviderMetadataPolicy(),
        );
        $id = '11111111-1111-4111-8111-111111111111';
        // As the JSON body is decoded in the app: objects, not arrays.
        $speakers = (object) ['A' => '  Awa ', 'B' => '', 'C' => ['x'], str_repeat('Z', 17) => 'Too long'];
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/library/transcriptions/' . $id)
            ->withAttribute('id', $id)
            ->withAttribute(UserEntity::class, $this->createMock(UserEntity::class))
            ->withParsedBody((object) ['meta' => (object) [
                'speakers' => $speakers,
                'speaker_members' => (object) ['A' => '22222222-2222-4222-8222-222222222222', 'B' => ''],
            ]]);

        try {
            $handler->handle($request);
        } catch (RuntimeException) {
        }

        self::assertInstanceOf(UpdateLibraryItemCommand::class, $sent);
        self::assertSame([
            'speakers' => ['A' => 'Awa'],
            'speaker_members' => ['A' => '22222222-2222-4222-8222-222222222222'],
        ], $sent->meta);
    }
}
