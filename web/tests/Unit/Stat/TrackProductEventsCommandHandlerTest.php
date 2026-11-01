<?php

declare(strict_types=1);

namespace Tests\Unit\Stat;

use DateTimeInterface;
use PHPUnit\Framework\TestCase;
use Stat\Application\CommandHandlers\TrackProductEventsCommandHandler;
use Stat\Application\Commands\TrackProductEventsCommand;
use Stat\Domain\Repositories\ProductEventRepositoryInterface;
use Stat\Domain\ValueObjects\ProductEventName;

final class TrackProductEventsCommandHandlerTest extends TestCase
{
    public function testABatchIsAggregatedBeforeTouchingTheRepository(): void
    {
        $tracked = [];

        $repo = $this->createMock(ProductEventRepositoryInterface::class);
        $repo->method('track')->willReturnCallback(
            function (
                ProductEventName $name,
                string $module,
                string $attribute,
                DateTimeInterface $day,
                int $count,
            ) use (&$tracked): void {
                $tracked[] = [$name->value, $module, $attribute, $count];
            }
        );

        $handler = new TrackProductEventsCommandHandler($repo);

        $recorded = $handler->handle(new TrackProductEventsCommand([
            ['name' => ProductEventName::MODULE_OPENED, 'module' => 'imagine', 'attribute' => ''],
            ['name' => ProductEventName::MODULE_OPENED, 'module' => 'imagine', 'attribute' => ''],
            ['name' => ProductEventName::GENERATION_STARTED, 'module' => 'imagine', 'attribute' => 'flux-pro'],
        ]));

        self::assertSame(3, $recorded);
        self::assertSame([
            ['module_opened', 'imagine', '', 2],
            ['generation_started', 'imagine', 'flux-pro', 1],
        ], $tracked);
    }

    public function testAnEmptyBatchTouchesNothing(): void
    {
        $repo = $this->createMock(ProductEventRepositoryInterface::class);
        $repo->expects(self::never())->method('track');

        $handler = new TrackProductEventsCommandHandler($repo);

        self::assertSame(0, $handler->handle(new TrackProductEventsCommand([])));
    }
}
