<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Presentation\Services\DocumentTemplates;

/** The document templates (e15): the platform's, and those an admin writes in Settings. */
final class DocumentTemplatesTest extends TestCase
{
    public function testAnAdminsTemplateIsReadFromItsStructureAfterThePlatformsOwn(): void
    {
        $templates = new DocumentTemplates(json_encode([
            ['title' => 'Rapport mensuel', 'icon' => 'ti-chart-line', 'description' => 'Le mois du client',
                'structure' => "# ?Mois et client\n## Chiffres\n?Les ventes du mois\nUne ligne écrite.", 'instruction' => 'Remplis depuis le dossier.'],
            ['title' => '', 'structure' => '# Sans nom'],
            ['title' => 'Icône inventée', 'icon' => 'javascript:alert(1)', 'structure' => 'Texte'],
        ]));

        $all = $templates->all();
        self::assertSame(['brief', 'meeting', 'creative', 'admin-0', 'admin-2'], array_column($all, 'key'));
        self::assertNotSame('', $all[0]['instruction']);
        self::assertSame('ti-file-text', $all[4]['icon']);

        $report = $all[3];
        self::assertSame('Remplis depuis le dossier.', $report['instruction']);
        self::assertSame(
            [['header', '', 'Mois et client'], ['header', 'Chiffres', null], ['paragraph', '', 'Les ventes du mois'], ['paragraph', 'Une ligne écrite.', null]],
            array_map(fn (array $block) => [$block['type'], $block['data']['text'], $block['data']['hint'] ?? null], $report['blocks'])
        );
    }
}
