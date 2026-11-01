<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WorkFolder\Domain\ValueObjects\WorkFolderBrandKit;

final class WorkFolderBrandKitTest extends TestCase
{
    public function testAKitKeepsWhatTheAgentMustUseExactly(): void
    {
        $kit = WorkFolderBrandKit::normalize([
            'colors' => [['name' => 'Ambre', 'hex' => '#c8742b'], ['name' => 'vide', 'hex' => '']],
            'fonts' => ['Cormorant Garamond', ' '],
            'tagline' => ' NKOA — Eau de parfum ',
            'legal' => 'Marque fictive créée pour un test.',
            'files' => [['id' => '01A0E954-9273-7361-8BE4-D2DA6D49BE41', 'role' => 'logo'], ['id' => '01a0e954-9273-7361-8be4-d2da6d49be42', 'role' => 'unknown']],
        ]);

        self::assertSame([['name' => 'Ambre', 'hex' => '#C8742B']], $kit['colors']);
        self::assertSame(['Cormorant Garamond'], $kit['fonts']);
        self::assertSame('NKOA — Eau de parfum', $kit['tagline']);
        // An unknown role is dropped rather than guessed.
        self::assertSame([['id' => '01a0e954-9273-7361-8be4-d2da6d49be41', 'role' => 'logo']], $kit['files']);
        self::assertFalse(WorkFolderBrandKit::isEmpty($kit));
        self::assertTrue(WorkFolderBrandKit::isEmpty(WorkFolderBrandKit::normalize([])));

        $text = WorkFolderBrandKit::describe($kit, 'NKOA');
        self::assertStringContainsString('Kit de marque du client « NKOA »', $text);
        self::assertStringContainsString('Ambre #C8742B', $text);
        self::assertStringContainsString('« NKOA — Eau de parfum »', $text);
        self::assertStringContainsString('Fichier logo : 01a0e954-9273-7361-8be4-d2da6d49be41', $text);
    }

    public function testAColorMustBeAHexCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WorkFolderBrandKit::normalize(['colors' => [['name' => 'Rouge', 'hex' => 'red']]]);
    }
}
