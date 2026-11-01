<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Ai\Infrastructure\Services\Luma\LumaTemporaryInputSweeper;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;

final class LumaTemporaryInputSweeperTest extends TestCase
{
    private const NOW = 2_000_000_000;

    public function testGeneratedInputsUseAnExclusiveSafePrefix(): void
    {
        self::assertSame(
            'provider-input/luma/workspace/file.png',
            LumaTemporaryInputSweeper::temporaryPath(
                'workspace/file.png'
            ),
        );

        $this->expectException(RuntimeException::class);
        LumaTemporaryInputSweeper::temporaryPath('../unowned.png');
    }

    public function testDryRunFindsOnlyExpiredOwnedFiles(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::once())
            ->method('listContents')
            ->with(LumaTemporaryInputSweeper::PREFIX, true)
            ->willReturn($this->listing([
                $this->file('provider-input/luma/old.png', self::NOW - 90_000),
                $this->file('provider-input/luma/new.png', self::NOW - 60),
                $this->file('ordinary/customer.png', self::NOW - 90_000),
            ]));
        $cdn->expects(self::never())->method('delete');

        $report = (new LumaTemporaryInputSweeper($cdn))->sweep(
            false,
            86_400,
            200,
            self::NOW,
        );

        self::assertFalse($report->executed);
        self::assertSame(3, $report->scanned);
        self::assertSame(1, $report->candidates);
        self::assertSame(0, $report->deleted);
        self::assertSame(0, $report->failed);
    }

    public function testExecuteDeletesExpiredOwnedFilesAndNothingElse(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('listContents')->willReturn($this->listing([
            $this->file('provider-input/luma/old.png', self::NOW - 90_000),
            $this->file('provider-input/luma/new.png', self::NOW - 60),
        ]));
        $cdn->expects(self::once())
            ->method('delete')
            ->with('provider-input/luma/old.png');

        $report = (new LumaTemporaryInputSweeper($cdn))->sweep(
            true,
            86_400,
            200,
            self::NOW,
        );

        self::assertTrue($report->isSuccessful());
        self::assertSame(1, $report->deleted);
    }

    public function testExecuteIsBoundedAndReportsRemainingWork(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('listContents')->willReturn($this->listing([
            $this->file('provider-input/luma/one.png', self::NOW - 90_000),
            $this->file('provider-input/luma/two.png', self::NOW - 90_000),
        ]));
        $cdn->expects(self::once())->method('delete');

        $report = (new LumaTemporaryInputSweeper($cdn))->sweep(
            true,
            86_400,
            1,
            self::NOW,
        );

        self::assertSame(1, $report->deleted);
        self::assertTrue($report->remaining);
        self::assertFalse($report->isSuccessful());
    }

    public function testFailedDeletesStillConsumeTheBatchLimit(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('listContents')->willReturn($this->listing([
            $this->file('provider-input/luma/one.png', self::NOW - 90_000),
            $this->file('provider-input/luma/two.png', self::NOW - 90_000),
        ]));
        $cdn->expects(self::once())
            ->method('delete')
            ->willThrowException(new RuntimeException('storage unavailable'));

        $report = (new LumaTemporaryInputSweeper($cdn))->sweep(
            true,
            86_400,
            1,
            self::NOW,
        );

        self::assertSame(0, $report->deleted);
        self::assertSame(1, $report->failed);
        self::assertTrue($report->remaining);
        self::assertFalse($report->isSuccessful());
    }

    public function testHeartbeatIsFreshOnlyAfterSuccessfulExecuteWindow(): void
    {
        $directory = sys_get_temp_dir() . '/avatawork-luma-heartbeat-'
            . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);

        try {
            $heartbeat = new LumaSweeperHeartbeat($directory);
            self::assertFalse($heartbeat->isFresh(7_200, self::NOW));
            self::assertTrue($heartbeat->recordSuccess(2, self::NOW));
            self::assertTrue($heartbeat->isFresh(7_200, self::NOW + 60));
            self::assertFalse($heartbeat->isFresh(7_200, self::NOW + 7_201));
        } finally {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @param list<FileAttributes> $entries */
    private function listing(array $entries): DirectoryListing
    {
        return new DirectoryListing($entries);
    }

    private function file(string $path, int $lastModified): FileAttributes
    {
        return new FileAttributes(
            $path,
            fileSize: 10,
            lastModified: $lastModified,
        );
    }
}
