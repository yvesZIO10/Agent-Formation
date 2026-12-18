<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\CloudBrowserSessions;
use Conversation\Application\ExtensionCaptureIngestor;
use PHPUnit\Framework\TestCase;

final class ChromeCaptureAndSessionImportTest extends TestCase
{
    public function testCookieDomainMatchesTargetStrictly(): void
    {
        self::assertTrue(CloudBrowserSessions::cookieDomainMatchesTarget('app.acme.com', 'app.acme.com'));
        self::assertTrue(CloudBrowserSessions::cookieDomainMatchesTarget('.acme.com', 'app.acme.com'));
        self::assertTrue(CloudBrowserSessions::cookieDomainMatchesTarget('acme.com', 'sub.app.acme.com'));

        // Reject unrelated domains, suffix spoofs, and bare TLDs.
        self::assertFalse(CloudBrowserSessions::cookieDomainMatchesTarget('demobox.yves-sieni.com', 'app.acme.com'));
        self::assertFalse(CloudBrowserSessions::cookieDomainMatchesTarget('evilacme.com', 'app.acme.com'));
        self::assertFalse(CloudBrowserSessions::cookieDomainMatchesTarget('.com', 'app.acme.com'));
        self::assertFalse(CloudBrowserSessions::cookieDomainMatchesTarget('', 'app.acme.com'));
    }

    public function testSanitizeImportedStorageStateFiltersForeignDomains(): void
    {
        $sanitized = CloudBrowserSessions::sanitizeImportedStorageState([
            'cookies' => [
                ['name' => 'session', 'value' => 'tok1', 'domain' => '.acme.com', 'path' => '/', 'sameSite' => 'no_restriction', 'httpOnly' => true, 'secure' => true],
                ['name' => 'csrf', 'value' => 'tok2', 'domain' => 'app.acme.com', 'path' => '/', 'sameSite' => 'strict'],
                ['name' => 'stolen', 'value' => 'nope', 'domain' => 'google.com', 'path' => '/'],
                ['name' => 'bad_tld', 'value' => 'nope', 'domain' => '.com', 'path' => '/'],
            ],
            'origins' => [
                [
                    'origin' => 'https://app.acme.com',
                    'localStorage' => [
                        ['name' => 'workspace', 'value' => 'sales'],
                    ],
                ],
                [
                    'origin' => 'https://other.example.org',
                    'localStorage' => [
                        ['name' => 'secret', 'value' => 'should-drop'],
                    ],
                ],
            ],
        ], 'app.acme.com');

        self::assertCount(2, $sanitized['cookies']);
        self::assertSame('session', $sanitized['cookies'][0]['name']);
        self::assertSame('None', $sanitized['cookies'][0]['sameSite']);
        self::assertSame('csrf', $sanitized['cookies'][1]['name']);
        self::assertSame('Strict', $sanitized['cookies'][1]['sameSite']);

        self::assertCount(1, $sanitized['origins']);
        self::assertSame('https://app.acme.com', $sanitized['origins'][0]['origin']);
        self::assertSame('workspace', $sanitized['origins'][0]['localStorage'][0]['name']);
    }

    public function testSanitizeStepsClampsCoordinatesAndStripsQueryStrings(): void
    {
        $steps = ExtensionCaptureIngestor::sanitizeSteps([
            [
                't_ms' => 5400,
                'x' => 0.42567,
                'y' => 1.5,
                'action' => 'click',
                'label' => '  Valider la facture  ',
                'url' => 'https://erp.acme.com/invoices/42?token=secret123#top',
            ],
            [
                't_ms' => 1200,
                'x' => -0.2,
                'y' => 0.25,
                'action' => 'unknown_evt',
                'label' => 'Menu',
                'url' => 'https://erp.acme.com/home',
            ],
        ]);

        self::assertCount(2, $steps);
        // Sorted chronologically by t_ms
        self::assertSame(1200, $steps[0]['t_ms']);
        self::assertSame(0.0, $steps[0]['x']);
        self::assertSame('click', $steps[0]['action']);

        self::assertSame(5400, $steps[1]['t_ms']);
        self::assertSame(0.4257, $steps[1]['x']);
        self::assertSame(1.0, $steps[1]['y']);
        self::assertSame('Valider la facture', $steps[1]['label']);
        self::assertSame('erp.acme.com/invoices/42', $steps[1]['url']);

        $md = ExtensionCaptureIngestor::formatStepsMarkdown('Démo ERP', 'erp.acme.com', $steps);
        self::assertStringContainsString('`[00:05]` **click** « Valider la facture » · point `[0.426, 1.000]`', $md);
        self::assertStringNotContainsString('secret123', $md);
    }

