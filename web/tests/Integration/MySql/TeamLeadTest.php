<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * The lead of a team (lot 6, palier 7, PR 4): the admin or the owner marks a member of a team; a learner so marked
 * follows the learning of their teams and assigns to them, their members and nobody else, with the reminders sent
 * to them; the mark only adds: who builds the courses still follows the whole company; another company reaches
 * nothing.
 */
final class TeamLeadTest extends AgentTestCase
{
    private string $base;
    private string $team;
    private UserEntity $awa;
    private UserEntity $moussa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->team = (string) $this->c->team->getId();
        // Awa is in the team of the learner; Moussa is a learner of the company, in no team.
        $this->awa = $this->user('awa@agent.test');
        $this->moussa = $this->user('moussa@agent.test');
        foreach ([$this->awa, $this->moussa] as $learner) {
            $this->c->workspace->addUser($learner, WorkspaceMembershipRole::LEARNER);
            $learner->setCurrentWorkspace($this->c->workspace);
        }
        $this->c->team->addUser($this->awa);
        $this->em()->flush();
    }

    public function testTheAdminMarksAMemberOfTheTeam(): void
    {
        $lead = "$this->base/teams/$this->team/members/{$this->c->learner->getId()}/lead";
        self::assertSame(403, $this->request('PUT', $lead, $this->c->creator, ['lead' => true])->getStatusCode(), 'a creator does not');
        self::assertSame(403, $this->request('GET', "$this->base/tracking", $this->c->learner)->getStatusCode(), 'not marked yet');
        self::assertSame(422, $this->request('PUT', $lead, $this->c->admin, ['lead' => 'oui'])->getStatusCode());
        self::assertSame(404, $this->request('PUT', "$this->base/teams/$this->team/members/{$this->moussa->getId()}/lead", $this->c->admin, ['lead' => true])->getStatusCode(), 'not in the team');

        $team = $this->json($this->request('PUT', $lead, $this->c->admin, ['lead' => true]));
        self::assertSame([(string) $this->c->learner->getId()], $team['leads']);
        self::assertSame([$this->team], $this->json($this->request('GET', '/api/account', $this->c->learner))['team_leads']);
        self::assertSame([], $this->json($this->request('GET', '/api/account', $this->awa))['team_leads']);

        // Another company reaches nothing; the mark taken back, nothing is followed any more.
        $other = $this->company('autre');
        self::assertSame(404, $this->request('PUT', "/api/workspaces/{$other->id()}/teams/$this->team/members/{$this->c->learner->getId()}/lead", $other->admin, ['lead' => false])->getStatusCode());
        $this->request('PUT', $lead, $this->c->owner, ['lead' => false]);
        self::assertSame(403, $this->request('GET', "$this->base/tracking", $this->c->learner)->getStatusCode());
    }

    public function testTheLeadFollowsAndAssignsToTheirTeamsOnly(): void
    {
        $this->request('PUT', "$this->base/teams/$this->team/members/{$this->c->learner->getId()}/lead", $this->c->admin, ['lead' => true]);
        $lead = $this->c->learner;
        $course = $this->course('Insérer un tableau');
        $ids = static fn(array $list, string $key = 'id'): array => array_column($list, $key);
        [$learner, $awa, $moussa] = [(string) $lead->getId(), (string) $this->awa->getId(), (string) $this->moussa->getId()];

        // The tracking: their team and its members; the reminders sent to them; no e-mail.
        foreach ([$this->awa, $this->moussa] as $who) {
            $this->connection()->insert('reminder_log', ['id' => Uuid::uuid7()->getBytes(), 'workspace_id' => $this->c->workspace->getId()->getValue()->getBytes(), 'user_id' => $who->getId()->getValue()->getBytes(), 'name' => 'Test Person', 'email' => (string) $who->getEmail()?->value, 'item_kind' => 'course', 'item_id' => Uuid::fromString($course)->getBytes(), 'title' => 'Insérer un tableau', 'due_on' => date('Y-m-d'), 'moment' => 'before', 'days' => 1, 'sent_at' => time(), 'failed' => 0], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY, 'item_id' => ParameterType::BINARY]);
        }
        $report = $this->json($this->request('GET', "$this->base/tracking", $lead))['data'];
        self::assertSame(['teams', [$this->team]], [$report['scope'], $ids($report['teams'])]);
        self::assertEqualsCanonicalizing([$learner, $awa], $ids($report['people']));
        self::assertSame([null, null], array_column($report['people'], 'email'));
        self::assertSame([[$awa, null]], array_map(static fn(array $r): array => [$r['user'], $r['email']], $report['reminders']));
        self::assertSame(403, $this->request('GET', "$this->base/tracking", $this->awa)->getStatusCode(), 'a member is not a lead');

        // Who builds the courses still follows the whole company.
        $all = $this->json($this->request('GET', "$this->base/tracking", $this->c->creator))['data'];
        self::assertSame('company', $all['scope']);
        self::assertContains($moussa, $ids($all['people']));
        self::assertCount(2, $all['reminders']);

        // What they may assign, and to whom.
        $choices = $this->json($this->request('GET', "$this->base/assignments/choices", $lead))['data'];
        self::assertSame([[$this->team], [$course]], [$ids($choices['teams']), $ids($choices['items'])]);
        self::assertEqualsCanonicalizing([$learner, $awa], $ids($choices['people']));
        $assign = fn(array $to): \Psr\Http\Message\ResponseInterface => $this->request('POST', "$this->base/assignments", $lead, ['course' => $course, 'mandatory' => false] + $to);
        foreach (['the whole company' => ['target' => 'company'], 'a person outside' => ['target' => 'user', 'user' => $moussa], 'another team' => ['target' => 'team', 'team' => (string) $this->otherTeam()]] as $case => $to) {
            $refused = $assign($to);
            self::assertSame([422, 'invalid_assignment'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null], $case);
        }
        self::assertSame(201, $assign(['target' => 'team', 'team' => $this->team])->getStatusCode());
        self::assertSame(201, $assign(['target' => 'user', 'user' => $awa])->getStatusCode());

        // The admin's assignments: that of the team is theirs to change; that of the company is out of reach.
        $company = $this->json($this->request('POST', "$this->base/assignments", $this->c->admin, ['course' => $course, 'target' => 'company', 'mandatory' => false]))['data']['id'];
        $outside = $this->json($this->request('POST', "$this->base/assignments", $this->c->admin, ['course' => $course, 'target' => 'user', 'user' => $moussa, 'mandatory' => false]))['data']['id'];
        $list = $this->json($this->request('GET', "$this->base/assignments", $lead))['data'];
        self::assertSame([['user', $awa], ['team', $this->team]], array_map(static fn(array $a): array => [$a['target'], $a['team']['id'] ?? $a['user']['id']], $list), 'the latest first');
        self::assertSame(200, $this->request('PATCH', "$this->base/assignments/{$list[1]['id']}", $lead, ['mandatory' => true, 'due_on' => date('Y-m-d', strtotime('+7 days'))])->getStatusCode());
        foreach ([$company, $outside] as $id) {
            self::assertSame(404, $this->request('PATCH', "$this->base/assignments/$id", $lead, ['mandatory' => false])->getStatusCode());
            self::assertSame(404, $this->request('DELETE', "$this->base/assignments/$id", $lead)->getStatusCode());
        }
        self::assertCount(4, $this->json($this->request('GET', "$this->base/assignments", $this->c->creator))['data'], 'the creator sees all');
    }

    private function otherTeam(): string
    {
        $made = $this->json($this->request('POST', "$this->base/teams", $this->c->admin, ['name' => 'Equipe B']));

        return (string) $made['id'];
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
}
