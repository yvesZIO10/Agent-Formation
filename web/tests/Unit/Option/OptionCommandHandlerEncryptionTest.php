<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Option\Application\CommandHandlers\SaveOptionCommandHandler;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\OptionSecretPolicy;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\Exceptions\OptionNotFoundException;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Domain\ValueObjects\Key;
use Option\Infrastructure\Security\OptionSecretCipher;
use Option\Infrastructure\Security\OptionPlaintextValueEditor;
use Option\Infrastructure\Security\OptionStorageCodec;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class OptionCommandHandlerEncryptionTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('sodium')) {
            self::markTestSkipped(
                'ext-sodium is required for option storage encryption tests.',
            );
        }
    }

    public function testSaveHandlerNeverHandsPlaintextSecretToRepository(): void
    {
        $key = new Key('smtp');
        $repository = $this->createMock(OptionRepositoryInterface::class);
        $repository
            ->method('ofKey')
            ->willThrowException(new OptionNotFoundException($key));
        $repository
            ->expects(self::once())
            ->method('add')
            ->with(self::callback(function (OptionEntity $option): bool {
                $stored = (string) $option->getValue()->value;
                self::assertStringNotContainsString(
                    'repository-plaintext-example',
                    $stored,
                );
                self::assertStringContainsString(
                    OptionSecretCipher::FORMAT,
                    $stored,
                );

                return true;
            }))
            ->willReturnSelf();

        $events = $this->createMock(EventDispatcherInterface::class);
        $events
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnArgument(0);
        $codec = new OptionStorageCodec(
            new OptionSecretPolicy(),
            new OptionSecretCipher(
                InMemoryKeyEncryptionKeyProvider::oneVersion(),
            ),
            new OptionPlaintextValueEditor(),
            false,
        );
        $handler = new SaveOptionCommandHandler(
            $repository,
            $events,
            $codec,
        );

        $saved = $handler->handle(new SaveOptionCommand(
            'smtp',
            json_encode(
                [
                    'host' => 'smtp.example.com',
                    'password' => 'repository-plaintext-example',
                ],
                JSON_THROW_ON_ERROR,
            ),
        ));

        self::assertSame(
            'repository-plaintext-example',
            json_decode(
                (string) $codec->decode(
                    $saved->getKey(),
                    $saved->getValue(),
                )->value,
                true,
                8,
                JSON_THROW_ON_ERROR,
            )['password'],
        );
    }
}
