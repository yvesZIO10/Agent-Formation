<?php

declare(strict_types=1);

namespace Tests\Unit\File;

use File\Domain\ValueObjects\Url;
use PHPUnit\Framework\TestCase;
use Shared\Domain\Exceptions\InvalidValueException;

final class UrlTest extends TestCase
{
    public function testAcceptsSafeRootRelativeUrl(): void
    {
        self::assertSame(
            '/uploads/workspace/image.png',
            (new Url('/uploads/workspace/image.png'))->value,
        );
    }

    public function testRejectsProtocolRelativeUrl(): void
    {
        $this->expectException(InvalidValueException::class);

        new Url('//attacker.example/image.png');
    }

    public function testRejectsRelativeUrlWithBackslashes(): void
    {
        $this->expectException(InvalidValueException::class);

        new Url('/uploads\\image.png');
    }
}
