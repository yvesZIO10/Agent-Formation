<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Pdf;

use Agent\Application\CompanyLogos;
use Agent\Application\GuidePages;
use Agent\Application\GuideTheme;
use DateTimeImmutable;
use Learning\Application\DemoBrowserClient;
use RuntimeException;
use Throwable;
use Workspace\Application\BrandKitExtractor;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Unified DemoBox Studio PDF Engine:
 * - Primary renderer: Headless Chromium (`DemoBrowserClient::renderPdf`) with self-hosted `Source Serif 4`
 *   + `Inter`, Claude-like DemoBox design tokens, Brand Kit accent/logo, full GFM Markdown (lists, ordered steps,
 *   SVG print checklists, tables, callouts, embedded captures), and real offline vector SVG Mermaid diagrams.
 * - Automatic resilient fallback: upgraded pure-PHP `GuidePdf` (clean UTF-8 entity decoding & DemoBox tokens)
 *   if Chromium microservice is unreachable (e.g. isolated unit tests).
 */
final class StudioPdfRenderer
{
    private const DEFAULT_ACCENT = '#fa5d19';

    public function __construct(
        private DemoBrowserClient $browser,
        private CompanyLogos $logos,
        private GuidePdf $fallback,
    ) {
    }

    /**
     * Resolves the workspace's primary accent color from Brand Kit → GuideTheme → Logo dominant color → DemoBox `#fa5d19`.
     */
    public function resolveAccent(WorkspaceEntity $workspace): string
    {
        return self::resolveBrandAccent($workspace, $this->logos->colors($workspace));
    }

    /**
     * Static variant usable from templates/builders that already hold logo colors.
     *
     * @param ?array<int,string> $logoColors
     */
    public static function resolveBrandAccent(WorkspaceEntity $workspace, ?array $logoColors = null): string
    {
        $brandKit = BrandKitExtractor::normalize($workspace->getBrandKit(), $workspace);
        $colors = is_array($brandKit['colors'] ?? null) ? $brandKit['colors'] : [];
        foreach (['primary', 'accent'] as $role) {
            foreach ($colors as $c) {
                if (!is_array($c) || ($c['role'] ?? '') !== $role) {
                    continue;
                }
                $hex = strtolower(trim((string) ($c['hex'] ?? '')));
                if (preg_match('/\A#[0-9a-f]{6}\z/', $hex) === 1 && !self::isTooLight($hex)) {
                    return $hex;
                }
            }
        }

        $theme = GuideTheme::of($workspace);
        $accent = $theme['accent'] ?? null;
        if (is_string($accent) && preg_match('/\A#[0-9a-f]{6}\z/i', $accent) === 1 && !self::isTooLight($accent)) {
            return strtolower($accent);
        }

        if (is_array($logoColors) && isset($logoColors[0]) && !self::isTooLight($logoColors[0])) {
            return strtolower($logoColors[0]);
        }

        return self::DEFAULT_ACCENT;
    }

    public function logoDataUri(WorkspaceEntity $workspace): ?string
    {
        $png = $this->logos->png($workspace);
        if ($png === null || $png === '') {
            return null;
        }

        return 'data:image/png;base64,' . base64_encode($png);
    }

