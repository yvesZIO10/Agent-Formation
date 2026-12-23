<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Pdf\GuidePdf;
use Shared\Infrastructure\Pdf\PdfText;

final class PdfTextTest extends TestCase
{
    public function testDecodesDoubleEncodedHtmlEntitiesWhilePreservingCodeBlocks(): void
    {
        $raw = <<<'MD'
## Contexte &amp; outil concerné

Escalader au DAF si &gt; 5 000 € &amp;amp; prévenir &quot;Compta&quot; (`a &amp; b` reste intact).

```html
<div data-x="1 &amp; 2">&gt;</div>
```

```mermaid
flowchart TD
  A["Montant &gt; 5 000 €"] --&gt; B["Validation DAF &amp; Compta"]
```
MD;

        $decoded = PdfText::decodeEntities($raw);

        self::assertStringContainsString('## Contexte & outil concerné', $decoded);
        self::assertStringContainsString('Escalader au DAF si > 5 000 € & prévenir "Compta"', $decoded);
        self::assertStringContainsString('(`a &amp; b` reste intact)', $decoded);
        self::assertStringContainsString('<div data-x="1 &amp; 2">&gt;</div>', $decoded);
        self::assertStringContainsString('A["Montant > 5 000 €"] --> B["Validation DAF & Compta"]', $decoded);
    }

    public function testMarkdownToEditorialHtmlRendersChecklistsTablesMermaidAndImages(): void
    {
        $md = <<<'MD'
Texte &amp; seuil &gt; 5 000 €.

- [ ] Vérifier le **bon de commande**
- [x] Confirmer la conformité

| Seuil | Validateur |
| --- | --- |
| <= 5 000 € | Manager |
| > 5 000 € | DAF |

![Écran Odoo](/api/workspaces/ws-1/knowledge/captures/abcdef123456_cap_odoo.png)

```mermaid
flowchart TD
  A["Réception"] --> B["Validation"]
```
MD;

        $html = PdfText::markdownToEditorialHtml(
            $md,
            static fn(string $url): ?string => str_contains($url, 'cap_odoo.png')
                ? 'data:image/png;base64,iVBORw0KGgo='
                : null,
        );

        self::assertStringContainsString('Texte &amp; seuil &gt; 5 000 €.', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
        self::assertStringNotContainsString('&amp;gt;', $html);
        self::assertStringContainsString('<ul class="pdf-checklist">', $html);
        self::assertStringContainsString('class="pdf-check"', $html);
        self::assertStringContainsString('class="pdf-check pdf-check-on"', $html);
        self::assertStringContainsString('<table>', $html);
        self::assertStringContainsString('<td>DAF</td>', $html);
        self::assertStringContainsString('<figure class="pdf-figure"><img src="data:image/png;base64,iVBORw0KGgo=" alt="Écran Odoo"><figcaption>Écran Odoo</figcaption></figure>', $html);
        self::assertStringContainsString('<figure class="pdf-diagram"><div class="mermaid-source" data-mermaid="flowchart TD', $html);
    }

    public function testGuidePdfFallbackDecodesHtmlEntitiesAndPreservesNewlines(): void
    {
        $pdf = (new GuidePdf())->render(
            'Validation &amp; factures',
            'Odoo &amp; Co',
            'Seuil &gt; 5 000 €',
            [
                [
                    'title' => 'Droits &amp; prérequis',
                    'comment' => "- Ligne 1\n- Ligne 2 si &gt; 5 000 €",
                    'image' => null,
                ],
            ],
            'Fin &amp; archivage.',
            null,
            '02/12/2026',
        );

        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertStringNotContainsString('&amp;', $pdf);
        self::assertStringNotContainsString('&gt;', $pdf);
        self::assertStringContainsString('(Validation & factures)', $pdf);
        self::assertStringContainsString('(Droits & pr', $pdf);
        self::assertStringContainsString('(- Ligne 1)', $pdf);
        self::assertStringContainsString('(- Ligne 2 si > 5 000 ', $pdf);
    }

    public function testMarkdownToPlainKeepsNoSignOfMarkdown(): void
    {
        $md = <<<'MD'
### Règles

> Toujours **vérifier** le _montant_ (`TTC`) &amp; la date.

| Seuil | Validateur |
| :--- | ---: |
| <= 5 000 € | Manager |

---

3. Ouvrir
   - la caisse
   - le journal
4. Fermer

- [x] Fait
- [ ] À faire

```visual
{"title":"Le parcours","elements":[]}
```
MD;

        self::assertSame(
            "Règles\nToujours vérifier le montant (TTC) & la date.\nSeuil · Validateur\n<= 5 000 € · Manager\n"
            . "3. Ouvrir\n• la caisse\n• le journal\n4. Fermer\n[x] Fait\n[ ] À faire\n[Schéma visuel : Le parcours]",
            PdfText::markdownToPlain($md),
        );
    }
}
