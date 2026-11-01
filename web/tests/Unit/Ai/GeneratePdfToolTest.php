<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\Tools\GeneratePdf;
use File\Domain\Entities\FileEntity;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class GeneratePdfToolTest extends TestCase
{
    public function testItGeneratesAValidDownloadablePdfAttachment(): void
    {
        $contents = null;
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')
            ->with('pdf', self::isInstanceOf(WorkspaceEntity::class), self::isInstanceOf(UserEntity::class))
            ->willReturn('workspace/12345678-abcd-4321.pdf');
        $cdn->expects(self::once())
            ->method('write')
            ->with(
                '/workspace/test-pdf-12345678.pdf',
                self::callback(static function (string $pdf) use (&$contents): bool {
                    $contents = $pdf;
                    return str_starts_with($pdf, '%PDF-1.4')
                        && str_ends_with(rtrim($pdf), '%%EOF');
                })
            );
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('getUrl')
            ->with('workspace/test-pdf-12345678.pdf')
            ->willReturn('https://example.test/uploads/workspace/test-pdf-12345678.pdf');

        $tool = new GeneratePdf($cdn, true);
        $response = $tool->call(
            $this->createMock(ConversationEntity::class),
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            params: [
                'title' => 'Test PDF',
                'content' => "# Test PDF\n\n- First item\n- Second item",
            ]
        );

        self::assertIsString($contents);
        self::assertNotSame('', $contents);
        self::assertInstanceOf(FileEntity::class, $response->file);
        $file = $response->file;
        self::assertSame(
            'workspace/test-pdf-12345678.pdf',
            $file->getObjectKey()->value
        );
        self::assertSame(strlen($contents), $file->getSize()->value);
        self::assertSame('pdf', $file->getExtension());
        self::assertTrue($file->isVectorized());
        self::assertStringContainsString(
            'attached to this message',
            $response->content
        );
    }
}
