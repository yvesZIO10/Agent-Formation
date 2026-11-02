<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use InvalidArgumentException;
use Option\Application\OptionSecretPolicy;
use Option\Application\SmtpOptionSecretPreserver;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;

final class SmtpOptionSecretPreserverTest extends TestCase
{
    public function testItRestoresPasswordOnlyForTheSameCredentialBoundary(): void
    {
        $preserved = $this->preserver()->preserve([
            'smtp' => [
                'host' => 'SMTP.EXAMPLE.TEST',
                'port' => 587,
                'username' => 'mailer@example.test',
                'password' => OptionSecretPolicy::SENTINEL,
            ],
        ]);

        self::assertSame(
            'current-smtp-password',
            $preserved['smtp']['password'] ?? null,
        );
    }

    /** @dataProvider changedBoundaryProvider */
    public function testItRejectsPasswordReuseAcrossCredentialBoundaries(
        array $changes,
    ): void {
        $submitted = [
            'host' => 'smtp.example.test',
            'port' => 587,
            'username' => 'mailer@example.test',
            'password' => OptionSecretPolicy::SENTINEL,
            ...$changes,
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be reused');
        $this->preserver()->preserve(['smtp' => $submitted]);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function changedBoundaryProvider(): iterable
    {
        yield 'host' => [['host' => 'attacker.example.test']];
        yield 'port' => [['port' => 2525]];
        yield 'username' => [['username' => 'other@example.test']];
    }

    private function preserver(): SmtpOptionSecretPreserver
    {
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->method('getOptionMap')->willReturn([
            'option' => [
                'smtp' => [
                    'host' => 'smtp.example.test',
                    'port' => 587,
                    'username' => 'mailer@example.test',
                    'password' => 'current-smtp-password',
                ],
            ],
        ]);

        return new SmtpOptionSecretPreserver(
            $resolver,
            new OptionSecretPolicy(),
        );
    }
}
