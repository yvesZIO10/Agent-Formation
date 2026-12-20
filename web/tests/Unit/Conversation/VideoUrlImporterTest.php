<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\VideoVisionAssetBridge;
use Conversation\Infrastructure\VideoUrlImporter;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workspace\Domain\Entities\WorkspaceEntity;

final class VideoUrlImporterTest extends TestCase
{
    public function testClassifiesYouTubeVariants(): void
    {
        $urls = [
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s',
            'https://youtu.be/dQw4w9WgXcQ',
            'https://youtube.com/shorts/dQw4w9WgXcQ',
            'https://m.youtube.com/live/dQw4w9WgXcQ',
            'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
        ];

        foreach ($urls as $url) {
            $info = VideoUrlImporter::classify($url);
            self::assertSame(VideoUrlImporter::SOURCE_YOUTUBE, $info['source'], $url);
            self::assertSame('dQw4w9WgXcQ', $info['platform_id']);
            self::assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $info['canonical_url']);
            self::assertTrue($info['supports_embed']);
            self::assertSame('youtube', $info['embed']['kind']);
            self::assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', $info['embed']['url']);
        }
    }

    public function testClassifiesVimeoAndLoom(): void
    {
        $vimeo = VideoUrlImporter::classify('https://vimeo.com/123456789');
        self::assertSame(VideoUrlImporter::SOURCE_VIMEO, $vimeo['source']);
        self::assertSame('123456789', $vimeo['platform_id']);
        self::assertTrue($vimeo['supports_embed']);
        self::assertSame('https://player.vimeo.com/video/123456789', $vimeo['embed']['url']);

        $loom = VideoUrlImporter::classify('https://www.loom.com/share/a1b2c3d4e5f60718293a4b5c6d7e8f90');
        self::assertSame(VideoUrlImporter::SOURCE_LOOM, $loom['source']);
        self::assertSame('a1b2c3d4e5f60718293a4b5c6d7e8f90', $loom['platform_id']);
        self::assertTrue($loom['supports_embed']);
        self::assertSame('loom', $loom['embed']['kind']);
        self::assertSame('https://www.loom.com/embed/a1b2c3d4e5f60718293a4b5c6d7e8f90', $loom['embed']['url']);
    }

    public function testClassifiesEnterpriseCloudAndDirectLinks(): void
    {
        $gdrive = VideoUrlImporter::classify('https://drive.google.com/file/d/1AbCdEfGhIjKlMnOpQrStUvWxYz/view?usp=sharing');
        self::assertSame(VideoUrlImporter::SOURCE_GDRIVE, $gdrive['source']);
        self::assertSame('https://drive.google.com/uc?export=download&id=1AbCdEfGhIjKlMnOpQrStUvWxYz', $gdrive['canonical_url']);
        self::assertFalse($gdrive['supports_embed']);

        $sp = VideoUrlImporter::classify('https://acme.sharepoint.com/:v:/s/Ops/Eq12345?e=abc');
        self::assertSame(VideoUrlImporter::SOURCE_CLOUD, $sp['source']);
        self::assertStringContainsString('download=1', $sp['canonical_url']);

        $dropbox = VideoUrlImporter::classify('https://www.dropbox.com/s/abcdef123/demo.mp4?dl=0');
        self::assertSame(VideoUrlImporter::SOURCE_CLOUD, $dropbox['source']);
        self::assertStringContainsString('dl=1', $dropbox['canonical_url']);

        $direct = VideoUrlImporter::classify('https://cdn.example.com/training/presse-x200.mp4');
        self::assertSame(VideoUrlImporter::SOURCE_DIRECT, $direct['source']);
        self::assertSame('https://cdn.example.com/training/presse-x200.mp4', $direct['canonical_url']);
    }

    public function testRejectsInsecureUrls(): void
    {
        foreach (['', 'http://example.com/v.mp4', 'ftp://example.com/v.mp4', 'https://user:pass@example.com/v.mp4', 'not-a-url'] as $bad) {
            try {
                VideoUrlImporter::classify($bad);
                self::fail("Expected rejection for: {$bad}");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testExtractsChaptersFromDescription(): void
    {
        $desc = <<<TXT
Bienvenue dans cette formation sur la presse X200.
00:00 Introduction et EPI
01:45 - Mise sous tension
04:10 Réglage de la pression
12:00 Dépassement ignoré
TXT;
        $chapters = VideoUrlImporter::extractChaptersFromDescription($desc, 600);
        self::assertCount(3, $chapters);
        self::assertSame(0, $chapters[0]['start_s']);
        self::assertSame('Introduction et EPI', $chapters[0]['title']);
        self::assertSame(105, $chapters[1]['start_s']);
        self::assertSame('Mise sous tension', $chapters[1]['title']);
        self::assertSame(250, $chapters[2]['start_s']);
        self::assertSame('04:10', $chapters[2]['label']);
    }

    public function testParsesTimedTextXmlCaptions(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="utf-8"?>
<transcript>
  <text start="0.5" dur="3.0">Bonjour &amp; bienvenue.</text>
  <text start="4.0" dur="3.0">Vérifiez le bouton d&#39;arrêt.</text>
  <text start="22.1" dur="4.0">Ensuite lancez le cycle.</text>
</transcript>
XML;
        $blocks = VideoUrlImporter::parseTimedTextXml($xml);
        self::assertCount(2, $blocks);
        self::assertSame(0, $blocks[0]['start_s']);
        self::assertStringContainsString("Bonjour & bienvenue. Vérifiez le bouton d'arrêt.", $blocks[0]['text']);
        self::assertSame(22, $blocks[1]['start_s']);
        self::assertSame('00:22', $blocks[1]['label']);
        self::assertSame('Ensuite lancez le cycle.', $blocks[1]['text']);
    }

    public function testPicksBestCaptionTrackPreferringManualFrench(): void
    {
        $tracks = [
            ['languageCode' => 'en', 'baseUrl' => 'https://www.youtube.com/api/timedtext?lang=en'],
            ['languageCode' => 'fr', 'kind' => 'asr', 'baseUrl' => 'https://www.youtube.com/api/timedtext?lang=fr&kind=asr'],
            ['languageCode' => 'fr-FR', 'baseUrl' => 'https://www.youtube.com/api/timedtext?lang=fr-FR'],
        ];
        $best = VideoUrlImporter::pickBestCaptionTrack($tracks);
        self::assertNotNull($best);
        self::assertSame('fr-fr', $best['lang']);
        self::assertSame('https://www.youtube.com/api/timedtext?lang=fr-FR', $best['url']);
    }

    public function testExtractsAssignedJsonObjectWithNestedBraces(): void
    {
        $html = '<script>var ytInitialPlayerResponse = {"videoDetails":{"title":"Test {brace} \\"ok\\"","lengthSeconds":"125"}}; var next = 1;</script>';
        $parsed = VideoUrlImporter::extractAssignedJsonObject($html, 'ytInitialPlayerResponse');
        self::assertIsArray($parsed);
        self::assertSame('Test {brace} "ok"', $parsed['videoDetails']['title']);
        self::assertSame('125', $parsed['videoDetails']['lengthSeconds']);
    }

    public function testExtractsGoogleDriveConfirmUrl(): void
    {
        $html = '<form id="download-form" action="https://drive.usercontent.google.com/download" method="get">'
            . '<input type="hidden" name="id" value="FILE123">'
            . '<input type="hidden" name="export" value="download">'
            . '<input type="hidden" name="confirm" value="t">'
            . '</form>';
        $confirm = VideoUrlImporter::extractGoogleDriveConfirmUrl($html);
        self::assertSame('https://drive.usercontent.google.com/download?id=FILE123&export=download&confirm=t', $confirm);
    }

    public function testCourseLinkChaptersRoundTripAndEmbedLoom(): void
    {
        $formatted = Courses::formatLinkChaptersBody([
            ['start_s' => 0, 'title' => 'Introduction', 'description' => 'Objectif du module'],
            ['time' => '02:15', 'title' => 'Réglage critique', 'description' => 'Écouter le clic'],
        ], 'Pensez à porter vos gants.');

        self::assertStringContainsString('[00:00] **Introduction** — Objectif du module', $formatted);
        self::assertStringContainsString('[02:15] **Réglage critique** — Écouter le clic', $formatted);

        $parsed = Courses::parseLinkChapters($formatted);
        self::assertCount(2, $parsed);
        self::assertSame(0, $parsed[0]['start_s']);
        self::assertSame('Introduction', $parsed[0]['title']);
        self::assertSame('Objectif du module', $parsed[0]['description']);
        self::assertSame(135, $parsed[1]['start_s']);
        self::assertSame('02:15', $parsed[1]['label']);
        self::assertSame('Réglage critique', $parsed[1]['title']);

        $loomEmbed = Courses::embed('https://www.loom.com/share/a1b2c3d4e5f60718293a4b5c6d7e8f90');
        self::assertSame(['kind' => 'loom', 'url' => 'https://www.loom.com/embed/a1b2c3d4e5f60718293a4b5c6d7e8f90'], $loomEmbed);

        $ws = $this->createMock(WorkspaceEntity::class);
        $section = $this->createMock(CourseSectionEntity::class);
        $section->method('getWorkspace')->willReturn($ws);
        $lesson = new LessonEntity($section, LessonEntity::LINK, 'Démo YouTube', 0);
        $lesson->link('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
        $lesson->annotateLink($formatted);
        self::assertSame($formatted, $lesson->getBody());
    }

    public function testDeconflictStepEffectsStaggersOrDropsCollidingAnnotations(): void
    {
        $spotlight = [
            'kind' => 'spotlight',
            'step' => 1,
            'offset_ms' => 0,
            'duration_ms' => 2400,
            'box' => [0.36, 0.33, 0.22, 0.22],
        ];
        $arrow = [
            'kind' => 'arrow',
            'step' => 1,
            'offset_ms' => 0,
            'duration_ms' => 2400,
            'from' => [0.58, 0.58],
            'to' => [0.46, 0.44],
        ];

        // On a 5-second step, colliding spotlight + arrow are staggered sequentially (zero time overlap).
        $staggered = VideoVisionAssetBridge::deconflictStepEffects([$spotlight, $arrow], 5000);
        self::assertCount(2, $staggered);
        $firstEnd = $staggered[0]['offset_ms'] + $staggered[0]['duration_ms'];
        self::assertGreaterThanOrEqual($firstEnd + 150, $staggered[1]['offset_ms']);

        // On a very short 2-second step, secondary colliding annotation is dropped cleanly.
        $dropped = VideoVisionAssetBridge::deconflictStepEffects([$spotlight, $arrow], 2000);
        self::assertCount(1, $dropped);
        self::assertSame('spotlight', $dropped[0]['kind']);
    }
}
