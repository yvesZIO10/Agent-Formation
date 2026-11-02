<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\Config\EnvironmentBoolean;

final class EnvironmentBooleanTest extends TestCase
{
    /** @dataProvider validValues */
    public function testItParsesOnlyExplicitBooleanValues(
        mixed $value,
        bool $expected
    ): void {
        self::assertSame(
            $expected,
            EnvironmentBoolean::parse($value, 'TEST_FLAG')
        );
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function validValues(): iterable
    {
        yield 'boolean true' => [true, true];
        yield 'boolean false' => [false, false];
        yield 'integer one' => [1, true];
        yield 'integer zero' => [0, false];
        yield 'true string' => ['true', true];
        yield 'false string' => ['false', false];
        yield 'yes string' => [' YES ', true];
        yield 'no string' => ['no', false];
        yield 'on string' => ['on', true];
        yield 'off string' => ['OFF', false];
    }

    /** @dataProvider invalidValues */
    public function testItRejectsAmbiguousValues(mixed $value): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Invalid boolean environment flag: TEST_FLAG.'
        );

        EnvironmentBoolean::parse($value, 'TEST_FLAG');
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidValues(): iterable
    {
        yield 'empty string' => [''];
        yield 'arbitrary string' => ['enabled'];
        yield 'integer two' => [2];
        yield 'null' => [null];
        yield 'array' => [[]];
    }
}