    /**
     * Renders a full Claude-editorial SOP PDF with Brand Kit accent, logo, metadata grid,
     * clickable inline summary, rich GFM prose, SVG print checklists, embedded visuals, and vector Mermaid diagrams.
     *
     * @param array<string,mixed> $meta
     * @param list<string> $tags
     * @param ?callable(string): ?string $imageResolver
     */
    public function renderSop(
        WorkspaceEntity $workspace,
        string $title,
        string $markdown,
        array $meta,
        array $tags,
        string $versionLabel,
        bool $isPublished,
        ?callable $imageResolver = null,
    ): string {
        $cleanTitle = PdfText::frenchTypography(PdfText::cleanPlain($title));
        if ($cleanTitle === '') {
            $cleanTitle = 'Procédure interne';
        }
        $company = PdfText::cleanPlain($workspace->getName()->value) ?: 'DemoBox';
        $date = (new DateTimeImmutable())->format('d/m/Y');
        $accent = $this->resolveAccent($workspace);
        $logoUri = $this->logoDataUri($workspace);
        $objective = PdfText::frenchTypography(PdfText::cleanPlain((string) ($meta['objective'] ?? '')));

        $metaCards = [];
        $metaMap = [
            'owner' => 'Propriétaire',
            'roles' => 'Rôles concernés',
            'tools' => 'Outils',
            'frequency' => 'Fréquence',
            'sla' => 'SLA / Délai',
        ];
        foreach ($metaMap as $key => $label) {
            $val = PdfText::cleanPlain((string) ($meta[$key] ?? ''));
            if ($val !== '') {
                $metaCards[] = ['label' => $label, 'value' => $val];
            }
        }

        $cleanTags = [];
        foreach ($tags as $t) {
            $ct = PdfText::cleanPlain((string) $t);
            if ($ct !== '' && !in_array($ct, $cleanTags, true)) {
                $cleanTags[] = $ct;
            }
        }

        $sections = $this->parseMarkdownSections($markdown, $cleanTitle, $imageResolver);

        $doc = [
            'title' => $cleanTitle,
            'company' => $company,
            'date' => $date,
            'version_label' => PdfText::cleanPlain($versionLabel) ?: 'v1',
            'is_published' => $isPublished,
            'kicker' => 'Procédure interne · SOP',
            'objective' => $objective,
            'logo' => $logoUri,
            'accent' => $accent,
            'meta_cards' => $metaCards,
            'tags' => array_slice($cleanTags, 0, 10),
            'sections' => $sections,
            'footer_note' => 'Document SOP géré dans la Base de connaissances DemoBox.',
        ];

        $html = PdfText::injectVisualRendererScript(GuidePages::template('sop', ['doc' => $doc]));

        try {
            return $this->browser->renderPdf([
                'html' => $html,
                'accent' => $accent,
                'format' => 'A4',
                'landscape' => false,
                'prefer_css_page_size' => true,
                'display_header_footer' => false,
            ]);
        } catch (Throwable) {
            // Resilient fallback: upgraded pure-PHP GuidePdf with decoded entities & preserved newlines
            $fallbackSteps = [];
            foreach ($sections as $sec) {
                $fallbackSteps[] = [
                    'title' => $sec['heading'],
                    'comment' => $sec['plain'],
                    'image' => null,
                ];
            }
            $introParts = array_map(static fn(array $c): string => $c['label'] . ' : ' . $c['value'], $metaCards);
            $intro = implode('  ·  ', $introParts);
            if ($objective !== '') {
                $intro = ($intro !== '' ? $intro . "\n\n" : '') . $objective;
            }

            return $this->fallback->render(
                $cleanTitle . ' (' . $doc['version_label'] . ')',
                $company,
                $intro,
                $fallbackSteps,
                $doc['footer_note'],
                $this->logos->jpeg($workspace),
                $date,
            );
        }
    }

