<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Agent\Application\MediaAssetVideoExporter;
use Ai\Application\VideoVision\VideoVisionPrompts;
use Ai\Application\VideoVision\VideoVisionRequest;
use Conversation\Application\VideoVisionJobs;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use PHPUnit\Framework\TestCase;

final class VideoVisionQaTest extends TestCase
{
    public function testQaModeIsRegisteredInEntityModes(): void
    {
        self::assertContains(VideoVisionJobEntity::MODE_QA, VideoVisionJobEntity::MODES);
        self::assertSame('qa', VideoVisionJobEntity::MODE_QA);
    }

    public function testQaJsonSchemaConformsToOpenAiStrictMode(): void
    {
        $schema = VideoVisionPrompts::jsonSchema(VideoVisionJobEntity::MODE_QA);
        self::assertStrictSchema($schema, 'root');
        self::assertContains('overall_score', $schema['required']);
        self::assertContains('verdict', $schema['required']);
        self::assertContains('issues', $schema['required']);
        self::assertSame(['ready', 'minor_fixes', 'needs_rework'], $schema['properties']['verdict']['enum']);
    }

    public function testQaPromptRespectsNativeAudioAndHasNoEmDashes(): void
    {
        $req = new VideoVisionRequest(
            localPath: '/tmp/final.mp4',
            mimeType: 'video/mp4',
            fileName: 'FactuPro.mp4',
            mode: VideoVisionJobEntity::MODE_QA,
            model: 'gpt-6.3-astra',
            execution: 'server',
            persistent: false,
            persistentDeadline: '24h',
            instructions: 'Vérifie surtout la synchro du carton de fin.',
            facts: [
                'duration' => 38.6,
                'size' => '1280x720',
                'fps' => 30.0,
                'has_audio' => true,
                'cuts' => [3.2, 29.1],
            ],
            transcript: '',
        );

        $prompt = VideoVisionPrompts::buildPrompt($req, nativeAudio: true);

        self::assertStringContainsString('piste audio native', $prompt);
        self::assertStringContainsString('Vérifie surtout la synchro du carton de fin.', $prompt);
        self::assertStringContainsString('0:38.6', $prompt);
        self::assertStringNotContainsString('—', $prompt);
    }

    public function testRenderQaMarkdownAndCompletionNoteContainNoEmDashes(): void
    {
        $dossier = [
            'title' => 'FactuPro : créer et envoyer un devis',
            'overall_score' => 92,
            'verdict' => 'ready',
            'summary' => 'La vidéo est fluide, nette et bien synchronisée avec la voix off.',
            'sync_check' => 'Chaque étape correspond au commentaire vocal et le carton de fin démarre après la dernière étape.',
            'visual_check' => 'Interface parfaitement lisible, aucun débordement ni cadre parasite.',
            'audio_check' => 'Voix claire, volume homogène, aucune coupure.',
            'issues' => [
                [
                    'at_ms' => 15200,
                    'end_ms' => 16400,
                    'severity' => 'minor',
                    'category' => 'timing',
                    'description' => 'Courte pause de 1,2 s avant la transition vers l’étape 3.',
                    'fix_suggestion' => 'Raccourcir légèrement le silence entre les deux phrases.',
                ],
            ],
            'strengths' => [
                'Bonne lisibilité de l’interface FactuPro.',
                'Cartons d’ouverture et de conclusion propres.',
            ],
        ];

        $md = VideoVisionPrompts::renderMarkdown($dossier, VideoVisionJobEntity::MODE_QA);
        self::assertStringContainsString('92/100 (Prête à diffuser)', $md);
        self::assertStringContainsString('0:15.2 → 0:16.4', $md);
        self::assertStringContainsString('[Mineur · Rythme / transitions]', $md);
        self::assertStringContainsString('Correction : Raccourcir légèrement', $md);
        self::assertStringNotContainsString('—', $md);

        $note = VideoVisionJobs::formatQaCompletionNote($dossier, 'FactuPro.mp4', 38600);
        self::assertStringContainsString('Contrôle qualité terminé pour « FactuPro : créer et envoyer un devis » (0:38.6) : 92/100 (Prête à diffuser).', $note);
        self::assertStringContainsString('1 point relevé :', $note);
        self::assertStringContainsString('0:15.2 → 0:16.4', $note);
        self::assertStringNotContainsString('—', $note);
    }

