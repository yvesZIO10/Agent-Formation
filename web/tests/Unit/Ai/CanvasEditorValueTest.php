<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\CanvasEditorValue;
use PHPUnit\Framework\TestCase;

/** 02/10 : un document du Canvas modifié dans l'éditeur de documents revient tel qu'il était écrit. */
final class CanvasEditorValueTest extends TestCase
{
    public function testACanvasDocumentComesBackAsItWasWritten(): void
    {
        $markdown = <<<'MD'
# Guide pratique : l’ergonomie du poste de travail

## Objectif

Un poste bien réglé limite les tensions.
Adaptez les réglages à votre **morphologie**.

| Élément | Réglage conseillé |
| --- | --- |
| Siège | Pieds à plat |

> Une citation
> sur deux lignes

```
x = 1;

y = 2;
```

- [x] Fait
- [ ] À faire

1. Un
2. Deux

Un [lien](https://example.test) et *de l’italique*.
MD;
        $canvas = new CanvasEditorValue();
        $value = $canvas->fromMarkdown($markdown);

        self::assertSame(['header', 'header', 'paragraph', 'table', 'quote', 'code', 'checklist', 'list', 'paragraph'], array_column($value['blocks'], 'type'));
        self::assertStringContainsString('tensions.<br>Adaptez', $value['blocks'][2]['data']['text'], 'un paragraphe sur deux lignes garde son retour à la ligne');
        self::assertSame("x = 1;\n\ny = 2;", $value['blocks'][5]['data']['code'], 'le code reste intact, lignes vides comprises');
        self::assertSame($markdown, $canvas->toMarkdown($value));
    }

    public function testAPictureComesBackAsTheMediaBlockItWasWrittenFrom(): void
    {
        $markdown = "Texte.\n\n![Plan 1 — clé](https://cdn.example.test/plan.png)\n\nSuite.";
        $canvas = new CanvasEditorValue();
        $value = $canvas->fromMarkdown($markdown);

        self::assertSame(['paragraph', 'avataworkAsset', 'paragraph'], array_column($value['blocks'], 'type'));
        self::assertSame(['image', 'Plan 1 — clé', 'https://cdn.example.test/plan.png'],
            [$value['blocks'][1]['data']['asset_type'], $value['blocks'][1]['data']['title'], $value['blocks'][1]['data']['preview_url']]);
        self::assertSame($markdown, $canvas->toMarkdown($value));
    }

    public function testAnEditBecomesMarkdown(): void
    {
        $markdown = (new CanvasEditorValue())->toMarkdown(['blocks' => [
            ['type' => 'header', 'data' => ['text' => 'Titre', 'level' => 2]],
            ['type' => 'paragraph', 'data' => ['text' => 'Ligne <b>une</b><br>Ligne deux']],
        ]]);

        self::assertSame("## Titre\n\nLigne **une**\nLigne deux", $markdown);
    }
}
