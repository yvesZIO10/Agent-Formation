<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Billing\Application\Services\CreditConsumption;
use DateTime;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Services\FolderTracking;
use Ramsey\Uuid\Uuid;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Trou n°10: a team's tracking reaches its clients' projects, and shows a member only what they can read. */
final class FolderTrackingTest extends TestCase
{
    public function testATeamSeesItsClientsProjectsTasksAndCreditsButOnlyWhatTheViewerReads(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $ana = new UserEntity(new Email('ana@example.test'), new FirstName('Ana'), new LastName('Lopez'));
        $workspace->addUser($ana);

        $team = new WorkFolderEntity($workspace, WorkFolderType::TEAM, 'North', $owner);
        $acme = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Acme', $owner))->setParent($team);
        $acme->setMonthlyCreditBudget(100);
        $beta = (new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Beta', $owner))->setParent($team);
        $site = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $owner))->setParent($acme);
        $launch = (new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Launch', $owner))->setParent($beta);

        $now = new DateTimeImmutable('2026-10-21 10:00');
        $tasks = new InMemoryWorkFolderTaskRepository();
        $tasks->add($this->task($site, 'Mockup', '2026-10-15', $ana));
        $tasks->add($this->task($site, 'Copy', '2026-10-24', $owner));
        $tasks->add($this->task($site, 'Later', '2026-11-30', $ana));
        $tasks->add($this->task($launch, 'Secret launch', '2026-10-10', $owner));
        $done = $this->task($site, 'Done', '2026-10-01', $ana);
        $done->setStatus(\WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus::DONE);
        $tasks->add($done);

        $folders = new InMemoryWorkFolderRepository();
        foreach ([$team, $acme, $beta, $site, $launch] as $folder) {
            $folders->add($folder);
        }
        $below = [
            (string) $team->getId() => [$acme, $beta, $site, $launch],
            (string) $acme->getId() => [$site],
            (string) $beta->getId() => [$launch],
        ];
        $reads = [(string) $team->getId(), (string) $acme->getId(), (string) $site->getId()];
        $tracking = new FolderTracking($folders, $tasks, $this->consumption($below, $site, $launch), $this->access($owner, $reads));

        $forAna = $tracking->build($team, $ana, $now);
        self::assertSame(['Acme'], array_column($forAna['rows'], 'name'), 'Beta is not hers');
        self::assertSame(['open' => 3, 'late' => 1, 'week' => 1, 'credits' => 40.0], $forAna['totals']);
        self::assertSame(['Mockup'], array_column($forAna['late'], 'title'));
        self::assertSame(['Copy'], array_column($forAna['week'], 'title'));
        self::assertSame(100.0, (float) $forAna['rows'][0]['budget']);
        self::assertSame(['Ana Lopez', 'Preset Tester'], array_column($forAna['people'], 'name'), 'the late first');

        $forOwner = $tracking->build($team, $owner, $now);
        self::assertSame(['Acme', 'Beta'], array_column($forOwner['rows'], 'name'));
        self::assertSame(['Secret launch', 'Mockup'], array_column($forOwner['late'], 'title'));
        self::assertSame(55.0, $forOwner['totals']['credits']);
    }

    private function task(WorkFolderEntity $folder, string $title, string $due, UserEntity $assignee): WorkFolderTaskEntity
    {
        $task = new WorkFolderTaskEntity($folder, $title, Fixtures::document($folder->getWorkspace(), $assignee, $title), $assignee);

        return $task->setDueAt(new DateTime($due));
    }

    /** @param list<string> $reads the folders Ana can read; the owner reads all */
    private function access(UserEntity $owner, array $reads): WorkFolderAccessControl
    {
        $access = $this->createMock(WorkFolderAccessControl::class);
        $access->method('isGranted')->willReturnCallback(
            static fn (Permission $permission, UserEntity $user, $folder): bool => $user === $owner || in_array((string) $folder->getId(), $reads, true)
        );

        return $access;
    }

    /**
     * The closure table and this month's spending: 40 credits in Website, 15 in Launch.
     *
     * @param array<string,list<WorkFolderEntity>> $below
     */
    private function consumption(array $below, WorkFolderEntity $site, WorkFolderEntity $launch): CreditConsumption
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchFirstColumn')->willReturnCallback(static function (string $sql, array $params) use ($below): array {
            $ancestor = Uuid::fromBytes($params[1])->toString();
            return array_map(static fn (WorkFolderEntity $f): string => $f->getId()->getValue()->getBytes(), $below[$ancestor] ?? []);
        });
        $db->method('fetchAllAssociative')->willReturnCallback(static function (string $sql) use ($site, $launch): array {
            if (!str_contains($sql, 'FROM message')) {
                return [];
            }
            $row = static fn (WorkFolderEntity $folder, float $credits): array => [
                'id' => Uuid::uuid4()->getBytes(), 'title' => 'Chat', 'user_id' => null, 'deleted_at' => null,
                'work_folder_id' => $folder->getId()->getValue()->getBytes(), 'credits' => $credits, 'at' => '2026-10-20 10:00:00',
            ];
            return [$row($site, 40), $row($launch, 15)];
        });

        return new CreditConsumption($db);
    }
}
