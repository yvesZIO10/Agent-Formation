<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DomainException;
use Microsoft\Application\SharePoint\SharePointSourceSynchronizationService;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/** Trou n°18: a file the import policy refuses is logged once per version, not at every pass. */
final class SharePointRefusalReportTest extends TestCase
{
    public function testTheSameRefusedFileIsLoggedOnceUntilANewVersionArrives(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning')->with(
            'sharepoint_source_reservation_failed',
            self::callback(static fn (array $context): bool => $context['reason'] === 'FILE_SIZE_OR_EMPTY'),
        );
        $class = new ReflectionClass(SharePointSourceSynchronizationService::class);
        $sync = $class->newInstanceWithoutConstructor();
        $class->getProperty('logger')->setValue($sync, $logger);
        $report = $class->getMethod('reportRefusal');
        $source = (new ReflectionClass(SharePointSourceScopeEntity::class))->newInstanceWithoutConstructor();
        (new ReflectionClass(SharePointSourceScopeEntity::class))->getProperty('id')->setValue($source, new \Shared\Domain\ValueObjects\Id());
        $error = new DomainException('SharePoint file is outside the import policy.');

        $reported = $report->invoke($sync, $source, $error, 'item-1', 'etag-1', []);
        $reported = $report->invoke($sync, $source, $error, 'item-1', 'etag-1', $reported);
        $reported = $report->invoke($sync, $source, $error, 'item-1', 'etag-1', $reported);
        $reported = $report->invoke($sync, $source, $error, 'item-1', 'etag-2', $reported);

        self::assertSame(['item-1' => 'etag-2'], $reported);
    }
}
