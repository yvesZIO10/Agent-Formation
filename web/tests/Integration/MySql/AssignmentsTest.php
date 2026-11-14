<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use User\Domain\Entities\UserEntity;

/**
 * Assignments (lot 6, palier 4, PR 2): a published course or path given to a
 * person, a team or the whole company. A team's follows its members; each
 * person reached is enrolled and told once, by the bell and an e-mail.
 */
final class AssignmentsTest extends AgentTestCase
{
    private string $base;
    private RecordingTransport $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->mails = $this->service(TransportInterface::class);
        $this->mails->failing = false;
    }

    public function testATeamIsAssignedACourseItsMembersAreEnrolledAndToldOnce(): void
    {
        $course = $this->course('Insérer un tableau');
        $sent = count($this->mails->sent);
        $due = date('Y-m-d', strtotime('+2 days'));
        $made = $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $course, 'target' => 'team', 'team' => (string) $this->c->team->getId(), 'mandatory' => true, 'due_on' => $due]);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        self::assertSame([1, 'team', true, $due], [$this->json($made)['data']['people'], $this->json($made)['data']['target'], $this->json($made)['data']['mandatory'], $this->json($made)['data']['due_on']]);

        // The member of the team: enrolled, told by the bell and by an e-mail.
        $mine = $this->json($this->request('GET', "$this->base/assignments/mine", $this->c->learner))['data'];
        self::assertSame([['course', $course, $due, true, false, false]], array_map(static fn(array $a): array => [$a['kind'], $a['id'], $a['due_on'], $a['mandatory'], $a['completed'], $a['overdue']], $mine));
        self::assertTrue($mine[0]['course']['enrolled'], 'enrolled without a click');
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner));
        self::assertSame([1, 'assignment', 'Insérer un tableau', "/app/learn/$course", $due], [$bell['unread'], $bell['data'][0]['kind'], $bell['data'][0]['title'], $bell['data'][0]['href'], $bell['data'][0]['body']]);
        self::assertCount($sent + 1, $this->mails->sent);
        $mail = $this->mails->sent[$sent]->getOriginalMessage();
        self::assertStringContainsString('Insérer un tableau', $mail->getSubject());
        self::assertStringContainsString(date('d/m/Y', strtotime($due)), $mail->getHtmlBody());

        // Told once: opening the list again says nothing more.
        $this->request('GET', "$this->base/assignments/mine", $this->c->learner);
        self::assertSame(1, $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['unread']);
        self::assertCount($sent + 1, $this->mails->sent);
        self::assertSame(0, $this->json($this->request('POST', "$this->base/notifications/read", $this->c->learner, []))['unread']);

        // Not in the team: nothing to follow.
        self::assertSame([], $this->json($this->request('GET', "$this->base/assignments/mine", $this->c->admin))['data']);
        self::assertSame(0, $this->json($this->request('GET', "$this->base/notifications", $this->c->admin))['unread']);
    }

    public function testATeamsAssignmentFollowsItsMembers(): void
    {
        $course = $this->course('Insérer un tableau');
        $team = (string) $this->c->team->getId();
        $due = date('Y-m-d', strtotime('+5 days'));
        $this->request('POST', "$this->base/assignments", $this->c->admin, ['course' => $course, 'target' => 'team', 'team' => $team, 'mandatory' => true, 'due_on' => $due]);
        $sent = count($this->mails->sent);

        // The admin joins the team: the same assignment, the same due date, told at once.
        $joined = $this->request('POST', "$this->base/teams/$team/members", $this->c->admin, ['user_id' => (string) $this->c->admin->getId()]);
        self::assertSame(200, $joined->getStatusCode(), (string) $joined->getBody());
        self::assertCount($sent + 1, $this->mails->sent);
        $mine = $this->json($this->request('GET', "$this->base/assignments/mine", $this->c->admin))['data'];
        self::assertSame([[$course, $due]], array_map(static fn(array $a): array => [$a['id'], $a['due_on']], $mine));

        // The learner leaves it: the assignment goes, what was learnt stays.
        $this->request('DELETE', "$this->base/teams/$team/members/{$this->c->learner->getId()}", $this->c->admin);
        self::assertSame([], $this->json($this->request('GET', "$this->base/assignments/mine", $this->c->learner))['data']);
        self::assertTrue($this->json($this->request('GET', "$this->base/catalogue/$course", $this->c->learner))['data']['enrolled']);
        self::assertSame(1, $this->json($this->request('GET', "$this->base/assignments", $this->c->creator))['data'][0]['people']);
    }

    public function testTheWholeCompanyAndAnOrderedPathAndWhatIsLate(): void
    {
        $first = $this->course('Insérer un tableau');
        $second = $this->course('Mettre en forme');
        $path = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Bien démarrer']))['data']['id'];
        $this->request('PUT', "$this->base/paths/$path/courses", $this->c->creator, ['courses' => [$first, $second]]);
        $this->request('PATCH', "$this->base/paths/$path", $this->c->creator, ['status' => 'published', 'ordered' => true]);

        $made = $this->json($this->request('POST', "$this->base/assignments", $this->c->creator, ['path' => $path, 'target' => 'company', 'mandatory' => false]))['data'];
        self::assertSame([4, 'path', false, null], [$made['people'], $made['item']['kind'], $made['mandatory'], $made['due_on']], 'the owner, the admin, the creator and the learner');
        $mine = $this->json($this->request('GET', "$this->base/assignments/mine", $this->c->learner))['data'];
        self::assertSame([['path', $path, false]], array_map(static fn(array $a): array => [$a['kind'], $a['id'], $a['overdue']], $mine));
        $catalogue = array_column($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'], null, 'id');
        self::assertSame([true, false], [$catalogue[$first]['enrolled'], $catalogue[$second]['enrolled']], 'ordered: the second is enrolled once it opens');

        // A course given to one person by e-mail, its due date passed: late; mandatory wins over advised.
        $one = $this->json($this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $first, 'target' => 'user', 'user' => strtoupper((string) $this->c->learner->getEmail()?->value), 'mandatory' => true, 'due_on' => date('Y-m-d')]))['data'];
        self::assertSame([1, (string) $this->c->learner->getId()], [$one['people'], $one['user']['id']]);
        $this->connection()->executeStatement('UPDATE assignment SET due_on = ? WHERE id = ?', [date('Y-m-d', strtotime('-1 day')), (new Id($one['id']))->getValue()->getBytes()]);
        $late = array_column($this->json($this->request('GET', "$this->base/assignments/mine", $this->c->learner))['data'], null, 'id');
        self::assertSame([true, true], [$late[$first]['mandatory'], $late[$first]['overdue']]);

        // Its due date moved, then withdrawn.
        $moved = $this->request('PATCH', "$this->base/assignments/{$one['id']}", $this->c->creator, ['due_on' => date('Y-m-d', strtotime('+3 days'))]);
        self::assertSame(200, $moved->getStatusCode(), (string) $moved->getBody());
        self::assertSame(204, $this->request('DELETE', "$this->base/assignments/{$one['id']}", $this->c->creator)->getStatusCode());
        self::assertSame([$path], array_column($this->json($this->request('GET', "$this->base/assignments/mine", $this->c->learner))['data'], 'id'));
    }

    public function testWhatIsRefusedAndWhoMayAssign(): void
    {
        $course = $this->course('Insérer un tableau');
        $draft = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Brouillon']))['data']['id'];
        $other = $this->company('autre');
        $theirs = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data']['id'];
        $refusals = [
            'a draft' => ['course' => $draft, 'target' => 'company', 'mandatory' => false],
            'their course' => ['course' => $theirs, 'target' => 'company', 'mandatory' => false],
            'mandatory without a due date' => ['course' => $course, 'target' => 'company', 'mandatory' => true],
            'a due date passed' => ['course' => $course, 'target' => 'company', 'mandatory' => true, 'due_on' => '2020-01-01'],
            'not a day' => ['course' => $course, 'target' => 'company', 'mandatory' => false, 'due_on' => 'demain'],
            'someone of another company' => ['course' => $course, 'target' => 'user', 'user' => 'learner@autre.test', 'mandatory' => false],
            'their team' => ['course' => $course, 'target' => 'team', 'team' => (string) $other->team->getId(), 'mandatory' => false],
            'no target' => ['course' => $course, 'mandatory' => false],
        ];
        foreach ($refusals as $case => $body) {
            $answer = $this->request('POST', "$this->base/assignments", $this->c->creator, $body);
            self::assertSame([422, 'invalid_assignment'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $course, 'target' => 'company', 'mandatory' => false]);
        self::assertSame(422, $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $course, 'target' => 'company', 'mandatory' => false])->getStatusCode(), 'twice the same');

        self::assertSame(403, $this->request('POST', "$this->base/assignments", $this->c->learner, ['course' => $course, 'target' => 'company', 'mandatory' => false])->getStatusCode());
        self::assertSame(403, $this->request('GET', "$this->base/assignments", $this->c->learner)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assignments", $other->creator))['data']);
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assignments/mine", $other->learner))['data']);
        self::assertSame(0, $this->json($this->request('GET', "/api/workspaces/{$other->id()}/notifications", $other->learner))['unread']);
        self::assertSame(401, $this->request('GET', "$this->base/assignments/mine", null)->getStatusCode());
    }

    public function testInTheThreadAPathIsBuiltAndAssignedOnlyOnAClick(): void
    {
        $first = $this->course('Insérer un tableau');
        $second = $this->course('Mettre en forme');
        $thread = $this->json($this->request('POST', "$this->base/conversations", $this->c->creator, []))['id'];
        $toolbox = $this->service(ConversationToolbox::class);
        self::assertTrue($toolbox->needsConfirmation('assign_course', $this->conversation($thread), []), 'always a click');
        self::assertFalse($toolbox->needsConfirmation('build_path', $this->conversation($thread), ['title' => 'Brouillon', 'courses' => [$first]]));
        self::assertTrue($toolbox->needsConfirmation('build_path', $this->conversation($thread), ['title' => 'Publié', 'courses' => [$first], 'publish' => true]), 'every member sees it');

        [$built, $failed] = $this->call($thread, 'build_path', ['title' => 'Bien démarrer', 'courses' => [$first, $second], 'ordered' => true, 'publish' => true]);
        self::assertFalse($failed, json_encode($built) ?: '');
        self::assertSame(['published', true, [$first, $second]], [$built['path']['status'], $built['path']['ordered'], array_column($built['courses'], 'id')]);
        [, $failed] = $this->call($thread, 'build_path', ['title' => 'Vide', 'courses' => []]);
        self::assertTrue($failed);
        $draft = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Brouillon']))['data']['id'];
        [, $failed] = $this->call($thread, 'build_path', ['title' => 'Avec un brouillon', 'courses' => [$first, $draft], 'publish' => true]);
        self::assertTrue($failed, 'a draft is not published in a path');
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM learning_path'), 'a path refused leaves nothing behind');

        $team = mb_strtolower($this->c->team->getName()->value);
        [$assigned, $failed] = $this->call($thread, 'assign_course', ['path' => $built['path']['id'], 'target' => 'team', 'team' => $team, 'mandatory' => true, 'due_on' => date('Y-m-d', strtotime('+2 days'))]);
        self::assertFalse($failed, json_encode($assigned) ?: '');
        self::assertSame(1, $assigned['assignment']['people']);
        self::assertSame([$built['path']['id']], array_column($this->json($this->request('GET', "$this->base/assignments/mine", $this->c->learner))['data'], 'id'));
        [, $failed] = $this->call($thread, 'assign_course', ['path' => $built['path']['id'], 'target' => 'company', 'mandatory' => false], $this->c->learner);
        self::assertTrue($failed, 'only the creator of the thread');
    }

    /** A published course of one text lesson. */
    private function course(string $title): string
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return $course['id'];
    }

    private function conversation(string $thread): ConversationEntity
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($thread));
        self::assertNotNull($conversation);

        return $conversation;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function call(string $thread, string $tool, array $input, ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->conversation($thread);
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        self::assertNotNull($user);
        $this->scope()->reset();
        $this->scope()->enter($conversation->getWorkspace(), $user);
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }
}