    public function testFormatQaCompletionNoteCleanVideoWithZeroIssues(): void
    {
        $note = VideoVisionJobs::formatQaCompletionNote([
            'title' => 'Démo propre',
            'overall_score' => 98,
            'verdict' => 'ready',
            'summary' => 'Rien à redire.',
            'issues' => [],
        ], 'demo.mp4', 25000);

        self::assertStringContainsString('98/100 (Prête à diffuser)', $note);
        self::assertStringContainsString('Aucun défaut détecté', $note);
        self::assertStringNotContainsString('relance le montage', $note);
    }

    public function testSelectRenditionPrefers720pAndRejectsUnsafeFilenames(): void
    {
        $chosen = MediaAssetVideoExporter::selectRendition([
            ['playlist' => '../escape.m3u8', 'height' => 720, 'bandwidth' => 5000000],
            ['playlist' => '1080p.m3u8', 'height' => 1080, 'bandwidth' => 4500000],
            ['playlist' => '480p.m3u8', 'height' => 480, 'bandwidth' => 1200000],
            ['playlist' => '720p.m3u8', 'height' => 720, 'bandwidth' => 2500000],
        ]);

        self::assertNotNull($chosen);
        self::assertSame('720p.m3u8', $chosen['playlist']);

        $fallbackSd = MediaAssetVideoExporter::selectRendition([
            ['playlist' => '360p.m3u8', 'height' => 360, 'bandwidth' => 800000],
            ['playlist' => '540p.m3u8', 'height' => 540, 'bandwidth' => 1500000],
        ]);
        self::assertNotNull($fallbackSd);
        self::assertSame('540p.m3u8', $fallbackSd['playlist']);

        self::assertNull(MediaAssetVideoExporter::selectRendition([
            ['playlist' => '/etc/passwd', 'height' => 720, 'bandwidth' => 1000],
        ]));
    }

    public function testRewriteLocalPlaylistRewritesKeyAndFiltersUnsafeSegments(): void
    {
        $raw = implode("\n", [
            '#EXTM3U',
            '#EXT-X-VERSION:3',
            '#EXT-X-TARGETDURATION:6',
            '#EXT-X-KEY:METHOD=AES-128,URI="https://example.com/key",IV=0x00000000000000000000000000000001',
            '#EXTINF:6.000,',
            '720p_000.ts',
            '#EXTINF:6.000,',
            '../evil.ts',
            '#EXTINF:5.500,',
            '720p_001.ts',
            '#EXT-X-ENDLIST',
        ]);

        $res = MediaAssetVideoExporter::rewriteLocalPlaylist($raw, 'key.bin');

        self::assertTrue($res['encrypted']);
        self::assertSame(['720p_000.ts', '720p_001.ts'], $res['segments']);
        self::assertStringContainsString('URI="key.bin",IV=0x00000000000000000000000000000001', $res['playlist']);
        self::assertStringNotContainsString('evil.ts', $res['playlist']);
    }

    /** @param array<string,mixed> $schema */
    private static function assertStrictSchema(array $schema, string $path): void
    {
        if (($schema['type'] ?? null) === 'object') {
            self::assertSame(false, $schema['additionalProperties'] ?? null, "Missing additionalProperties=false at {$path}");
            $props = array_keys((array) ($schema['properties'] ?? []));
            $required = (array) ($schema['required'] ?? []);
            sort($props);
            sort($required);
            self::assertSame($props, $required, "Required keys must match properties at {$path}");
            foreach ((array) ($schema['properties'] ?? []) as $key => $child) {
                if (is_array($child)) {
                    self::assertStrictSchema($child, "{$path}.{$key}");
                }
            }
        } elseif (($schema['type'] ?? null) === 'array' && is_array($schema['items'] ?? null)) {
            self::assertStrictSchema($schema['items'], "{$path}[]");
        }
    }
}
