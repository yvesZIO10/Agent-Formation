<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * US-141: the runbook sends its reader to other documents. A link that
 * points nowhere leaves the operator alone at the worst moment.
 */
final class DocumentationLinksTest extends TestCase
{
    public function testEveryRelativeLinkOfTheDocumentationLeadsSomewhere(): void
    {
        $broken = [];
        foreach ($this->documents() as $document) {
            $text = (string) preg_replace('/```.*?```/s', '', (string) file_get_contents($document));
            preg_match_all('/\]\(([^)\s]+)\)/', $text, $links);
            foreach ($links[1] as $link) {
                if (preg_match('/\A(https?:|mailto:|#)/', $link) === 1) {
                    continue;
                }
                $target = dirname($document) . '/' . explode('#', $link)[0];
                if (!file_exists($target)) {
                    $broken[] = substr($document, strlen($this->root()) + 1) . ' -> ' . $link;
                }
            }
        }

        self::assertSame([], $broken, 'Broken documentation links: ' . implode('; ', $broken));
    }

    public function testRunbookCoversEveryOperationOfTheAuditPlan(): void
    {
        $runbook = (string) file_get_contents($this->root() . '/docs/RUNBOOK.md');
        $sections = [
            'Installation locale', 'Construction et tests', 'Déploiement et mise à jour',
            'Configuration de la production', 'Sauvegarde et restauration', 'Diagnostic d\'incident',
            'Redémarrage des services', 'Rotation des secrets', 'Supervision',
        ];

        foreach ($sections as $section) {
            self::assertMatchesRegularExpression('/^## \d+\. ' . preg_quote($section, '/') . '$/m', $runbook, $section);
        }
    }

    public function testEveryMajorModuleOfTheAuditPlanIsDocumented(): void
    {
        $modules = (string) file_get_contents($this->root() . '/docs/developer/MODULES.md');
        $expected = [
            'Ai', 'Billing', 'User', 'Workspace', 'Privacy', 'Publication',
            'WorkFolder', 'Chatbot', 'Progression', 'Import', 'Migration',
        ];

        foreach ($expected as $module) {
            self::assertMatchesRegularExpression('/^## \d+\. ' . $module . '\b/m', $modules, $module);
        }
    }

    public function testEveryPointOfTheFinalChecklistHasAStateAndAProof(): void
    {
        $checklist = (string) file_get_contents($this->root() . '/docs/audit/remediation/CHECKLIST.md');
        preg_match_all('/^\| (\d+) \| [^|]+ \| ([^|]+) \| ([^|]+) \|$/m', $checklist, $rows, PREG_SET_ORDER);

        self::assertCount(44, $rows);
        self::assertSame(range(1, 44), array_map(static fn (array $row): int => (int) $row[1], $rows));
        foreach ($rows as $row) {
            self::assertMatchesRegularExpression(
                "/^(Fait|Attend le vendeur|Attend l'acquéreur|Hors périmètre du développement)/u",
                trim($row[2]),
                'Point ' . $row[1],
            );
            self::assertMatchesRegularExpression('/\]\(|`/', $row[3], 'Point ' . $row[1] . ' has no proof link');
        }
    }

    /** @return list<string> */
    private function documents(): array
    {
        $documents = [$this->root() . '/README.md', $this->root() . '/CONTRIBUTING.md', $this->root() . '/SECURITY.md'];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root() . '/docs')) as $file) {
            if ($file->getExtension() === 'md') {
                $documents[] = $file->getPathname();
            }
        }

        return $documents;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
