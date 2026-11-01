<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Cron\Infrastructure\Listeners\SendTaskReminders;
use DateTime;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Proxy\ProxyFactory;
use Doctrine\ORM\Tools\SchemaTool;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\TaskAssignee;
use Presentation\RequestHandlers\Api\WorkFolders\Tasks\UpdateWorkFolderTaskRequestHandler;
use Presentation\Services\TaskNotices;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Ramsey\Uuid\Doctrine\UuidBinaryType;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Trou n°8: a task has one assignee, who must see the folder, is told when given it, and is reminded once. */
final class TaskAssigneeTest extends TestCase
{
    public function testTheCreatorIsTheAssigneeUntilSomeoneElseIsChosen(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $task = $this->task($workspace, $user);

        self::assertSame($user, $task->getAssignee());
    }

    public function testAChangedDateOrAssigneeAllowsANewReminder(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $task = $this->task($workspace, $user)->setDueAt(new DateTime('2026-11-02 10:00'));

        $task->markReminderSent(new DateTime());
        $task->setDueAt(new DateTime('2026-11-02 10:00'));
        self::assertNotNull($task->getReminderSentAt(), 'the same date keeps the reminder sent');

        $task->setDueAt(new DateTime('2026-11-05 10:00'));
        self::assertNull($task->getReminderSentAt());

        $task->markReminderSent(new DateTime());
        $task->setAssignee($this->person('bob@example.test'));
        self::assertNull($task->getReminderSentAt());
    }

    public function testSomeoneOutsideTheWorkspaceCannotBeGivenATask(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $user);
        $outsider = $this->person('outsider@example.test');

        $this->expectException(ValidationException::class);
        $this->assignees($outsider)->resolve((string) $outsider->getId(), $folder);
    }

    public function testAMemberIsGivenTheTaskAndToldOnce(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $colleague = $this->person('colleague@example.test');
        $workspace->addUser($colleague);
        $task = $this->task($workspace, $user);
        $tasks = (new InMemoryWorkFolderTaskRepository())->add($task);

        $notices = $this->createMock(TaskNotices::class);
        $notices->expects(self::once())->method('assigned')->with($task, $user);

        $handler = new UpdateWorkFolderTaskRequestHandler($this->createMock(Validator::class), $tasks, $this->assignees($colleague), $notices);
        $request = (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $task->getId());

        $handler->handle($request->withParsedBody(['assignee_id' => (string) $colleague->getId()]));
        // Saving again without a change tells no one.
        $handler->handle($request->withParsedBody(['assignee_id' => (string) $colleague->getId()]));

        self::assertSame($colleague, $task->getAssignee());
        self::assertSame((string) $colleague->getId(), json_decode((string) $handler->handle($request->withParsedBody([]))->getBody(), true)['assignee']['id']);
    }

    /** 27/10: someone who no longer sees the folder is not reminded of its task. */
    public function testOnlySomeoneWhoStillSeesTheFolderIsReminded(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $task = $this->task($workspace, $user);
        $access = $this->createMock(\Presentation\AccessControls\WorkFolderAccessControl::class);
        $access->method('isGranted')->willReturnOnConsecutiveCalls(true, false);
        $reminders = new SendTaskReminders($this->createMock(\Doctrine\ORM\EntityManagerInterface::class),
            $this->createMock(TaskNotices::class), $access);

        self::assertTrue($reminders->stillSees($task));
        self::assertFalse($reminders->stillSees($task));
    }

    public function testRemindersComeOnTimeOnceAndNeverForAPastBacklog(): void
    {
        if (!Type::getTypeRegistry()->has('uuid_binary')) {
            Type::getTypeRegistry()->register('uuid_binary', new UuidBinaryType());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(paths: [dirname(__DIR__, 3) . '/src'], isDevMode: true);
        $config->setAutoGenerateProxyClasses(ProxyFactory::AUTOGENERATE_EVAL);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $em->getConnection()->getDatabasePlatform()->registerDoctrineTypeMapping('uuid_binary', 'binary');
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $owner = $this->person('owner@example.test');
        $workspace = $owner->getCurrentWorkspace();
        $em->persist($owner);
        $em->persist($workspace);
        $now = new DateTime('2026-10-23 12:00');
        $make = function (string $title, ?string $remind, ?string $due, ?WorkFolderTaskStatus $status = null) use ($em, $workspace, $owner): void {
            $task = $this->task($workspace, $owner, $title, $em);
            $task->setRemindAt($remind ? new DateTime($remind) : null)->setDueAt($due ? new DateTime($due) : null);
            if ($status) {
                $task->setStatus($status);
            }
            if ($title === 'in the trash') {
                $task->getFolder()->trash($owner);
            }
            $em->persist($task);
        };
        $make('reminder now', '2026-10-23 11:59', null);
        $make('due tomorrow', null, '2026-10-24 09:00');
        $make('reminder later', '2026-10-23 15:00', '2026-10-24 09:00');
        $make('reminder two days late', '2026-10-21 08:00', null);
        $make('already overdue', null, '2026-10-20 09:00');
        $make('due next week', null, '2026-10-30 09:00');
        $make('done', '2026-10-23 11:59', null, WorkFolderTaskStatus::DONE);
        $make('in the trash', '2026-10-23 11:59', null);
        $em->flush();

        $titles = static fn (array $tasks): array => array_map(static fn (WorkFolderTaskEntity $t): string => $t->getTitle(), $tasks);
        $due = SendTaskReminders::due($em, $now);
        self::assertEqualsCanonicalizing(['reminder now', 'due tomorrow'], $titles($due));

        foreach ($due as $task) {
            $task->markReminderSent($now);
        }
        $em->flush();
        self::assertSame([], SendTaskReminders::due($em, $now), 'a reminder is sent once');
    }

    private function task(WorkspaceEntity $workspace, UserEntity $user, string $title = 'Homepage', ?EntityManager $em = null): WorkFolderTaskEntity
    {
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website', $user);
        $document = Fixtures::document($workspace, $user, $title);
        $em?->persist($folder);
        $em?->persist($document);

        return new WorkFolderTaskEntity($folder, $title, $document, $user);
    }

    private function person(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Bob'), new LastName('Member'));
    }

    private function assignees(UserEntity $found): TaskAssignee
    {
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($found);

        return new TaskAssignee($users);
    }
}
