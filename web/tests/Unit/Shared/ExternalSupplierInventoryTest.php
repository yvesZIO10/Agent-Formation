<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * US-130: the table of external suppliers is checked against the code. A
 * host written in the PHP source must be documented, or be listed here as
 * something that is not a supplier.
 */
final class ExternalSupplierInventoryTest extends TestCase
{
    private const DOCUMENT = 'docs/developer/EXTERNAL-SUPPLIERS.md';

    private const SOURCES = ['src', 'packages', 'bootstrap', 'config', 'helpers'];

    /** Hosts that appear in the code without being called as a service. */
    private const NOT_A_SUPPLIER = [
        // XML namespaces and schema identifiers of office documents.
        'schemas.openxmlformats.org', 'www.w3.org', 'purl.org',
        // Addresses recognised in user input, never called by the server.
        'www.youtube.com', 'youtu.be',
        // Links to documentation shown to administrators.
        'platform.claude.com', 'fal.ai', 'docs.lumalabs.ai', 'stackoverflow.com',
        'docs.composio.dev', 'learn.microsoft.com',
        // Local address printed by a development command.
        'avatawork.lvh.me',
        // Facebook sign-in: code present, never registered (fail-closed).
        'www.facebook.com',
    ];

    public function testEveryHostOfTheCodeIsADocumentedSupplier(): void
    {
        $document = $this->document();
        $undocumented = [];

        foreach ($this->hostsOfTheCode() as $host => $files) {
            if (in_array($host, self::NOT_A_SUPPLIER, true) || str_contains($document, '`' . $host . '`')) {
                continue;
            }
            $undocumented[] = $host . ' (' . implode(', ', array_slice($files, 0, 2)) . ')';
        }

        self::assertSame(
            [],
            $undocumented,
            'Hosts called by the code but absent from ' . self::DOCUMENT . ': ' . implode('; ', $undocumented),
        );
    }

    public function testEveryDocumentedHostStillExistsInTheCode(): void
    {
        $hosts = $this->hostsOfTheCode();
        preg_match('/## 10\. Hôtes appelés par le serveur(.*)\z/s', $this->document(), $section);
        self::assertNotEmpty($section, 'The host table is missing.');
        preg_match_all('/`([a-z0-9.-]+\.[a-z]{2,})`/', $section[1], $documented);
        self::assertGreaterThan(30, count($documented[1]));

        $stale = array_values(array_filter(
            $documented[1],
            static fn (string $host): bool => !isset($hosts[$host]),
        ));

        self::assertSame([], $stale, 'Documented hosts no longer in the code: ' . implode(', ', $stale));
    }

    /** @dataProvider suppliersOfTheAuditPlan */
    public function testSupplierNamedByTheAuditPlanIsInTheTable(string $supplier): void
    {
        self::assertStringContainsString('| ' . $supplier, $this->document());
    }

    /** @return iterable<string, array{string}> */
    public static function suppliersOfTheAuditPlan(): iterable
    {
        $suppliers = [
            'OpenAI', 'Anthropic', 'FalAI', 'Luma', 'xAI', 'Google Cloud TTS', 'ElevenLabs', 'Speechify',
            'Cohere', 'Stability AI', 'Stripe', 'PayPal', 'Paystack', 'Firecrawl', 'Serper', 'SearchAPI',
            'ClipDrop', 'Loops', 'Azure Speech',
        ];
        foreach ($suppliers as $supplier) {
            yield $supplier => [$supplier];
        }
    }

    public function testNoSupplierKeyIsAnEnvironmentVariable(): void
    {
        // The document states it; the template must not contradict it.
        $template = (string) file_get_contents($this->root() . '/.env.example');

        self::assertDoesNotMatchRegularExpression(
            '/^#?\s*(OPENAI|ANTHROPIC|STRIPE|PAYPAL|PAYSTACK|FALAI|ELEVENLABS|XAI|COHERE|LUMA)_[A-Z_]*(KEY|SECRET)=/m',
            $template,
        );
        self::assertStringContainsString('provider API keys', $template);
    }

    /** @return array<string, list<string>> Host, then the files that name it. */
    private function hostsOfTheCode(): array
    {
        $hosts = [];
        foreach (self::SOURCES as $directory) {
            $path = $this->root() . '/' . $directory;
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all('#https?://([A-Za-z0-9.-]+\.[a-z]{2,})#', $source, $matches);
                foreach (array_unique($matches[1]) as $host) {
                    $hosts[strtolower($host)][] = substr($file->getPathname(), strlen($this->root()) + 1);
                }
            }
        }
        ksort($hosts);

        return $hosts;
    }

    private function document(): string
    {
        $document = file_get_contents($this->root() . '/' . self::DOCUMENT);
        self::assertIsString($document);

        return $document;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
