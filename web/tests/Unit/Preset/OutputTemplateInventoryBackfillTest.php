<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Preset\Application\Services\OutputTemplateInventoryBackfill;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\ValueObjects\Title as PresetTitle;
use Preset\Domain\ValueObjects\Type;
use Shared\Infrastructure\Documents\Templates\OutputTemplateInventory;

/**
 * A template read by an older reader has to be read again. Otherwise a file
 * stored before sections were understood keeps a free pass on the checks that
 * would have refused it.
 */
final class OutputTemplateInventoryBackfillTest extends TestCase
{
    public function testATemplateReadByAnOlderVersionIsReadAgain(): void
    {
        $template = $this->template([
            'version' => OutputTemplateInventory::VERSION - 1,
            'fields' => ['stale'],
            'collections' => [],
        ]);

        $this->backfill('${client_name}')->backfill([$template]);

        $inventory = $template->getInventory();

        self::assertSame(OutputTemplateInventory::VERSION, $inventory['version']);
        self::assertSame(['client_name'], $inventory['fields']);
    }

    public function testATemplateNeverReadIsRead(): void
    {
        $template = $this->template(null);

        $this->backfill('${client_name}')->backfill([$template]);

        self::assertSame(['client_name'], $template->getInventory()['fields']);
    }

    public function testATemplateAlreadyOnTheCurrentVersionIsLeftAlone(): void
    {
        $current = [
            'version' => OutputTemplateInventory::VERSION,
            'fields' => ['already_read'],
            'blocks' => [],
            'collections' => [],
        ];
        $template = $this->template($current);

        $files = $this->createMock(FileService::class);
        // Re-reading would mean fetching the file from the CDN on every
        // listing, which is the whole reason the inventory is stored.
        $files->expects(self::never())->method('getFileContents');

        (new OutputTemplateInventoryBackfill(
            $files,
            new OutputTemplateInventory(),
            $this->createMock(EntityManagerInterface::class),
        ))->backfill([$template]);

        self::assertSame($current, $template->getInventory());
    }

    public function testAFileThatCanNoLongerBeReadStopsBeingRetried(): void
    {
        // An XLSX carrying a section: accepted before sections existed,
        // refused now. It must not be fetched again on every listing.
        $template = $this->template(['version' => 1, 'fields' => [], 'collections' => []]);

        $this->backfill('${each:line_items}x${/each:line_items}', 'xlsx')
            ->backfill([$template]);

        self::assertSame(
            OutputTemplateInventory::VERSION,
            $template->getInventory()['version']
        );
        self::assertSame([], $template->getInventory()['fields']);
    }

    public function testAFileThatCouldNotBeFetchedIsTriedAgainLater(): void
    {
        $old = ['version' => 1, 'fields' => ['client_name'], 'collections' => []];
        $template = $this->template($old);

        $files = $this->createMock(FileService::class);
        $files->method('getFileContents')->willThrowException(new \RuntimeException('Storage timed out.'));

        (new OutputTemplateInventoryBackfill(
            $files,
            new OutputTemplateInventory(),
            $this->createMock(EntityManagerInterface::class)
        ))->backfill([$template]);

        // Stored as empty, it would lose its fields for good.
        self::assertSame($old, $template->getInventory());
    }

    private function backfill(string $contents, string $format = 'html'): OutputTemplateInventoryBackfill
    {
        $files = $this->createMock(FileService::class);
        $files->method('getFileContents')->willReturn($contents);

        return new OutputTemplateInventoryBackfill(
            $files,
            new OutputTemplateInventory(),
            $this->createMock(EntityManagerInterface::class),
        );
    }

    /**
     * @param null|array<string,mixed> $inventory
     */
    private function template(?array $inventory, string $format = 'html'): PresetOutputTemplateEntity
    {
        $preset = new PresetEntity(Type::COMPLETION, new PresetTitle('Modèle'));
        $file = new FileEntity(
            new Storage('local'),
            new ObjectKey('templates/example.' . $format),
            new Url('https://example.test/example.' . $format),
            new Size(10)
        );

        return (new PresetOutputTemplateEntity($preset, $file, 'Export', $format))
            ->setInventory($inventory);
    }
}
