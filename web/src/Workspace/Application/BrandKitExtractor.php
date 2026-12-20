<?php

declare(strict_types=1);

namespace Workspace\Application;

use Ai\Application\LlmGateway;
use Assistant\Infrastructure\FileTexts;
use DateTimeImmutable;
use Psr\Http\Message\RequestFactoryInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Normalizes, extracts (from a website URL or a PDF/DOCX/text brand guidelines document),
 * merges, and serializes a workspace's Brand Kit for both the Creator UI and AI prompts.
 */
final class BrandKitExtractor
{
    private const MAX_HTML_BYTES = 800_000;
    private const MAX_CSS_BYTES = 250_000;
    private const COLOR_ROLES = ['primary', 'secondary', 'accent', 'background', 'surface', 'text'];
    private const FONT_ROLES = ['heading', 'body', 'mono'];
    private const ASSET_GROUPS = ['photography', 'backgrounds', 'illustrations', 'product'];

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private FileTexts $fileTexts,
        private LlmGateway $llm,
    ) {
    }

    /**
     * Returns a complete, safely typed Brand Kit payload for a workspace.
     *
     * @param array<string,mixed>|null $raw
     * @return array<string,mixed>
     */
    public static function normalize(?array $raw, WorkspaceEntity $workspace): array
    {
        $raw ??= [];
        $sourcesRaw = is_array($raw['sources'] ?? null) ? $raw['sources'] : [];
        $links = [];
        foreach (is_array($sourcesRaw['links'] ?? null) ? $sourcesRaw['links'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $links[] = [
                'id' => self::cleanId($item['id'] ?? null),
                'name' => mb_substr(trim((string) ($item['name'] ?? self::hostLabel($url))), 0, 120),
                'url' => mb_substr($url, 0, 500),
                'added_at' => is_string($item['added_at'] ?? null) ? $item['added_at'] : null,
            ];
        }

        $files = [];
        foreach (is_array($sourcesRaw['files'] ?? null) ? $sourcesRaw['files'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $files[] = [
                'id' => self::cleanId($item['id'] ?? null),
                'name' => mb_substr($name, 0, 200),
                'size' => max(0, (int) ($item['size'] ?? 0)),
                'added_at' => is_string($item['added_at'] ?? null) ? $item['added_at'] : null,
            ];
        }

        $logos = [];
        foreach (is_array($raw['logos'] ?? null) ? $raw['logos'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $logos[] = [
                'id' => self::cleanId($item['id'] ?? null),
                'name' => mb_substr(trim((string) ($item['name'] ?? 'Logo')), 0, 120),
                'url' => mb_substr($url, 0, 1000),
                'variant' => mb_substr(trim((string) ($item['variant'] ?? 'primary')), 0, 32),
            ];
        }
        if ($logos === [] && $workspace->getLogoKey() !== null) {
            $logos[] = [
                'id' => 'workspace-logo',
                'name' => $workspace->getName()->value,
                'url' => '/api/workspaces/' . (string) $workspace->getId() . '/logo',
                'variant' => 'primary',
            ];
        }

        $colors = [];
        $seenHex = [];
        foreach (is_array($raw['colors'] ?? null) ? $raw['colors'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $hex = self::normalizeHex((string) ($item['hex'] ?? ''));
            if ($hex === null || isset($seenHex[$hex])) {
                continue;
            }
            $seenHex[$hex] = true;
            $role = strtolower(trim((string) ($item['role'] ?? 'accent')));
            if (!in_array($role, self::COLOR_ROLES, true)) {
                $role = 'accent';
            }
            $colors[] = [
                'id' => self::cleanId($item['id'] ?? null),
                'name' => mb_substr(trim((string) ($item['name'] ?? strtoupper($hex))), 0, 80),
                'hex' => $hex,
                'role' => $role,
            ];
        }

        $fonts = [];
        $seenFonts = [];
        foreach (is_array($raw['fonts'] ?? null) ? $raw['fonts'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $family = trim((string) ($item['family'] ?? $item['name'] ?? ''));
            if ($family === '') {
                continue;
            }
            $role = strtolower(trim((string) ($item['role'] ?? 'body')));
            if (!in_array($role, self::FONT_ROLES, true)) {
                $role = 'body';
            }
            $k = strtolower($family) . ':' . $role;
            if (isset($seenFonts[$k])) {
                continue;
            }
            $seenFonts[$k] = true;
            $fonts[] = [
                'id' => self::cleanId($item['id'] ?? null),
                'name' => mb_substr(trim((string) ($item['name'] ?? $family)), 0, 80),
                'family' => mb_substr($family, 0, 120),
                'role' => $role,
            ];
        }

        $assetsRaw = is_array($raw['assets'] ?? null) ? $raw['assets'] : [];
        $assets = [];
        foreach (self::ASSET_GROUPS as $group) {
            $list = [];
            foreach (is_array($assetsRaw[$group] ?? null) ? $assetsRaw[$group] : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $url = trim((string) ($item['url'] ?? ''));
                if ($url === '') {
                    continue;
                }
                $list[] = [
                    'id' => self::cleanId($item['id'] ?? null),
                    'name' => mb_substr(trim((string) ($item['name'] ?? 'Visuel')), 0, 120),
                    'url' => mb_substr($url, 0, 1000),
                ];
            }
            $assets[$group] = array_slice($list, 0, 24);
        }

        $msgRaw = is_array($raw['messaging'] ?? null) ? $raw['messaging'] : [];
        $tones = [];
        foreach (is_array($msgRaw['tones'] ?? null) ? $msgRaw['tones'] : [] as $tone) {
            $t = mb_substr(trim((string) $tone), 0, 48);
            if ($t !== '' && !in_array($t, $tones, true)) {
                $tones[] = $t;
            }
        }
        $pronunciations = [];
        foreach (is_array($msgRaw['pronunciations'] ?? null) ? $msgRaw['pronunciations'] : [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $term = mb_substr(trim((string) ($p['term'] ?? '')), 0, 80);
            $phonetic = mb_substr(trim((string) ($p['phonetic'] ?? '')), 0, 120);
            if ($term !== '' && $phonetic !== '') {
                $pronunciations[] = ['term' => $term, 'phonetic' => $phonetic];
            }
        }

        $customElements = [];
        foreach (is_array($raw['custom_elements'] ?? null) ? $raw['custom_elements'] : [] as $el) {
            if (!is_array($el)) {
                continue;
            }
            $label = mb_substr(trim((string) ($el['label'] ?? '')), 0, 100);
            $value = mb_substr(trim((string) ($el['value'] ?? '')), 0, 1000);
            if ($label !== '' || $value !== '') {
                $customElements[] = [
                    'id' => self::cleanId($el['id'] ?? null),
                    'label' => $label !== '' ? $label : 'Règle',
                    'value' => $value,
                ];
            }
        }

        return [
            'sources' => [
                'links' => array_slice($links, 0, 20),
                'files' => array_slice($files, 0, 20),
            ],
            'logos' => array_slice($logos, 0, 12),
            'colors' => array_slice($colors, 0, 16),
            'fonts' => array_slice($fonts, 0, 8),
            'assets' => $assets,
            'messaging' => [
                'summary' => mb_substr(trim((string) ($msgRaw['summary'] ?? '')), 0, 1200),
                'voice' => mb_substr(trim((string) ($msgRaw['voice'] ?? '')), 0, 2000),
                'audience' => mb_substr(trim((string) ($msgRaw['audience'] ?? '')), 0, 600),
                'tones' => array_slice($tones, 0, 12),
                'pronunciations' => array_slice($pronunciations, 0, 20),
            ],
            'custom_elements' => array_slice($customElements, 0, 20),
            'updated_at' => is_string($raw['updated_at'] ?? null) ? $raw['updated_at'] : null,
        ];
    }

    /**
     * Extracts brand identity (colors, fonts, logos, imagery, voice & tones) from a website URL
     * and merges it into the workspace's Brand Kit.
     *
     * @return array<string,mixed>
     */
    public function extractFromWebsite(WorkspaceEntity $workspace, string $rawUrl, bool $preview = false): array
    {
        $url = self::normalizeUrl($rawUrl);
        if ($url === null) {
            throw new RuntimeException('Indiquez une adresse web valide (ex. https://votre-site.com).');
        }

        $html = $this->fetchText($url, self::MAX_HTML_BYTES);
        if ($html === '') {
            throw new RuntimeException('Impossible de lire le contenu de ce site web.');
        }

        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) === 1) {
            $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $metaDesc = '';
        if (
            preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']/is', $html, $m) === 1
            || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']description["\']/is', $html, $m) === 1
        ) {
            $metaDesc = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        // Gather inline CSS + up to 2 external stylesheets for colors and fonts.
        $cssCorpus = '';
        if (preg_match_all('/<style[^>]*>(.*?)<\/style>/is', $html, $sm)) {
            $cssCorpus .= "\n" . implode("\n", $sm[1]);
        }
        if (preg_match_all('/<link[^>]+rel=["\'][^"\']*stylesheet[^"\']*["\'][^>]*>/is', $html, $lm)) {
            $fetchedCss = 0;
            foreach ($lm[0] as $tag) {
                if (preg_match('/href=["\']([^"\']+)["\']/i', $tag, $hm) !== 1) {
                    continue;
                }
                $href = self::resolveUrl($url, html_entity_decode($hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($href === null) {
                    continue;
                }
                if (str_contains($href, 'fonts.googleapis.com') && preg_match_all('/family=([A-Za-z0-9+_-]+)/', $href, $gf)) {
                    foreach ($gf[1] as $fam) {
                        $cssCorpus .= "\nfont-family: \"" . str_replace('+', ' ', $fam) . "\";";
                    }
                    continue;
                }
                if ($fetchedCss < 2) {
                    $fetchedCss++;
                    try {
                        $cssCorpus .= "\n" . $this->fetchText($href, self::MAX_CSS_BYTES);
                    } catch (Throwable) {
                        // Best-effort stylesheet fetch.
                    }
                }
            }
        }

        $detectedColors = self::extractHexColors($cssCorpus . "\n" . $html);
        $detectedFonts = self::extractFonts($cssCorpus . "\n" . $html);
        $detectedLogos = self::extractLogos($html, $url, self::hostLabel($url));
        $detectedImages = self::extractImages($html, $url);
        $visibleText = self::extractVisibleText($html);

        $synthesized = $this->synthesizeWithLlm($workspace, [
            'source_type' => 'website',
            'source_name' => self::hostLabel($url),
            'title' => $title,
            'meta_description' => $metaDesc,
            'detected_colors' => array_slice($detectedColors, 0, 12),
            'detected_fonts' => array_slice($detectedFonts, 0, 8),
            'text_excerpt' => mb_substr($visibleText, 0, 5500),
        ]);

        $now = (new DateTimeImmutable())->format(DATE_ATOM);
        $extracted = [
            'sources' => [
                'links' => [[
                    'id' => Uuid::uuid7()->toString(),
                    'name' => self::hostLabel($url),
                    'url' => $url,
                    'added_at' => $now,
                ]],
                'files' => [],
            ],
            'logos' => $detectedLogos,
            'colors' => $synthesized['colors'] !== [] ? $synthesized['colors'] : self::fallbackColors($detectedColors),
            'fonts' => $synthesized['fonts'] !== [] ? $synthesized['fonts'] : self::fallbackFonts($detectedFonts),
            'assets' => [
                'photography' => array_slice($detectedImages, 0, 8),
                'backgrounds' => [],
                'illustrations' => [],
                'product' => [],
            ],
            'messaging' => [
                'summary' => $synthesized['summary'] !== '' ? $synthesized['summary'] : ($metaDesc !== '' ? $metaDesc : $title),
                'voice' => $synthesized['voice'],
                'audience' => $synthesized['audience'],
                'tones' => $synthesized['tones'],
                'pronunciations' => $synthesized['pronunciations'],
            ],
            'custom_elements' => $synthesized['custom_elements'],
        ];

        return $this->mergeIntoWorkspace($workspace, $extracted, $preview);
    }

    /**
     * Extracts brand identity from an uploaded PDF, DOCX, Markdown, or text brand guidelines file.
     *
     * @return array<string,mixed>
     */
    public function extractFromDocument(WorkspaceEntity $workspace, string $filename, string $bytes, bool $preview = false): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $text = '';
        $tmp = tempnam(sys_get_temp_dir(), 'brandkit_');
        if ($tmp === false) {
            throw new RuntimeException('Impossible de créer un fichier temporaire.');
        }

        try {
            file_put_contents($tmp, $bytes);
            if ($ext === 'pdf') {
                $pages = $this->fileTexts->pdf($tmp);
                $text = implode("\n\n", array_map(static fn(array $p): string => $p['text'], $pages));
            } elseif ($ext === 'docx') {
                $pages = $this->fileTexts->docx($tmp);
                $text = implode("\n\n", array_map(static fn(array $p): string => $p['text'], $pages));
            } else {
                $text = trim($bytes);
            }
        } finally {
            @unlink($tmp);
        }

        if (trim($text) === '') {
            throw new RuntimeException('Aucun texte exploitable n\'a pu être extrait de ce document (vérifiez que le PDF contient bien du texte sélectionnable).');
        }

        $detectedColors = self::extractHexColors($text);
        $detectedFonts = self::extractFonts($text);

        $synthesized = $this->synthesizeWithLlm($workspace, [
            'source_type' => 'brand_guidelines_document',
            'source_name' => $filename,
            'title' => pathinfo($filename, PATHINFO_FILENAME),
            'meta_description' => '',
            'detected_colors' => array_slice($detectedColors, 0, 14),
            'detected_fonts' => array_slice($detectedFonts, 0, 8),
            'text_excerpt' => mb_substr($text, 0, 12000),
        ]);

        $fallbackMsg = self::fallbackMessaging($text);
        $now = (new DateTimeImmutable())->format(DATE_ATOM);
        $extracted = [
            'sources' => [
                'links' => [],
                'files' => [[
                    'id' => Uuid::uuid7()->toString(),
                    'name' => $filename,
                    'size' => strlen($bytes),
                    'added_at' => $now,
                ]],
            ],
            'logos' => [],
            'colors' => $synthesized['colors'] !== [] ? $synthesized['colors'] : self::fallbackColors($detectedColors),
            'fonts' => $synthesized['fonts'] !== [] ? $synthesized['fonts'] : self::fallbackFonts($detectedFonts),
            'assets' => [
                'photography' => [],
                'backgrounds' => [],
                'illustrations' => [],
                'product' => [],
            ],
            'messaging' => [
                'summary' => $synthesized['summary'] !== '' ? $synthesized['summary'] : $fallbackMsg['summary'],
                'voice' => $synthesized['voice'] !== '' ? $synthesized['voice'] : $fallbackMsg['voice'],
                'audience' => $synthesized['audience'] !== '' ? $synthesized['audience'] : $fallbackMsg['audience'],
                'tones' => $synthesized['tones'] !== [] ? $synthesized['tones'] : $fallbackMsg['tones'],
                'pronunciations' => $synthesized['pronunciations'] !== []
                    ? $synthesized['pronunciations']
                    : $fallbackMsg['pronunciations'],
            ],
            'custom_elements' => $synthesized['custom_elements'],
        ];

        return $this->mergeIntoWorkspace($workspace, $extracted, $preview);
    }

    /**
     * Compact XML block injected into Creator Chat / Video Studio system prompts so all generated
     * videos, decks, SOPs, and courses follow the workspace's exact Brand Kit automatically.
     */
    public static function promptSummary(WorkspaceEntity $workspace): string
    {
        $raw = $workspace->getBrandKit();
        if (!is_array($raw) || $raw === []) {
            return '';
        }
        $kit = self::normalize($raw, $workspace);

        $lines = [];
        if ($kit['colors'] !== []) {
            $swatches = array_map(
                static fn(array $c): string => sprintf('%s %s (%s)', (string) $c['name'], (string) $c['hex'], (string) $c['role']),
                array_slice($kit['colors'], 0, 8),
            );
            $lines[] = 'Palette de marque : ' . implode(', ', $swatches);
        }
        if ($kit['fonts'] !== []) {
            $fonts = array_map(
                static fn(array $f): string => sprintf('%s (%s)', (string) $f['family'], (string) $f['role']),
                array_slice($kit['fonts'], 0, 4),
            );
            $lines[] = 'Typographies : ' . implode(', ', $fonts);
        }
        if ($kit['messaging']['summary'] !== '') {
            $lines[] = 'Positionnement : ' . $kit['messaging']['summary'];
        }
        if ($kit['messaging']['voice'] !== '') {
            $lines[] = 'Voix de marque : ' . $kit['messaging']['voice'];
        }
        if ($kit['messaging']['audience'] !== '') {
            $lines[] = 'Audience cible : ' . $kit['messaging']['audience'];
        }
        if ($kit['messaging']['tones'] !== []) {
            $lines[] = 'Tons : ' . implode(', ', $kit['messaging']['tones']);
        }
        if ($kit['messaging']['pronunciations'] !== []) {
            $prons = array_map(
                static fn(array $p): string => sprintf('%s → "%s"', (string) $p['term'], (string) $p['phonetic']),
                array_slice($kit['messaging']['pronunciations'], 0, 8),
            );
            $lines[] = 'Prononciations voix off : ' . implode(' ; ', $prons);
        }
        if ($kit['logos'] !== []) {
            $lines[] = 'Logo principal disponible : ' . (string) $kit['logos'][0]['url'];
        }
        if ($kit['custom_elements'] !== []) {
            $rules = array_map(
                static fn(array $r): string => sprintf('- %s : %s', (string) $r['label'], (string) $r['value']),
                array_slice($kit['custom_elements'], 0, 8),
            );
            $lines[] = "Règles de marque personnalisées :\n" . implode("\n", $rules);
        }

        if ($lines === []) {
            return '';
        }

        return "\n\n<brand_kit entreprise=\"" . str_replace('"', "'", $workspace->getName()->value) . "\">\n"
            . "Respecte strictement cette identité de marque (couleurs, typographies, voix, tons, prononciations) dans toutes les vidéos, diapositives, scripts, SOP et formations que tu crées :\n"
            . implode("\n", $lines)
            . "\n</brand_kit>";
    }

    /**
     * Merges extracted elements into the workspace's existing Brand Kit without wiping manual entries.
     *
     * @param array<string,mixed> $extracted
     * @return array<string,mixed>
     */
    private function mergeIntoWorkspace(WorkspaceEntity $workspace, array $extracted, bool $preview): array
    {
        $current = self::normalize($workspace->getBrandKit(), $workspace);

        // Sources (prepend new, dedupe by URL or file name)
        $links = $extracted['sources']['links'] ?? [];
        foreach ($current['sources']['links'] as $existing) {
            if (!array_filter($links, static fn(array $l): bool => strtolower((string) $l['url']) === strtolower((string) $existing['url']))) {
                $links[] = $existing;
            }
        }
        $files = $extracted['sources']['files'] ?? [];
        foreach ($current['sources']['files'] as $existing) {
            if (!array_filter($files, static fn(array $f): bool => strtolower((string) $f['name']) === strtolower((string) $existing['name']))) {
                $files[] = $existing;
            }
        }

        // Logos
        $logos = $current['logos'];
        foreach ($extracted['logos'] ?? [] as $logo) {
            if (!array_filter($logos, static fn(array $l): bool => $l['url'] === $logo['url'])) {
                $logos[] = $logo;
            }
        }

        // Colors (new extracted first if current empty, else append unique hexes)
        $colors = $current['colors'] === [] ? ($extracted['colors'] ?? []) : $current['colors'];
        foreach ($extracted['colors'] ?? [] as $color) {
            if (!array_filter($colors, static fn(array $c): bool => strtolower((string) $c['hex']) === strtolower((string) $color['hex']))) {
                $colors[] = $color;
            }
        }

        // Fonts
        $fonts = $current['fonts'] === [] ? ($extracted['fonts'] ?? []) : $current['fonts'];
        foreach ($extracted['fonts'] ?? [] as $font) {
            if (!array_filter($fonts, static fn(array $f): bool => strtolower((string) $f['family']) === strtolower((string) $font['family']) && $f['role'] === $font['role'])) {
                $fonts[] = $font;
            }
        }

        // Assets
        $assets = $current['assets'];
        foreach (self::ASSET_GROUPS as $group) {
            foreach ($extracted['assets'][$group] ?? [] as $img) {
                if (!array_filter($assets[$group], static fn(array $i): bool => $i['url'] === $img['url'])) {
                    $assets[$group][] = $img;
                }
            }
        }

        // Messaging (prefer newly extracted non-empty values when existing is empty, merge tones)
        $tones = $current['messaging']['tones'];
        foreach ($extracted['messaging']['tones'] ?? [] as $tone) {
            if (!in_array($tone, $tones, true)) {
                $tones[] = $tone;
            }
        }
        $prons = $current['messaging']['pronunciations'];
        foreach ($extracted['messaging']['pronunciations'] ?? [] as $p) {
            if (!array_filter($prons, static fn(array $x): bool => strtolower((string) $x['term']) === strtolower((string) $p['term']))) {
                $prons[] = $p;
            }
        }

        $custom = $current['custom_elements'];
        foreach ($extracted['custom_elements'] ?? [] as $el) {
            if (!array_filter($custom, static fn(array $x): bool => strtolower((string) $x['label']) === strtolower((string) $el['label']))) {
                $custom[] = $el;
            }
        }

        $merged = self::normalize([
            'sources' => ['links' => $links, 'files' => $files],
            'logos' => $logos,
            'colors' => $colors,
            'fonts' => $fonts,
            'assets' => $assets,
            'messaging' => [
                'summary' => $extracted['messaging']['summary'] !== '' ? $extracted['messaging']['summary'] : $current['messaging']['summary'],
                'voice' => $extracted['messaging']['voice'] !== '' ? $extracted['messaging']['voice'] : $current['messaging']['voice'],
                'audience' => $extracted['messaging']['audience'] !== '' ? $extracted['messaging']['audience'] : $current['messaging']['audience'],
                'tones' => $tones,
                'pronunciations' => $prons,
            ],
            'custom_elements' => $custom,
            'updated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
        ], $workspace);

        if (!$preview) {
            $workspace->setBrandKit($merged);
        }

        return $merged;
    }

    /**
     * Synthesizes structured Brand Kit JSON via the fast LLM role, with silent fallback if unconfigured.
     *
     * @param array<string,mixed> $evidence
     * @return array{
     *   colors: list<array{id:string,name:string,hex:string,role:string}>,
     *   fonts: list<array{id:string,name:string,family:string,role:string}>,
     *   summary: string,
     *   voice: string,
     *   audience: string,
     *   tones: list<string>,
     *   pronunciations: list<array{term:string,phonetic:string}>,
     *   custom_elements: list<array{id:string,label:string,value:string}>
     * }
     */
    private function synthesizeWithLlm(WorkspaceEntity $workspace, array $evidence): array
    {
        $empty = [
            'colors' => [],
            'fonts' => [],
            'summary' => '',
            'voice' => '',
            'audience' => '',
            'tones' => [],
            'pronunciations' => [],
            'custom_elements' => [],
        ];

        $prompt = "Tu es un directeur artistique et stratège de marque senior. Analyse les éléments extraits ci-dessous et retourne UNIQUEMENT un objet JSON valide (sans markdown, sans bloc ```json) décrivant le Brand Kit en français :\n"
            . "{\n"
            . "  \"colors\": [{\"name\": \"Nom français court\", \"hex\": \"#RRGGBB\", \"role\": \"primary|secondary|accent|background|surface|text\"}],\n"
            . "  \"fonts\": [{\"name\": \"Titres / Corps / Code\", \"family\": \"Nom exact de la police\", \"role\": \"heading|body|mono\"}],\n"
            . "  \"summary\": \"Résumé concis en 1-2 phrases du positionnement de la marque\",\n"
            . "  \"voice\": \"Description claire en 2-3 phrases de la voix éditoriale et du style d'écriture\",\n"
            . "  \"audience\": \"Audience cible principale en 1 phrase\",\n"
            . "  \"tones\": [\"3 à 6 adjectifs de ton courts en français\"],\n"
            . "  \"pronunciations\": [{\"term\": \"Nom de marque ou acronyme\", \"phonetic\": \"prononciation naturelle\"}],\n"
            . "  \"custom_elements\": [{\"label\": \"Règle ou promesse clé\", \"value\": \"Détail concret issu de la source\"}]\n"
            . "}\n\n"
            . "Contraintes :\n"
            . "- Pour `colors`, choisis 3 à 6 couleurs cohérentes vraiment présentes dans la source (privilégie les hex détectés).\n"
            . "- Pour `fonts`, extrais les vraies polices mentionnées ou détectées (jusqu'à 3).\n"
            . "- N'invente jamais de fausses promesses absentes de la source.\n\n"
            . "Données extraites :\n"
            . json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        try {
            $res = $this->llm->complete(
                [['role' => 'user', 'content' => $prompt]],
                [
                    'workspace' => $workspace,
                    'role' => LlmGateway::ROLE_FAST,
                    'max_tokens' => 1500,
                    'temperature' => 0.2,
                ],
            );
            $raw = trim($res['text']);
            if (preg_match('/\{[\s\S]*\}/', $raw, $m) !== 1) {
                return $empty;
            }
            $decoded = json_decode($m[0], true);
            if (!is_array($decoded)) {
                return $empty;
            }

            $colors = [];
            foreach (is_array($decoded['colors'] ?? null) ? $decoded['colors'] : [] as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $hex = self::normalizeHex((string) ($c['hex'] ?? ''));
                if ($hex === null) {
                    continue;
                }
                $role = strtolower(trim((string) ($c['role'] ?? 'accent')));
                $colors[] = [
                    'id' => Uuid::uuid7()->toString(),
                    'name' => mb_substr(trim((string) ($c['name'] ?? strtoupper($hex))), 0, 80),
                    'hex' => $hex,
                    'role' => in_array($role, self::COLOR_ROLES, true) ? $role : 'accent',
                ];
            }

            $fonts = [];
            foreach (is_array($decoded['fonts'] ?? null) ? $decoded['fonts'] : [] as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $fam = trim((string) ($f['family'] ?? ''));
                if ($fam === '') {
                    continue;
                }
                $role = strtolower(trim((string) ($f['role'] ?? 'body')));
                $fonts[] = [
                    'id' => Uuid::uuid7()->toString(),
                    'name' => mb_substr(trim((string) ($f['name'] ?? $fam)), 0, 80),
                    'family' => mb_substr($fam, 0, 120),
                    'role' => in_array($role, self::FONT_ROLES, true) ? $role : 'body',
                ];
            }

            $tones = [];
            foreach (is_array($decoded['tones'] ?? null) ? $decoded['tones'] : [] as $t) {
                $clean = mb_substr(trim((string) $t), 0, 48);
                if ($clean !== '') {
                    $tones[] = $clean;
                }
            }

            $prons = [];
            foreach (is_array($decoded['pronunciations'] ?? null) ? $decoded['pronunciations'] : [] as $p) {
                if (is_array($p) && trim((string) ($p['term'] ?? '')) !== '' && trim((string) ($p['phonetic'] ?? '')) !== '') {
                    $prons[] = [
                        'term' => mb_substr(trim((string) $p['term']), 0, 80),
                        'phonetic' => mb_substr(trim((string) $p['phonetic']), 0, 120),
                    ];
                }
            }

            $custom = [];
            foreach (is_array($decoded['custom_elements'] ?? null) ? $decoded['custom_elements'] : [] as $el) {
                if (is_array($el) && (trim((string) ($el['label'] ?? '')) !== '' || trim((string) ($el['value'] ?? '')) !== '')) {
                    $custom[] = [
                        'id' => Uuid::uuid7()->toString(),
                        'label' => mb_substr(trim((string) ($el['label'] ?? 'Règle')), 0, 100),
                        'value' => mb_substr(trim((string) ($el['value'] ?? '')), 0, 1000),
                    ];
                }
            }

            return [
                'colors' => $colors,
                'fonts' => $fonts,
                'summary' => mb_substr(trim((string) ($decoded['summary'] ?? '')), 0, 1200),
                'voice' => mb_substr(trim((string) ($decoded['voice'] ?? '')), 0, 2000),
                'audience' => mb_substr(trim((string) ($decoded['audience'] ?? '')), 0, 600),
                'tones' => array_slice(array_values(array_unique($tones)), 0, 8),
                'pronunciations' => array_slice($prons, 0, 12),
                'custom_elements' => array_slice($custom, 0, 10),
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    private function fetchText(string $url, int $maxBytes): string
    {
        $req = $this->requests->createRequest('GET', $url)
            ->withHeader('User-Agent', 'DemoBox-BrandKit/1.0 (+https://demobox.app)')
            ->withHeader('Accept', 'text/html,text/css,application/xhtml+xml;q=0.9,*/*;q=0.8');

        $resp = $this->http->sendRequest($req);
        if ($resp->getStatusCode() >= 400) {
            throw new RuntimeException('Le site a répondu HTTP ' . $resp->getStatusCode() . '.');
        }

        $body = $resp->getBody();
        $out = '';
        while (!$body->eof() && strlen($out) < $maxBytes) {
            $chunk = $body->read(min(16384, $maxBytes - strlen($out)));
            if ($chunk === '') {
                break;
            }
            $out .= $chunk;
        }

        return $out;
    }

    /** @return list<string> */
    private static function extractHexColors(string $corpus): array
    {
        $counts = [];
        if (preg_match_all('/#([0-9a-fA-F]{6})\b/', $corpus, $m)) {
            foreach ($m[1] as $hex) {
                $h = '#' . strtolower($hex);
                $counts[$h] = ($counts[$h] ?? 0) + 1;
            }
        }
        if (preg_match_all('/rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)/i', $corpus, $rm, PREG_SET_ORDER)) {
            foreach ($rm as $row) {
                $r = min(255, (int) $row[1]);
                $g = min(255, (int) $row[2]);
                $b = min(255, (int) $row[3]);
                $h = sprintf('#%02x%02x%02x', $r, $g, $b);
                $counts[$h] = ($counts[$h] ?? 0) + 1;
            }
        }
        arsort($counts);

        return array_keys(array_slice($counts, 0, 20, true));
    }

    /** @return list<string> */
    private static function extractFonts(string $corpus): array
    {
        $generic = [
            'sans-serif', 'serif', 'monospace', 'system-ui', '-apple-system',
            'blinkmacsystemfont', 'segoe ui', 'inherit', 'initial', 'ui-sans-serif',
            'ui-serif', 'ui-monospace', 'arial', 'helvetica', 'times new roman', 'emoji',
        ];
        $found = [];
        if (preg_match_all('/font-family\s*:\s*([^;}{"\n]+)/i', $corpus, $m)) {
            foreach ($m[1] as $raw) {
                foreach (explode(',', $raw) as $part) {
                    $name = trim($part, " \t\n\r'\"");
                    if ($name === '' || strlen($name) > 50 || str_starts_with($name, 'var(')) {
                        continue;
                    }
                    if (in_array(strtolower($name), $generic, true)) {
                        continue;
                    }
                    $found[strtolower($name)] = $name;
                }
            }
        }
        if (preg_match_all('/fonts\.googleapis\.com\/css2?\?[^"\'\s>]*family=([^&"\'\s>]+)/i', $corpus, $gm)) {
            foreach ($gm[1] as $rawFamily) {
                $clean = urldecode(explode(':', $rawFamily)[0]);
                $clean = trim(str_replace('+', ' ', $clean));
                if ($clean !== '' && strlen($clean) <= 50 && !in_array(strtolower($clean), $generic, true)) {
                    $found[strtolower($clean)] = $clean;
                }
            }
        }
        $knownFonts = [
            'Instrument Serif', 'Playfair Display', 'Plus Jakarta Sans', 'Space Grotesk',
            'DM Sans', 'Source Sans 3', 'Source Sans Pro', 'Open Sans', 'IBM Plex Sans',
            'JetBrains Mono', 'Fira Code', 'Fira Sans', 'Work Sans', 'Proxima Nova',
            'Montserrat', 'Poppins', 'Inter', 'Roboto', 'Lato', 'Manrope', 'Outfit',
            'Sora', 'Geist', 'Merriweather', 'Nunito', 'Raleway', 'Avenir', 'Futura',
            'Gotham', 'SF Pro', 'Neue Haas', 'Fraunces', 'Bricolage Grotesque',
        ];
        foreach ($knownFonts as $known) {
            if (preg_match('/\b' . preg_quote($known, '/') . '\b/i', $corpus) === 1) {
                $found[strtolower($known)] = $known;
            }
        }

        return array_values(array_slice($found, 0, 8));
    }

    /** @return list<array{id:string,name:string,url:string,variant:string}> */
    private static function extractLogos(string $html, string $baseUrl, string $hostName): array
    {
        $logos = [];
        $seen = [];
        $push = static function (?string $raw, string $label, string $variant) use (&$logos, &$seen, $baseUrl): void {
            if ($raw === null || trim($raw) === '' || str_starts_with(trim($raw), 'data:')) {
                return;
            }
            $resolved = self::resolveUrl($baseUrl, html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($resolved === null || isset($seen[$resolved])) {
                return;
            }
            $seen[$resolved] = true;
            $logos[] = [
                'id' => Uuid::uuid7()->toString(),
                'name' => $label,
                'url' => $resolved,
                'variant' => $variant,
            ];
        };

        if (preg_match_all('/<img[^>]+>/i', $html, $imgs)) {
            foreach ($imgs[0] as $tag) {
                if (preg_match('/(logo|brand|mark)/i', $tag) === 1 && preg_match('/src=["\']([^"\']+)["\']/i', $tag, $sm) === 1) {
                    $push($sm[1], $hostName . ' logo', 'primary');
                }
            }
        }
        if (preg_match_all('/<link[^>]+rel=["\'][^"\']*(?:apple-touch-icon|icon)[^"\']*["\'][^>]*>/i', $html, $links)) {
            foreach ($links[0] as $tag) {
                if (preg_match('/href=["\']([^"\']+)["\']/i', $tag, $hm) === 1) {
                    $push($hm[1], $hostName . ' icon', 'icon');
                }
            }
        }

        return array_slice($logos, 0, 4);
    }

    /** @return list<array{id:string,name:string,url:string}> */
    private static function extractImages(string $html, string $baseUrl): array
    {
        $out = [];
        $seen = [];
        $push = static function (?string $raw, string $name) use (&$out, &$seen, $baseUrl): void {
            if ($raw === null || trim($raw) === '' || str_starts_with(trim($raw), 'data:')) {
                return;
            }
            $resolved = self::resolveUrl($baseUrl, html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($resolved === null || isset($seen[$resolved])) {
                return;
            }
            if (preg_match('/(favicon|sprite|pixel|1x1|tracking|gravatar)/i', $resolved) === 1) {
                return;
            }
            $seen[$resolved] = true;
            $out[] = [
                'id' => Uuid::uuid7()->toString(),
                'name' => mb_substr($name !== '' ? $name : 'Image', 0, 100),
                'url' => $resolved,
            ];
        };

        if (
            preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/is', $html, $og) === 1
            || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/is', $html, $og) === 1
        ) {
            $push($og[1], 'Visuel principal (OG)');
        }
        if (preg_match_all('/<img[^>]+>/i', $html, $imgs)) {
            foreach ($imgs[0] as $tag) {
                if (preg_match('/src=["\']([^"\']+)["\']/i', $tag, $sm) !== 1) {
                    continue;
                }
                $alt = preg_match('/alt=["\']([^"\']*)["\']/i', $tag, $am) === 1 ? trim($am[1]) : '';
                $push($sm[1], $alt !== '' ? $alt : 'Visuel site');
                if (count($out) >= 8) {
                    break;
                }
            }
        }

        return $out;
    }

    private static function extractVisibleText(string $html): string
    {
        $clean = (string) preg_replace('#<(script|style|noscript|svg)[^>]*>.*?</\1>#is', ' ', $html);
        $clean = html_entity_decode(strip_tags($clean), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $clean));
    }

    /**
     * @param list<string> $hexes
     * @return list<array{id:string,name:string,hex:string,role:string}>
     */
    private static function fallbackColors(array $hexes): array
    {
        $roles = ['primary', 'secondary', 'accent', 'background', 'surface', 'text'];
        $out = [];
        foreach (array_slice($hexes, 0, 6) as $idx => $hex) {
            $out[] = [
                'id' => Uuid::uuid7()->toString(),
                'name' => strtoupper($hex),
                'hex' => $hex,
                'role' => $roles[$idx] ?? 'accent',
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $families
     * @return list<array{id:string,name:string,family:string,role:string}>
     */
    private static function fallbackFonts(array $families): array
    {
        $roles = ['heading', 'body', 'mono'];
        $out = [];
        foreach (array_slice($families, 0, 3) as $idx => $family) {
            $out[] = [
                'id' => Uuid::uuid7()->toString(),
                'name' => $family,
                'family' => $family,
                'role' => $roles[$idx] ?? 'body',
            ];
        }

        return $out;
    }

    /**
     * Deterministic text-based messaging extraction when LLM synthesis is unavailable.
     *
     * @return array{
     *   summary:string,
     *   voice:string,
     *   audience:string,
     *   tones:list<string>,
     *   pronunciations:list<array{id:string,term:string,phonetic:string}>
     * }
     */
    private static function fallbackMessaging(string $text): array
    {
        $summary = '';
        $voice = '';
        $audience = '';
        $tones = [];
        $pronunciations = [];

        if (preg_match('/(?:identit[eé][^:\n]*|positionnement|mission|résumé|about)\s*:\s*(.+)/iu', $text, $m) === 1) {
            $summary = mb_substr(trim($m[1]), 0, 400);
        }
        if (preg_match('/(?:voix(?:\s+de\s+marque)?|brand\s+voice)\s*:\s*(.+)/iu', $text, $m) === 1) {
            $voice = mb_substr(trim($m[1]), 0, 400);
        }
        if (preg_match('/(?:audience(?:\s+cible)?|cible|target\s+audience)\s*:\s*(.+)/iu', $text, $m) === 1) {
            $audience = mb_substr(trim($m[1]), 0, 300);
        }
        if (preg_match('/(?:tons?|tone\s+of\s+voice)\s*:\s*(.+)/iu', $text, $m) === 1) {
            foreach (preg_split('/[,;·]+/u', trim($m[1])) ?: [] as $part) {
                $t = trim(rtrim(trim($part), '.'));
                if ($t !== '' && mb_strlen($t) <= 60) {
                    $tones[] = $t;
                }
            }
            $tones = array_values(array_slice(array_unique($tones), 0, 6));
        }
        if (preg_match_all('/prononciation[^:\n]*:\s*([^\n\->→]+?)\s*(?:->|→|=)\s*([^\n]+)/iu', $text, $pm, PREG_SET_ORDER)) {
            foreach (array_slice($pm, 0, 8) as $row) {
                $term = trim($row[1]);
                $phonetic = trim($row[2]);
                if ($term !== '' && $phonetic !== '') {
                    $pronunciations[] = [
                        'id' => Uuid::uuid7()->toString(),
                        'term' => mb_substr($term, 0, 80),
                        'phonetic' => mb_substr($phonetic, 0, 120),
                    ];
                }
            }
        }

        return [
            'summary' => $summary,
            'voice' => $voice,
            'audience' => $audience,
            'tones' => $tones,
            'pronunciations' => $pronunciations,
        ];
    }

    private static function normalizeUrl(string $raw): ?string
    {
        $u = trim($raw);
        if ($u === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $u)) {
            $u = 'https://' . ltrim($u, '/');
        }
        $parts = parse_url($u);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        $host = (string) ($parts['host'] ?? '');
        if ($host === '' || !str_contains($host, '.')) {
            return null;
        }

        return $u;
    }

    private static function resolveUrl(string $base, string $relative): ?string
    {
        if (preg_match('#^https?://#i', $relative)) {
            return $relative;
        }
        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = $parts['scheme'];
        $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($relative, '//')) {
            return $scheme . ':' . $relative;
        }
        if (str_starts_with($relative, '/')) {
            return $scheme . '://' . $host . $relative;
        }

        return $scheme . '://' . $host . '/' . ltrim($relative, './');
    }

    private static function hostLabel(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return preg_replace('/^www\./i', '', $host) ?: $url;
    }

    private static function normalizeHex(string $hex): ?string
    {
        $h = strtolower(trim($hex));
        if (preg_match('/\A#[0-9a-f]{6}\z/', $h) === 1) {
            return $h;
        }
        if (preg_match('/\A#([0-9a-f])([0-9a-f])([0-9a-f])\z/', $h, $m) === 1) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }

        return null;
    }

    private static function cleanId(mixed $id): string
    {
        $s = is_string($id) ? trim($id) : '';

        return $s !== '' ? mb_substr($s, 0, 64) : Uuid::uuid7()->toString();
    }
}
