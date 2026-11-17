<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * The moderation of the whole platform (lot 6, palier 7, PR 2): the super-admin alone reads the reports of every
 * company, those left more than 7 days marked; hides, keeps or restores as « la plateforme », whose name the
 * company never reads; a course on sale is reported from the shop window by anyone, 5 times an hour at most, and
 * only the super-admin sees it, keeps it on sale or withdraws it; the journal keeps every gesture.
 */
final class PlatformModerationTest extends AgentTestCase
{
    private UserEntity $root;
    private string $base;
    private string $course = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->em()->flush();
    }

    public function testTheSuperAdminModeratesEveryCompanyAsThePlatform(): void
    {
        $ours = $this->reportedQuestion($this->c, 'Achetez mes chaussures');
        $other = $this->company('autre');
        $theirs = $this->reportedQuestion($other, 'Une question');
        // Ours waits since 8 days: the company has let it wait.
        $this->connection()->executeStatement("UPDATE content_report SET created_at = created_at - 8 * 86400 WHERE kind = 'question' AND item_id = UUID_TO_BIN(?)", [$ours]);

        // The super-admin alone.
        self::assertSame(401, $this->request('GET', '/admin/api/moderation', $this->c->owner)->getStatusCode());
        self::assertSame(401, $this->request('POST', "/admin/api/moderation/question/$theirs/hide", $other->owner, ['reason' => 'Moi'])->getStatusCode());

        // Every company, the oldest report first, the late one marked.
        $queue = $this->json($this->request('GET', '/admin/api/moderation', $this->root))['data'];
        self::assertSame([[$ours, 'Societe agent', true], [$theirs, 'Societe autre', false]], array_map(static fn(array $i): array => [$i['id'], $i['company'], $i['late']], $queue['reported']));
        self::assertSame(7, $queue['late_days']);

        // Hidden, with a reason, as the platform: the company reads « la plateforme », not the name.
        self::assertSame(422, $this->request('POST', "/admin/api/moderation/question/$ours/hide", $this->root, [])->getStatusCode(), 'a reason is asked');
        $queue = $this->json($this->request('POST', "/admin/api/moderation/question/$ours/hide", $this->root, ['reason' => 'Publicité']))['data'];
        self::assertSame([$theirs], array_column($queue['reported'], 'id'));
        $company = $this->json($this->request('GET', "$this->base/moderation", $this->c->creator))['data'];
        self::assertSame([], $company['reported'], 'closed for the company too');
        self::assertSame([['hide', null, true, 'Publicité']], array_map(static fn(array $h): array => [$h['action'], $h['by'], $h['platform'], $h['reason']], $company['hidden'][0]['history']));
        self::assertSame([['Test Person', 1]], array_map(static fn(array $r): array => [$r['by_name'], (int) $r['by_platform']], $this->connection()->fetchAllAssociative('SELECT by_name, by_platform FROM moderation_log')), 'the platform knows who');

        // Restored; kept; the journal reads them all, the latest first, with who of the platform did it.
        $this->request('POST', "/admin/api/moderation/question/$ours/restore", $this->root, []);
        $queue = $this->json($this->request('POST', "/admin/api/moderation/question/$theirs/keep", $this->root, []))['data'];
        self::assertSame([[], []], [$queue['reported'], $queue['hidden']]);
        self::assertSame(
            [['keep', 'Societe autre', true], ['restore', 'Societe agent', true], ['hide', 'Societe agent', true]],
            array_map(static fn(array $g): array => [$g['action'], $g['company'], $g['platform']], $queue['journal']),
        );
        self::assertSame('Insérer un tableau', $queue['journal'][0]['course']);

        // A company still moderates only its own.
        self::assertSame(422, $this->request('POST', "/api/workspaces/{$other->id()}/moderation/question/$ours/hide", $other->creator, ['reason' => 'Intrus'])->getStatusCode());
    }

    public function testACourseOnSaleReportedFromTheShopWindow(): void
    {
        $listing = $this->onSale();
        $report = "/api/market/courses/$listing/report";
        $buyer = $this->user('acheteur@example.test');
        $this->em()->flush();

        // Anyone, signed in or not, with a reason of a course; once a signed-in person.
        self::assertSame([422, 'invalid_report'], [($r = $this->request('POST', $report, null, ['reason' => 'spam']))->getStatusCode(), $this->json($r)['code'] ?? null], 'a reason of a message');
        self::assertSame(204, $this->request('POST', $report, null, ['reason' => 'misleading', 'note' => 'Rien sur Word.'])->getStatusCode());
        self::assertSame(204, $this->request('POST', $report, $buyer, ['reason' => 'rights'])->getStatusCode());
        self::assertSame(204, $this->request('POST', $report, $buyer, ['reason' => 'other'])->getStatusCode(), 'twice: once is kept');
        self::assertSame(422, $this->request('POST', '/api/market/courses/' . Uuid::uuid7() . '/report', null, ['reason' => 'other'])->getStatusCode(), 'not on sale');
        // Five an hour from one connection.
        $held = $this->request('POST', $report, null, ['reason' => 'other']);
        self::assertSame([429, 'too_many_reports'], [$held->getStatusCode(), $this->json($held)['code'] ?? null]);

        // The company does not see them; the super-admin does, with a visitor with no name.
        self::assertSame([], $this->json($this->request('GET', "$this->base/moderation", $this->c->creator))['data']['reported']);
        $queue = $this->json($this->request('GET', '/admin/api/moderation', $this->root))['data'];
        self::assertSame([[$listing, 'Societe agent', 'live', 'Insérer un tableau']], array_map(static fn(array $i): array => [$i['id'], $i['company'], $i['status'], $i['course']['title']], $queue['listings']));
        self::assertSame([['misleading', null, 'Rien sur Word.'], ['rights', 'Test P.', null]], array_map(static fn(array $r): array => [$r['reason'], $r['by'], $r['note']], $queue['listings'][0]['reports']));

        // Withdrawn, with a reason for the company: out of the shop window; the reports closed; in the journal.
        self::assertSame(422, $this->request('POST', "/admin/api/moderation/listing/$listing/withdraw", $this->root, [])->getStatusCode(), 'a reason is asked');
        $queue = $this->json($this->request('POST', "/admin/api/moderation/listing/$listing/withdraw", $this->root, ['reason' => 'Trompeuse']))['data'];
        self::assertSame([], $queue['listings']);
        self::assertSame(['listing', 'withdraw', 'Trompeuse', 'Insérer un tableau'], [$queue['journal'][0]['kind'], $queue['journal'][0]['action'], $queue['journal'][0]['reason'], $queue['journal'][0]['course']]);
        self::assertSame(404, $this->request('GET', "/api/market/courses/$listing", null)->getStatusCode());
        $sale = $this->json($this->request('GET', "$this->base/courses/{$this->course}/listing", $this->c->creator))['data'];
        self::assertSame(['withdrawn', 'Trompeuse'], [$sale['status'], $sale['reason']]);
    }

    /** A published course of one text lesson in that company, a question of its learner, reported by its owner. */
    private function reportedQuestion(Company $company, string $title): string
    {
        $base = "/api/workspaces/{$company->id()}";
        $course = $this->json($this->request('POST', "$base/courses", $company->creator, ['title' => 'Insérer un tableau']))['data'];
        $made = $this->json($this->request('POST', "$base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $company->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data'];
        $this->request('PATCH', "$base/courses/{$course['id']}", $company->creator, ['status' => 'published']);
        $this->request('POST', "$base/catalogue/{$course['id']}/enrollment", $company->learner);
        $question = $this->json($this->request('POST', "$base/catalogue/{$course['id']}/questions", $company->learner, ['title' => $title, 'lesson' => $made['sections'][0]['lessons'][0]['id']]))['data'];
        self::assertSame(204, $this->request('POST', "$base/catalogue/{$course['id']}/reports", $company->owner, ['kind' => 'question', 'item' => $question['id'], 'reason' => 'spam'])->getStatusCode());

        return $question['id'];
    }

    /** A course of two text lessons put on sale and online; its sheet of sale. */
    private function onSale(): string
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Insérer un tableau']))['data'];
        $this->course = $course['id'];
        $path = "$this->base/courses/{$course['id']}";
        $section = "$path/sections/{$course['sections'][0]['id']}/lessons";
        $this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        self::assertSame(200, $this->request('PATCH', $path, $this->c->creator, ['status' => 'published'])->getStatusCode());
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$path/listing", $this->c->creator, ['price' => 15000, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sheet = $this->json($this->request('POST', "$path/listing/submit", $this->c->owner))['data']['id'];
        self::assertSame(200, $this->request('POST', "/admin/api/market/listings/$sheet/approve", $this->root, [])->getStatusCode());

        return $sheet;
    }
}
