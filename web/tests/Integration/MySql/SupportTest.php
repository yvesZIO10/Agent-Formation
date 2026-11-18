<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use ReflectionProperty;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * The support (lot 6, palier 7, PR 6): the super-admin alone opens a company, with a reason, to read its courses,
 * its teams and its tracking; each opening goes to the signed ledger first, and nothing is shown without it; the
 * support writes nothing else; the company reads when and why, signed « the platform »; the ledger is read on
 * screen, filtered, named again, and its chain checked.
 */
final class SupportTest extends AgentTestCase
{
    private UserEntity $root;
    private string $support;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->em()->flush();
        $this->support = "/admin/api/workspaces/{$this->c->id()}/support";
    }

    public function testTheSuperAdminAloneOpensACompanyWithAReason(): void
    {
        $ours = $this->course($this->c, 'Insérer un tableau');
        $other = $this->company('autre');
        $theirs = $this->course($other, 'Leur formation');
        $this->request('PUT', "/api/workspaces/{$this->c->id()}/teams/{$this->c->team->getId()}/members/{$this->c->learner->getId()}/lead", $this->c->admin, ['lead' => true]);

        foreach (['owner' => $this->c->owner, 'admin' => $this->c->admin] as $who => $user) {
            self::assertSame(401, $this->request('GET', "$this->support?reason=customer", $user)->getStatusCode(), $who);
        }
        foreach (['' => '', 'free text' => '?reason=Le%20client%20appelle'] as $case => $query) {
            $refused = $this->request('GET', $this->support . $query, $this->root);
            self::assertSame([422, 'invalid_reason'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null], $case);
        }
        self::assertSame(404, $this->request('GET', '/admin/api/workspaces/00000000-0000-7000-8000-000000000000/support?reason=check', $this->root)->getStatusCode());
        self::assertSame([], $this->ledger('support'), 'a refused opening is not written');

        $before = $this->fingerprint();
        $opened = $this->request('GET', "$this->support?reason=customer", $this->root);
        self::assertSame(200, $opened->getStatusCode(), (string) $opened->getBody());
        $view = $this->json($opened)['data'];
        self::assertSame(['customer', (string) $this->c->workspace->getName()->value], [$view['reason'], $view['company']['name']]);
        self::assertSame([$ours], array_column($view['courses'], 'id'), 'its courses, not those of another company');
        self::assertNotContains($theirs, array_column($view['courses'], 'id'));
        self::assertSame([(string) $this->c->team->getId()], array_column($view['teams'], 'id'));
        self::assertSame([(string) $this->c->learner->getId()], $view['teams'][0]['leads']);
        self::assertSame('company', $view['tracking']['scope']);
        self::assertContains((string) $this->c->learner->getId(), array_column($view['tracking']['people'], 'id'));
        self::assertSame([null], array_unique(array_column($view['tracking']['people'], 'email')), 'no e-mail');
        self::assertSame($before, $this->fingerprint(), 'the support writes nothing but the ledger');

        // Read only: the company's own routes stay closed to the super-admin.
        self::assertContains($this->request('POST', "/api/workspaces/{$this->c->id()}/courses", $this->root, ['title' => 'Par le support'])->getStatusCode(), [403, 404]);
        self::assertContains($this->request('GET', "/api/workspaces/{$this->c->id()}/tracking", $this->root)->getStatusCode(), [403, 404]);

        // The ledger: the opening, by whom, of which company, why.
        $entry = $this->ledger('support')[0];
        self::assertSame(['support.workspace.opened', 'success', 'admin', 'Test Person', (string) $this->c->id(), ['reason' => 'customer']], [$entry['type'], $entry['outcome'], $entry['actor']['type'], $entry['actor']['name'], $entry['company']['id'] ?? null, $entry['metadata']]);
    }

    public function testNothingIsShownWhenTheLedgerCannotBeWritten(): void
    {
        $audit = $this->service(SecurityAuditTrail::class);
        $keyring = new ReflectionProperty(SecurityAuditTrail::class, 'keyring');
        $kept = $keyring->getValue($audit);
        $keyring->setValue($audit, []);
        try {
            $refused = $this->request('GET', "$this->support?reason=incident", $this->root);
        } finally {
            $keyring->setValue($audit, $kept);
        }
        self::assertSame([503, 'audit_unavailable'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);
        self::assertArrayNotHasKey('data', $this->json($refused));
    }

    public function testTheCompanyReadsWhenAndWhy(): void
    {
        $visits = "/api/workspaces/{$this->c->id()}/support-visits";
        self::assertSame([], $this->json($this->request('GET', $visits, $this->c->owner))['data']);
        $this->request('GET', "$this->support?reason=customer", $this->root);
        $this->request('GET', "$this->support?reason=check", $this->root);

        foreach (['owner' => $this->c->owner, 'admin' => $this->c->admin] as $who => $user) {
            $seen = $this->json($this->request('GET', $visits, $user))['data'];
            self::assertSame(['check', 'customer'], array_column($seen, 'reason'), "$who: the latest first");
            self::assertSame(['at', 'reason'], array_keys($seen[0]), 'when and why, not who');
        }
        foreach (['creator' => $this->c->creator, 'learner' => $this->c->learner] as $who => $user) {
            self::assertSame(403, $this->request('GET', $visits, $user)->getStatusCode(), $who);
        }
        $other = $this->company('autre');
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/support-visits", $other->owner))['data']);
        self::assertContains($this->request('GET', $visits, $other->owner)->getStatusCode(), [403, 404]);
    }

    public function testTheLedgerIsReadFilteredAndChecked(): void
    {
        $other = $this->company('autre');
        $this->request('GET', "$this->support?reason=customer", $this->root);
        $this->request('GET', "/admin/api/workspaces/{$other->id()}/support?reason=incident", $this->root);
        $this->request('PUT', "/api/workspaces/{$this->c->id()}/appearance", $this->c->admin, ['accent' => '#1a5fb4']);

        self::assertSame(401, $this->request('GET', '/admin/api/audit', $this->c->owner)->getStatusCode());
        self::assertSame(401, $this->request('GET', '/admin/api/audit/verify', $this->c->owner)->getStatusCode());

        $ours = $this->json($this->request('GET', "/admin/api/audit?workspace={$this->c->id()}", $this->root));
        self::assertSame(['workspace.appearance.updated', 'support.workspace.opened'], array_column($ours['data'], 'type'), 'this company only, the latest first');
        self::assertSame(['user', 'Test Person'], [$ours['data'][0]['actor']['type'], $ours['data'][0]['actor']['name']]);
        self::assertContains('support', $ours['families']);
        self::assertSame(['incident', 'customer'], array_column(array_column($this->ledger('support'), 'metadata'), 'reason'));

        $today = gmdate('Y-m-d');
        self::assertCount(2, $this->ledger('support', "&from=$today&to=$today"));
        self::assertSame([], $this->ledger('support', '&to=' . gmdate('Y-m-d', strtotime('-1 day'))));
        foreach (['a day' => '?from=18/11/2026', 'a family' => '?family=../', 'a company' => '?workspace=nope', 'a cursor' => '?before=x'] as $case => $query) {
            self::assertSame(422, $this->request('GET', "/admin/api/audit$query", $this->root)->getStatusCode(), $case);
        }

        // One page after the other: the cursor goes back in time.
        $first = $this->json($this->request('GET', '/admin/api/audit?family=support', $this->root))['data'];
        $older = $this->json($this->request('GET', '/admin/api/audit?family=support&before=' . $first[0]['id'], $this->root))['data'];
        self::assertSame([$first[1]['id']], array_column($older, 'id'));

        // The check of the whole chain, as the service gives it (the chain itself: SchemaMigrationTest).
        try {
            $expected = ['ok' => true, 'entries' => $this->service(SecurityAuditTrail::class)->verify()];
        } catch (\RuntimeException $failed) {
            $expected = ['ok' => false, 'reason' => $failed->getMessage()];
        }
        self::assertSame($expected, $this->json($this->request('GET', '/admin/api/audit/verify', $this->root))['data']);
    }

    /** @return list<array<string,mixed>> */
    private function ledger(string $family, string $more = ''): array
    {
        $page = $this->request('GET', "/admin/api/audit?family=$family$more", $this->root);
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());

        return $this->json($page)['data'];
    }

    /**
     * How many rows every table holds, but the ledger and the counters of the requests, and when the courses and
     * the companies were last changed: what an opening must leave as it found it.
     *
     * @return array<string,mixed>
     */
    private function fingerprint(): array
    {
        $db = $this->connection();
        $seen = [];
        foreach ($db->fetchFirstColumn('SHOW TABLES') as $table) {
            if (!str_starts_with((string) $table, 'security_')) {
                $seen[$table] = (int) $db->fetchOne("SELECT COUNT(*) FROM `$table`");
            }
        }
        $seen['course.updated_at'] = $db->fetchOne('SELECT MAX(updated_at) FROM course');
        $seen['workspace.updated_at'] = $db->fetchOne('SELECT MAX(updated_at) FROM workspace');

        return $seen;
    }

    /** A published course of one text lesson, in this company. */
    private function course(Company $company, string $title): string
    {
        $base = "/api/workspaces/{$company->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $company->creator, ['title' => $title]))['data'];
        $this->request('POST', "$base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $company->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $done = $this->request('PATCH', "$base/courses/{$course['id']}", $company->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return $course['id'];
    }
}
