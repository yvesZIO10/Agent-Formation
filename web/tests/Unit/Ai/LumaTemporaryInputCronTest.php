<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Ai\Infrastructure\Services\Luma\LumaTemporaryInputSweeper;
use Cron\Domain\Events\CronEvent;
use Cron\Infrastructure\Listeners\SweepLumaTemporaryInputs;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\FileSystem\CdnInterface;

final class LumaTemporaryInputCronTest extends TestCase
{
    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir()
            . '/avatawork-luma-cron-' . bin2hex(random_bytes(8));
        mkdir($this->cacheDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->cacheDirectory);
    }

    public function testDisabledListenerDoesNotInspectStorage(): void
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('listContents');

        $listener = new SweepLumaTemporaryInputs(
            new LumaTemporaryInputSweeper($cdn),
            new LumaSweeperHeartbeat($this->cacheDirectory),
            $this->disabledConfig(),
        );

        $listener(new CronEvent());
    }

    public function testEnabledListenerSweepsAndThrottlesSuccessfulRuns(): void
    {
        $path = 'provider-input/luma/expired.png';
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::once())
            ->method('listContents')
            ->with(LumaTemporaryInputSweeper::PREFIX, true)
            ->willReturn(new DirectoryListing([
                new FileAttributes(
                    $path,
                    fileSize: 10,
                    lastModified: time() - 90_000,
                ),
            ]));
        $cdn->expects(self::once())->method('delete')->with($path);
        $heartbeat = new LumaSweeperHeartbeat($this->cacheDirectory);
        $listener = new SweepLumaTemporaryInputs(
            new LumaTemporaryInputSweeper($cdn),
            $heartbeat,
            $this->enabledConfig(),
        );

        $listener(new CronEvent());
        $listener(new CronEvent());

        self::assertTrue($heartbeat->isFresh(7_200));
    }

    private function disabledConfig(): Config
    {
        $config = new Config();
        $config->set(
            'security.luma_temp_input_sweeper_enabled',
            false,
        );

        return $config;
    }

    private function enabledConfig(): Config
    {
        $config = new Config();
        $config->set(
            'security.luma_temp_input_sweeper_enabled',
            true,
        );

        return $config;
    }
}
