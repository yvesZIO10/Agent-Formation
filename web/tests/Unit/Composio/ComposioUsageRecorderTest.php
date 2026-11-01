<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioUsageRecorder;
use Composio\Domain\Entities\ComposioExecutionEntity;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ComposioUsageRecorderTest extends TestCase
{
    public function testNoCeilingIsConfiguredByDefault(): void
    {
        $this->assertTrue($this->recorder(used: 1000000)->allows($this->workspace()));
        $this->assertTrue($this->recorder(used: 1000000, limit: 0)->allows($this->workspace()));
    }

    /**
     * A number cleared in the administration form comes back from the option
     * store as an empty string, not as null. Typed as ?int this service could
     * not be constructed at all, and it is built while a chat message is
     * being answered.
     */
    public function testAClearedFormFieldMeansNoCeilingRatherThanACrash(): void
    {
        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('countSince')->willReturn(1000000);

        $recorder = new ComposioUsageRecorder(
            $executions,
            $this->createMock(EntityManagerInterface::class),
            '',
        );

        $this->assertSame(0, $recorder->limit());
        $this->assertTrue($recorder->allows($this->workspace()));
    }

    public function testACeilingTypedAsAStringStillCounts(): void
    {
        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('countSince')->willReturn(50);

        $recorder = new ComposioUsageRecorder(
            $executions,
            $this->createMock(EntityManagerInterface::class),
            '50',
        );

        $this->assertSame(50, $recorder->limit());
        $this->assertFalse($recorder->allows($this->workspace()));
    }

    public function testTheCeilingRefusesOnceItIsReached(): void
    {
        $this->assertTrue($this->recorder(used: 49, limit: 50)->allows($this->workspace()));
        $this->assertFalse($this->recorder(used: 50, limit: 50)->allows($this->workspace()));
        $this->assertFalse($this->recorder(used: 51, limit: 50)->allows($this->workspace()));
    }

    /**
     * The ceiling exists precisely because nobody is watching. A counter that
     * cannot be read must close, not open.
     */
    public function testACounterThatCannotBeReadRefuses(): void
    {
        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('countSince')->willThrowException(new RuntimeException('down'));

        $recorder = new ComposioUsageRecorder(
            $executions,
            $this->createMock(EntityManagerInterface::class),
            50,
        );

        $this->assertFalse($recorder->allows($this->workspace()));
    }

    public function testWhatWasRunIsWrittenDown(): void
    {
        $saved = null;
        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('add')->willReturnCallback(
            function (ComposioExecutionEntity $execution) use (&$saved): void {
                $saved = $execution;
            }
        );

        $recorder = new ComposioUsageRecorder(
            $executions,
            $this->createMock(EntityManagerInterface::class),
        );
        $recorder->record(
            $this->workspace(),
            $this->createMock(UserEntity::class),
            'gmail',
            'GMAIL_SEND_EMAIL',
            true,
            420,
        );

        $this->assertInstanceOf(ComposioExecutionEntity::class, $saved);
        $this->assertSame('gmail', $saved->getToolkit());
        $this->assertSame('GMAIL_SEND_EMAIL', $saved->getAction());
        $this->assertTrue($saved->hasSucceeded());
        $this->assertSame(420, $saved->getDurationMs());
    }

    /**
     * The action has already run by then. Failing to write the row down must
     * not also cost the reader their answer.
     */
    public function testBookkeepingNeverCostsAnAnswer(): void
    {
        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('add')->willThrowException(new RuntimeException('down'));

        $recorder = new ComposioUsageRecorder(
            $executions,
            $this->createMock(EntityManagerInterface::class),
        );
        $recorder->record($this->workspace(), null, 'gmail', 'GMAIL_SEND_EMAIL', false, 10);

        $this->addToAssertionCount(1);
    }

    private function recorder(int $used, ?int $limit = null): ComposioUsageRecorder
    {
        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('countSince')->willReturn($used);

        return new ComposioUsageRecorder(
            $executions,
            $this->createMock(EntityManagerInterface::class),
            $limit,
        );
    }

    private function workspace(): WorkspaceEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));

        return $workspace;
    }
}