    /**
     * Renders a presentation, one slide a page (16:9), as the editor shows it (`resources/guide/deck.php`). Without
     * Chromium there is nothing to print: the text of the slides alone is not the presentation.
     *
     * @param string $deck The text of the presentation and its design, as the editor holds them
     * @param callable(string): ?string $imageResolver
     */
    public function renderSlides(string $title, string $deck, callable $imageResolver): string
    {
        $images = [];
        preg_match_all('#/api/workspaces/[^/"\s\\\\]+/knowledge/(?:captures/[a-z0-9_-]+\.png|(?:items/)?[0-9a-f-]{36}/file)#i', str_replace('\\/', '/', $deck), $found);
        foreach (array_unique($found[0]) as $path) {
            $image = $imageResolver($path);
            if ($image !== null) {
                $images[$path] = self::slideImage($image);
            }
        }

        try {
            $script = @file_get_contents(dirname(__DIR__, 4) . '/public/assets/slides-pdf-bundle.iife.js');
            if ($script === false) {
                throw new RuntimeException('slides-pdf-bundle.iife.js is missing: npm run build makes it.');
            }

            return $this->browser->renderPdf([
                'html' => GuidePages::template('deck', ['doc' => [
                    'title' => $title,
                    'data' => json_encode(['deck' => $deck, 'images' => (object) $images], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                    'script' => str_replace('</script', '<\/script', $script),
                ]]),
                'prefer_css_page_size' => true,
                'display_header_footer' => false,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Le PDF de la présentation est momentanément indisponible. Réessayez dans un instant.', 0, $e);
        }
    }

    /** A picture no larger than a slide needs: the renderer takes 25 MB for the whole presentation. */
    private static function slideImage(string $dataUri): string
    {
        $bytes = base64_decode((string) substr($dataUri, (int) strpos($dataUri, ',') + 1), true);
        $size = $bytes === false || strlen($bytes) < 400_000 ? false : @getimagesizefromstring($bytes);
        // A picture of more pixels would not fit in memory once opened.
        if ($bytes === false || $size === false || $size[0] * $size[1] > 40_000_000) {
            return $dataUri;
        }
        $source = @imagecreatefromstring($bytes);
        $image = $source === false || $size[0] <= 1600 ? $source : imagescale($source, 1600);
        if ($image === false) {
            return $dataUri;
        }
        imagesavealpha($image, true);
        ob_start();
        $done = imagewebp($image, null, 85);
        $small = (string) ob_get_clean();

        return $done && $small !== '' && strlen($small) < strlen($bytes) ? 'data:image/webp;base64,' . base64_encode($small) : $dataUri;
    }

    /**
     * Renders a step-by-step software guide using Chromium HTML→PDF (`resources/guide/guide.php`),
     * falling back cleanly to `GuidePdf` if Chromium is unavailable.
     *
     * @param array<string,mixed> $doc GuidePages::document() payload (with data-URI images)
     * @param list<array{title:string,comment:string,image:?string}> $fallbackSteps
     */
    public function renderGuide(
        array $doc,
        array $fallbackSteps,
        ?string $fallbackLogoJpeg,
    ): string {
        $accent = (string) ($doc['theme']['accent'] ?? self::DEFAULT_ACCENT);
        $title = PdfText::cleanPlain((string) ($doc['title'] ?? 'Guide'));
        $company = PdfText::cleanPlain((string) ($doc['company'] ?? 'DemoBox'));
        $html = PdfText::injectVisualRendererScript(GuidePages::template('guide', ['doc' => $doc]));

        try {
            return $this->browser->renderPdf([
                'html' => $html,
                'accent' => $accent,
                'format' => 'A4',
                'landscape' => false,
                'prefer_css_page_size' => true,
                'display_header_footer' => false,
            ]);
        } catch (Throwable) {
            return $this->fallback->render(
                $title,
                $company,
                PdfText::cleanPlain((string) ($doc['introduction'] ?? '')),
                $fallbackSteps,
                PdfText::cleanPlain((string) ($doc['conclusion'] ?? '')),
                $fallbackLogoJpeg,
                (string) ($doc['date'] ?? (new DateTimeImmutable())->format('d/m/Y')),
            );
        }
    }

    /**
     * Lot 14, PR 14.2: Renders a workspace Compliance Audit Dossier PDF (`resources/guide/audit-dossier.php`)
     * via Chromium HTML→PDF with Brand Kit accent & logo, falling back cleanly to `GuidePdf` if Chromium is unavailable.
     *
     * @param array<string,mixed> $auditData Payload from `AuditDossier::collect()`
     */
    public function renderAuditDossier(WorkspaceEntity $workspace, array $auditData): string
    {
        $accent = $this->resolveAccent($workspace);
        $company = PdfText::cleanPlain($workspace->getName()->value) ?: 'DemoBox';
        $logoUri = $this->logoDataUri($workspace);

        $doc = $auditData + [
            'accent' => $accent,
            'company' => $company,
            'logo_uri' => $logoUri,
        ];
        $html = GuidePages::template('audit-dossier', ['doc' => $doc]);

        try {
            return $this->browser->renderPdf([
                'html' => $html,
                'accent' => $accent,
                'format' => 'A4',
                'landscape' => false,
                'prefer_css_page_size' => true,
                'display_header_footer' => false,
            ]);
        } catch (Throwable) {
            $summary = is_array($auditData['summary'] ?? null) ? $auditData['summary'] : [];
            $intro = sprintf(
                "Formations auditées : %d · Attestations valides : %d · Recertifications Delta terminées : %d · Revues échues : %d.",
                (int) ($summary['courses_count'] ?? 0),
                (int) ($summary['certificates_valid'] ?? 0),
                (int) ($summary['deltas_completed'] ?? 0),
                (int) ($summary['reviews_overdue'] ?? 0),
            );
            $steps = [];
            foreach (is_array($auditData['courses'] ?? null) ? $auditData['courses'] : [] as $c) {
                $statusFr = match ((string) ($c['approval_status'] ?? 'none')) {
                    'approved' => 'Approuvée',
                    'pending' => 'En attente',
                    'rejected' => 'Rejetée',
                    default => 'Aucune',
                };
                $steps[] = [
                    'title' => PdfText::cleanPlain((string) ($c['title'] ?? 'Formation')) . ' (' . (string) ($c['version_label'] ?? 'v1.0') . ')',
                    'comment' => sprintf(
                        'Approbation : %s · Inscrits : %d · Terminés : %d · Attestations : %d',
                        $statusFr,
                        (int) ($c['enrolled'] ?? 0),
                        (int) ($c['completed'] ?? 0),
                        (int) ($c['certificates'] ?? 0),
                    ),
                    'image' => null,
                ];
            }

            return $this->fallback->render(
                "Dossier d'audit conformité",
                $company,
                $intro,
                $steps,
                'Document confidentiel — ' . $company,
                $this->logos->jpeg($workspace),
                (new DateTimeImmutable())->format('d/m/Y'),
            );
        }
    }

    /**
     * Splits raw Markdown into clean numbered sections (`##` headings), decoding entities and converting
     * every section's body to editorial HTML (with GFM tables, checklists, images, and Mermaid blocks).
     *
     * @param ?callable(string): ?string $imageResolver
     * @return list<array{number: int, id: string, heading: string, html: string, plain: string}>
     */
    private function parseMarkdownSections(string $markdown, string $fallbackTitle, ?callable $imageResolver): array
    {
        $stripped = preg_replace('/\n?<!--\s*slides-deck:v1\s*\n[\s\S]*?(?:\n-->|$)\s*/u', "\n", $markdown) ?? $markdown;
        $clean = str_replace(["\r\n", "\r"], "\n", PdfText::decodeEntities($stripped));
        $lines = explode("\n", trim($clean));
        $rawSections = [];
        $currentHeading = '';
        $buffer = [];
        $inFence = false;

        foreach ($lines as $line) {
            if (preg_match('/^\s*```/', $line) === 1) {
                $inFence = !$inFence;
                $buffer[] = $line;
                continue;
            }
            if (!$inFence && preg_match('/^\s*#{1,2}\s+(.+?)\s*#*$/', $line, $m) === 1) {
                if ($currentHeading !== '' || trim(implode("\n", $buffer)) !== '') {
                    $rawSections[] = [
                        'heading' => $currentHeading !== '' ? $currentHeading : 'Présentation',
                        'body' => trim(implode("\n", $buffer)),
                    ];
                }
                $currentHeading = PdfText::frenchTypography(PdfText::cleanPlain(str_replace(['**', '__', '`'], '', $m[1])));
                $buffer = [];
                continue;
            }
            $buffer[] = $line;
        }

        if ($currentHeading !== '' || trim(implode("\n", $buffer)) !== '') {
            $rawSections[] = [
                'heading' => $currentHeading !== '' ? $currentHeading : $fallbackTitle,
                'body' => trim(implode("\n", $buffer)),
            ];
        }

        if ($rawSections === []) {
            $rawSections[] = ['heading' => $fallbackTitle, 'body' => ''];
        }

        $sections = [];
        foreach ($rawSections as $idx => $sec) {
            $num = $idx + 1;
            $bodyMd = $sec['body'];

            $sections[] = [
                'number' => $num,
                'id' => 'sec-' . $num,
                'heading' => $sec['heading'],
                'html' => PdfText::markdownToEditorialHtml($bodyMd, $imageResolver),
                'plain' => PdfText::markdownToPlain($bodyMd),
            ];
        }

        return $sections;
    }

    private static function isTooLight(string $hex): bool
    {
        $rgb = sscanf($hex, '#%02x%02x%02x');
        if (!is_array($rgb) || in_array(null, $rgb, true)) {
            return false;
        }
        $luma = (0.299 * (int) $rgb[0] + 0.587 * (int) $rgb[1] + 0.114 * (int) $rgb[2]) / 255.0;

        return $luma > 0.78;
    }
}
