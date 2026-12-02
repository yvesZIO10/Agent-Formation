<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use DateTimeImmutable;
use Shared\Infrastructure\Pdf\PdfText;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;

/**
 * The pages of a guide in HTML and CSS (retours d'essai du 10/11), written
 * once: Chromium in the media worker prints them (PDF) or takes them (PNG),
 * and the back office shows the very same in its preview.
 * - `guide`: the A4 guide, with its cover, its contents and two steps a page;
 * - `slides`: a 16:9 deck, one step a slide;
 * - `step-N`: the capture of step N, staged, 1600×1000;
 * - `background-N`: the same, its frame empty, for the animation;
 * - `mask`: the shape of that frame, for the animation.
 */
class GuidePages
{
    /** The frame of an animation in its 1600×1000 page: 16:9, as the video. */
    public const CLIP_FRAME = ['x' => 160, 'y' => 140, 'width' => 1280, 'height' => 720];

    public function __construct(
        private MediaStore $store,
        private MediaPlayback $playback,
        private CompanyLogos $logos,
    ) {
    }

    /**
     * The HTML of a page. `$inside`: the images are read by the worker, from the inside address of the storage.
     */
    public function render(MediaAssetEntity $asset, string $page, bool $inside): string
    {
        $doc = $this->document($asset, $inside);
        $template = match (true) {
            $page === 'guide' => 'guide',
            $page === 'slides' => 'slides',
            $page === 'mask' => 'mask',
            default => 'step',
        };
        $number = (int) preg_replace('/\D/', '', $page);
        $empty = str_starts_with($page, 'background-');

        return self::template($template, ['doc' => $doc, 'number' => $number, 'empty' => $empty]);
    }

    /**
     * What every page draws from.
     *
     * @return array<string,mixed>
     */
    public function document(MediaAssetEntity $asset, bool $inside): array
    {
        $workspace = $asset->getWorkspace();
        $output = $asset->getOutput();
        $captured = $asset->getSteps() ?? [];
        $url = fn(?string $name): ?string => $name === null ? null : $this->store->getUrl($asset->prefix() . 'hls/' . $name, RenderLinks::SECONDS, inside: $inside);
        $scenario = $asset->getScenario()?->getScenario() ?? [];
        $layouts = GuideLayouts::choose(array_values(array_filter($scenario['etapes'] ?? [], 'is_array')), $captured, $asset->getPresentation()['chosen'] ?? []);
        $steps = [];
        foreach ($this->playback->chapters($asset) as $c) {
            $key = (string) $c['step'];
            $c2 = $captured[$key] ?? [];
            $steps[$c['step']] = [
                'number' => $c['step'],
                // French typography: a guillemet never ends or starts a line alone.
                'title' => PdfText::frenchTypography(PdfText::cleanPlain((string) preg_replace('/^Étape \d+ · /u', '', $c['title']))),
                'comment' => PdfText::cleanPlain((string) $c['comment']),
                'image' => $url($c2['before'] ?? ($output['guide'][$key] ?? null)),
                'before' => $url($c2['before'] ?? null),
                'after' => $url($c2['after'] ?? null),
                'point' => $c2['point'] ?? null,
                'layout' => $layouts[$key] ?? ['kind' => 'full'],
            ];
        }
        $png = $this->logos->png($workspace);
        $logoColors = $this->logos->colors($workspace);
        $theme = GuideTheme::css(GuideTheme::of($workspace), $logoColors);
        $theme['accent'] = StudioPdfRenderer::resolveBrandAccent($workspace, $logoColors);

        return [
            'title' => PdfText::frenchTypography(PdfText::cleanPlain($this->playback->tutorialTitle($asset))),
            'company' => PdfText::cleanPlain($workspace->getName()->value) ?: 'DemoBox',
            'date' => (new DateTimeImmutable())->format('d/m/Y'),
            'logo' => $png === null ? null : 'data:image/png;base64,' . base64_encode($png),
            'introduction' => PdfText::cleanPlain(Narrations::said($asset, 'introduction', (string) ($scenario['introduction'] ?? ''))),
            'conclusion' => PdfText::cleanPlain(Narrations::said($asset, 'conclusion', (string) ($scenario['conclusion'] ?? ''))),
            'theme' => $theme,
            'steps' => $steps,
        ];
    }

    /**
     * A template of `resources/guide`, with its variables.
     *
     * @param array<string,mixed> $vars
     */
    public static function template(string $name, array $vars): string
    {
        $file = dirname(__DIR__, 3) . "/resources/guide/{$name}.php";
        $e = static fn(mixed $text): string => htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        extract($vars, EXTR_SKIP);
        ob_start();
        include $file;

        return (string) ob_get_clean();
    }
}
