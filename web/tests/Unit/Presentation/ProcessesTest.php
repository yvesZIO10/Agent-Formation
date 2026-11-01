<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessSteps;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\TaskNotices;
use Presentation\Validation\ValidationException;
use RuntimeException;
use Tests\Support\Fixtures;
use User\Domain\Repositories\UserRepositoryInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Trou n°13: a process drawn, checked, launched, and moved along its arrows. */
final class ProcessesTest extends TestCase
{
    public function testARefusalLoopsBackAndAnApprovalReachesTheEnd(): void
    {
        $outcomes = ['task' => ['next', 'next'], 'approval' => ['no', 'yes']];
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static function (array $node) use (&$outcomes): ?string {
            return match ($node['type']) {
                'start' => 'next',
                'end' => 'end',
                default => array_shift($outcomes[$node['type']]),
            };
        });
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('done', $run['status']);
        self::assertSame(2, $run['payload']['steps']['brief']['count']);
        self::assertSame(
            ['start:next', 'brief:next', 'check:no', 'brief:next', 'check:yes', 'end:end'],
            array_map(static fn (array $entry): string => $entry['node'] . ':' . $entry['port'], $run['payload']['history']),
        );
    }

    public function testAStepNoOneCanTakeStopsTheRunAndTellsTheLauncher(): void
    {
        [$runs, $templates, $folder, $owner, $steps] = $this->engine();
        $steps->method('outcome')->willReturnCallback(static fn (array $node): ?string => $node['type'] === 'start' ? 'next' : null);
        $steps->method('start')->willReturnCallback(static function (array $run, array $node): array {
            if ($node['type'] === 'task') {
                throw new RuntimeException('no_one');
            }

            return [];
        });
        $steps->expects(self::once())->method('tell');
        $process = $templates->save((string) $folder->getWorkspace()->getId(), (string) $owner->getId(), self::drawing());

        $run = $runs->launch($process['id'], $folder, $owner);

        self::assertSame('blocked', $run['status']);
        self::assertSame('no_one', $run['payload']['steps']['brief']['reason']);
    }

    public function testADrawingThatCannotRunIsRefused(): void
    {
        $loop = self::drawing();
        $loop['edges'][] = ['from' => 'brief', 'to' => 'brief2'];
        $loop['edges'][] = ['from' => 'brief2', 'to' => 'brief'];
        $loop['nodes'][] = self::node('brief2', 'task');
        $unreached = self::drawing();
        $unreached['nodes'][] = self::node('lost', 'notify', ['who' => ['type' => 'launcher'], 'message' => 'Hi']);
        $nobody = self::drawing();
        $nobody['nodes'][1]['config'] = [];
        $twoStarts = self::drawing();
        $twoStarts['nodes'][] = self::node('start2', 'start');

        foreach (['loop' => $loop, 'unreached' => $unreached, 'nobody' => $nobody, 'two starts' => $twoStarts] as $case => $drawing) {
            try {
                ProcessTemplates::checked($drawing);
                self::fail($case . ' should be refused');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertCount(4, ProcessTemplates::checked(self::drawing())['nodes']);
    }

    /** A « Wait » block may wait for an event of the folder rather than a time (26/10). */
    public function testAWaitForAnEventGoesOnWhenItComesFromTheFolder(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $steps = new ProcessSteps(
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
            $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class),
            $this->createMock(TaskNotices::class),
            $store,
            $this->createMock(EntityManagerInterface::class),
        );
        $drawing = self::drawing();
        $drawing['nodes'][1] = self::node('brief', 'wait', ['event' => 'task.completed', 'days' => 2]);
        $wait = ProcessTemplates::checked($drawing)['nodes'][1];
        self::assertSame(['event' => 'task.completed'], $wait['config']);
        self::assertSame([], $steps->start([], $wait, $folder, $owner));

        $workspace = (string) $folder->getWorkspace()->getId();
        $event = static fn (string $type, string $folderId): array => $store->create(
            'trigger_event',
            $workspace,
            (string) $owner->getId(),
            bin2hex(random_bytes(6)),
            ['type' => $type, 'folder_id' => $folderId, 'folders' => [$folderId, 'client']],
        );
        $since = time() - 5;
        self::assertNull($steps->outcome($wait, ['started_at' => $since], [$folder]));
        $event('task.completed', 'another-folder');
        $event('meeting.transcribed', (string) $folder->getId());
        self::assertNull($steps->outcome($wait, ['started_at' => $since], [$folder]));
        $event('task.completed', (string) $folder->getId());
        self::assertSame('next', $steps->outcome($wait, ['started_at' => $since], [$folder]));
        self::assertNull($steps->outcome($wait, ['started_at' => time() + 60], [$folder]));

        $drawing['nodes'][1]['config'] = ['event' => 'mission.succeeded'];
        $this->expectException(ValidationException::class);
        ProcessTemplates::checked($drawing);
    }

    /** 27/10: a task the process gives its launcher still tells them, in the bell and by e-mail. */
    public function testAProcessTellsWhoeverItGivesATaskEvenItsLauncher(): void
    {
        [$runs, , $folder, $owner] = $this->engine();
        $store = (new \ReflectionProperty($runs, 'store'))->getValue($runs);
        $tasks = $this->createMock(WorkFolderTaskRepositoryInterface::class);
        $tasks->method('add')->willReturnSelf();
        $notices = $this->createMock(TaskNotices::class);
        $notices->expects(self::once())->method('fromProcess')
            ->with(self::isInstanceOf(\WorkFolder\Domain\Entities\WorkFolderTaskEntity::class), 'Nouveau prospect');
        $notices->expects(self::never())->method('assigned');
        $steps = new ProcessSteps($tasks, $this->createMock(LibraryItemRepositoryInterface::class),
            $this->createMock(TaskAssignee::class), $notices, $store,
            $this->createMock(EntityManagerInterface::class));
        $run = ['id' => 'run-1', 'payload' => ['name' => 'Nouveau prospect']];
        $node = ['id' => 'brief', 'type' => 'task', 'label' => 'Rédiger la proposition',
            'config' => ['who' => ['type' => 'launcher'], 'due_days' => 0]];

        $step = $steps->start($run, $node, $folder, $owner);
        self::assertSame((string) $owner->getId(), $step['assignee']);
    }

    private function engine(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $store = new MissionStore($db);
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Site', $owner);
        $folders = $this->createMock(WorkFolderRepositoryInterface::class);
        $folders->method('ofId')->willReturn($folder);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($owner);
        $steps = $this->createMock(ProcessSteps::class);
        $templates = new ProcessTemplates($store);
        $runs = new ProcessRuns(
            $store,
            $templates,
            $steps,
            $folders,
            $this->createMock(WorkFolderService::class),
            $users,
            $this->createMock(WorkFolderTaskRepositoryInterface::class),
        );

        return [$runs, $templates, $folder, $owner, $steps];
    }

    /** Start → brief (a task) → check (an approval): yes → end, no → back to the brief. */
    private static function drawing(): array
    {
        return [
            'name' => 'Brief',
            'nodes' => [
                self::node('start', 'start'),
                self::node('brief', 'task'),
                self::node('check', 'approval'),
                self::node('end', 'end'),
            ],
            'edges' => [
                ['from' => 'start', 'to' => 'brief'],
                ['from' => 'brief', 'to' => 'check'],
                ['from' => 'check', 'to' => 'end', 'port' => 'yes'],
                ['from' => 'check', 'to' => 'brief', 'port' => 'no'],
            ],
        ];
    }

    private static function node(string $nodeId, string $type, ?array $config = null): array
    {
        $config ??= in_array($type, ['task', 'approval'], true) ? ['who' => ['type' => 'launcher']] : [];

        return ['id' => $nodeId, 'type' => $type, 'label' => ucfirst($nodeId), 'config' => $config];
    }
}
