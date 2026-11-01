<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use DomainException;
use Microsoft\Application\Import\SharePointImportPolicy;
use Microsoft\Application\SharePoint\SharePointItem;
use PHPUnit\Framework\TestCase;

final class SharePointImportPolicyTest extends TestCase
{
    public function testAcceptsSupportedFileAndReturnsNormalizedMime(): void
    {
        $policy = new SharePointImportPolicy(1024);
        self::assertSame('application/pdf', $policy->assertAllowed($this->item(
            'report.pdf',
            512,
            'application/pdf',
        )));
    }

    /** @dataProvider deniedItems */
    public function testRejectsFoldersOversizedUnsupportedAndMimeMismatch(SharePointItem $item): void
    {
        $this->expectException(DomainException::class);
        (new SharePointImportPolicy(1024))->assertAllowed($item);
    }

    public static function deniedItems(): iterable
    {
        yield 'folder' => [new SharePointItem('id', 'Folder', true, 0, 'e', null, null, 'https://tenant.sharepoint.com/Folder', null)];
        yield 'oversized' => [self::makeItem('large.pdf', 1025, 'application/pdf')];
        yield 'unsupported' => [self::makeItem('payload.exe', 50, 'application/octet-stream')];
        yield 'mismatch' => [self::makeItem('payload.pdf', 50, 'application/x-msdownload')];
    }

    public function testObservedMimeUsesMagicSignaturePolicy(): void
    {
        $policy = new SharePointImportPolicy();
        $policy->assertObservedMime('notes.md', 'text/markdown', 'text/plain');
        $this->expectException(DomainException::class);
        $policy->assertObservedMime('report.pdf', 'application/pdf', 'application/x-dosexec');
    }

    private function item(string $name, int $size, string $mime): SharePointItem
    {
        return self::makeItem($name, $size, $mime);
    }

    private static function makeItem(string $name, int $size, string $mime): SharePointItem
    {
        return new SharePointItem(
            'item-id',
            $name,
            false,
            $size,
            'etag-1',
            'ctag-1',
            new DateTimeImmutable('2026-08-12T12:00:00Z'),
            'https://tenant.sharepoint.com/sites/team/Documents/' . rawurlencode($name),
            'root-id',
            $mime,
        );
    }
}