    public function testSanitizeCursorTrackValidatesOpenScreenV2AndStripsExtraFields(): void
    {
        $raw = json_encode([
            'version' => 99,
            'samples' => [
                [
                    'timeMs' => 1500,
                    'cx' => 0.425678,
                    'cy' => 1.8,
                    'visible' => true,
                    'cursorType' => 'pointer',
                    'interactionType' => 'click',
                    'secret_pii' => 'mot_de_passe',
                ],
                [
                    'timeMs' => 200,
                    'cx' => -0.3,
                    'cy' => 0.25,
                    'visible' => true,
                    'cursorType' => 'unknown_shape',
                    'interactionType' => 'weird',
                ],
                [
                    'timeMs' => 1580,
                    'cx' => 0.425678,
                    'cy' => 0.99,
                    'visible' => true,
                    'cursorType' => 'pointer',
                    'interactionType' => 'mouseup',
                ],
                [
                    'timeMs' => 2400,
                    'cx' => 0.5,
                    'cy' => 0.5,
                    'visible' => false,
                    'cursorType' => 'arrow',
                    'interactionType' => 'move',
                ],
            ],
        ]);

        $res = ExtensionCaptureIngestor::sanitizeCursorTrack($raw);
        self::assertNotNull($res);
        self::assertSame(4, $res['samples_count']);
        self::assertSame(1, $res['clicks_count']);
        self::assertStringNotContainsString('mot_de_passe', $res['json']);

        $decoded = json_decode($res['json'], true);
        self::assertSame(2, $decoded['version']);
        self::assertSame('native', $decoded['provider']);
        self::assertSame([], $decoded['assets']);

        // Sorted chronologically with clamped coords and allowlisted types
        self::assertSame(200, $decoded['samples'][0]['timeMs']);
        self::assertSame(0.0, (float) $decoded['samples'][0]['cx']);
        self::assertSame('arrow', $decoded['samples'][0]['cursorType']);
        self::assertSame('move', $decoded['samples'][0]['interactionType']);

        self::assertSame(1500, $decoded['samples'][1]['timeMs']);
        self::assertSame(0.42568, (float) $decoded['samples'][1]['cx']);
        self::assertSame(1.0, (float) $decoded['samples'][1]['cy']);
        self::assertSame('pointer', $decoded['samples'][1]['cursorType']);
        self::assertSame('click', $decoded['samples'][1]['interactionType']);
        self::assertArrayNotHasKey('secret_pii', $decoded['samples'][1]);
        self::assertFalse($decoded['samples'][3]['visible']);

        // Invalid / empty payloads return null
        self::assertNull(ExtensionCaptureIngestor::sanitizeCursorTrack(''));
        self::assertNull(ExtensionCaptureIngestor::sanitizeCursorTrack('not-json'));
        self::assertNull(ExtensionCaptureIngestor::sanitizeCursorTrack(['samples' => []]));
    }

    public function testSanitizeCursorTrackDownsamplesDenseMovesWhileKeepingClicks(): void
    {
        $samples = [];
        for ($i = 0; $i < ExtensionCaptureIngestor::MAX_CURSOR_SAMPLES + 300; $i++) {
            $samples[] = [
                'timeMs' => $i * 10,
                'cx' => ($i % 100) / 100,
                'cy' => 0.5,
                'visible' => true,
                'cursorType' => 'arrow',
                'interactionType' => 'move',
            ];
        }
        $samples[] = [
            'timeMs' => 4500,
            'cx' => 0.35,
            'cy' => 0.65,
            'visible' => true,
            'cursorType' => 'pointer',
            'interactionType' => 'click',
        ];
        $samples[] = [
            'timeMs' => 4580,
            'cx' => 0.35,
            'cy' => 0.65,
            'visible' => true,
            'cursorType' => 'pointer',
            'interactionType' => 'mouseup',
        ];

        $res = ExtensionCaptureIngestor::sanitizeCursorTrack(['samples' => $samples]);
        self::assertNotNull($res);
        self::assertLessThanOrEqual(ExtensionCaptureIngestor::MAX_CURSOR_SAMPLES, $res['samples_count']);
        self::assertSame(1, $res['clicks_count']);

        $decoded = json_decode($res['json'], true);
        $hasClick = false;
        foreach ($decoded['samples'] as $s) {
            if ($s['timeMs'] === 4500 && $s['interactionType'] === 'click') {
                $hasClick = true;
                break;
            }
        }
        self::assertTrue($hasClick, 'Downsampling must preserve click samples');
    }
}
