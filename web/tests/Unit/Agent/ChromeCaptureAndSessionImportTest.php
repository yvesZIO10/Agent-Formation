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
}
