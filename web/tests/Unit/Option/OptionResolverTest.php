<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use ArrayIterator;
use Option\Application\OptionSecretPolicy;
use Option\Domain\Entities\OptionEntity;
use Option\Domain\ValueObjects\Key;
use Option\Domain\ValueObjects\Value;
use Option\Infrastructure\OptionResolver;
use Option\Infrastructure\Security\OptionSecretCipher;
use Option\Infrastructure\Security\OptionPlaintextValueEditor;
use Option\Infrastructure\Security\OptionStorageCodec;
use Option\Infrastructure\Security\OptionStorageException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\InMemoryKeyEncryptionKeyProvider;

final class OptionResolverTest extends TestCase
{
    public function testPreservesNativeScalarsAndConvertsStringScalars(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new ArrayIterator([
            new OptionEntity(
                new Key('types'),
                new Value((string) json_encode([
                    'native_false' => false,
                    'native_true' => true,
                    'native_integer' => 42,
                    'native_float' => 12.5,
                    'string_integer' => '7',
                    'string_float' => '3.25',
                    'string_true' => 'true',
                    'string_false' => 'false',
                    'list' => ['one', 'two'],
                    'text' => 'Avatawork',
                ], JSON_THROW_ON_ERROR))
            ),
        ]));

        $resolver = new OptionResolver(
            $dispatcher,
            new OptionStorageCodec(
                new OptionSecretPolicy(),
                new OptionSecretCipher(
                    InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                new OptionPlaintextValueEditor(),
                false,
            ),
        );

        self::assertFalse($resolver->resolve('option.types.native_false'));
        self::assertTrue($resolver->resolve('option.types.native_true'));
        self::assertSame(42, $resolver->resolve('option.types.native_integer'));
        self::assertSame(12.5, $resolver->resolve('option.types.native_float'));
        self::assertSame(7, $resolver->resolve('option.types.string_integer'));
        self::assertSame(3.25, $resolver->resolve('option.types.string_float'));
        self::assertTrue($resolver->resolve('option.types.string_true'));
        self::assertFalse($resolver->resolve('option.types.string_false'));
        self::assertSame(['one', 'two'], $resolver->resolve('option.types.list'));
        self::assertSame('Avatawork', $resolver->resolve('option.types.text'));
    }

    public function testStrictStorageVerificationNeverSwallowsRepositoryFailure(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->method('dispatch')
            ->willThrowException(new RuntimeException('database unavailable'));
        $resolver = new OptionResolver(
            $dispatcher,
            new OptionStorageCodec(
                new OptionSecretPolicy(),
                new OptionSecretCipher(
                    InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                new OptionPlaintextValueEditor(),
                false,
            ),
        );

        $this->expectException(RuntimeException::class);
        $resolver->verifyStorage();
    }

    public function testVerifyStorageKeepsWhatItAlreadyDecrypted(): void
    {
        // Production boot calls verifyStorage(), which used to read and decrypt
        // every option and then discard the result — so the next resolver call
        // repeated the whole query and decryption on every request.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->willReturn(new ArrayIterator([
                new OptionEntity(
                    new Key('site'),
                    new Value((string) json_encode(
                        ['name' => 'Avatawork'],
                        JSON_THROW_ON_ERROR,
                    ))
                ),
            ]));

        $resolver = $this->resolver($dispatcher);
        $resolver->verifyStorage();

        self::assertSame('Avatawork', $resolver->resolve('option.site.name'));
        self::assertTrue($resolver->canResolve('option.site.name'));
        self::assertSame(
            ['option' => ['site' => ['name' => 'Avatawork']]],
            $resolver->getOptionMap(),
        );
    }

    public function testAFailedVerificationPublishesNothing(): void
    {
        // Fail-closed: a partial pass must not become the resolver's view of
        // the configuration, or a boot failure would look like a fresh install.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn(new ArrayIterator([
            new OptionEntity(new Key('good'), new Value('"kept"')),
            'not an option entity',
        ]));

        $resolver = $this->resolver($dispatcher);

        try {
            $resolver->verifyStorage();
            self::fail('The invalid record should have stopped the pass.');
        } catch (OptionStorageException) {
            // Expected.
        }

        // Nothing was published, so the next read re-runs the pass and fails
        // again rather than serving a half-built configuration.
        $this->expectException(OptionStorageException::class);
        $resolver->canResolve('option.good');
    }

    private function resolver(Dispatcher $dispatcher): OptionResolver
    {
        return new OptionResolver(
            $dispatcher,
            new OptionStorageCodec(
                new OptionSecretPolicy(),
                new OptionSecretCipher(
                    InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                new OptionPlaintextValueEditor(),
                false,
            ),
        );
    }
}
