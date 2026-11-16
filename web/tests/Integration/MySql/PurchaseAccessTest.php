<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/**
 * What a purchase of the market place opens (lot 6, palier 6, PR 3): the course bought, and it alone, to its buyer,
 * through the screens of the learner: its lessons, its video and its files, its quizzes, its notes, its review, its
 * certificate; the forum and the announcements only when its sheet opens them. Nothing else of the company: not its
 * other courses, not its catalogue, not its members. Nothing for a buyer who has not paid, nor in another company.
 */
final class PurchaseAccessTest extends AgentTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private string $base;
    private UserEntity $root;
    private UserEntity $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->buyer = new UserEntity(new Email('acheteur@exemple.test'), new FirstName('Awa'), new LastName('Diop'), AccountOrigin::BUYER);
        $this->buyer->verifyEmail($this->buyer->getEmailVerificationToken());
        $this->em()->persist($this->buyer);
        $this->em()->flush();
    }

    public function testTheCourseBoughtOpensToItsBuyerAndNothingElse(): void
    {
        self::assertNull($this->buyer->getCurrentWorkspace(), 'a buyer has no company');
        $sold = $this->onSale('Insérer un tableau');
        $other = $this->onSale('Facturer un client');
        $course = "$this->base/catalogue/{$sold['course']}";
        $media = "$this->base/media/{$sold['video']}";
        $pdf = "$this->base/course-files/{$sold['pdf']}/content";

        // Not paid: nothing.
        foreach ([$course, $media, "$media/key", $pdf, "$this->base/catalogue", "$this->base/certificates/mine"] as $address) {
            self::assertSame(404, $this->request('GET', $address, $this->buyer)->getStatusCode(), "before: $address");
        }
        $this->paid($this->buyer, $sold);

        // Paid: the course, its video, its file, its progress.
        foreach ([$course, "$this->base/media/{$sold['video']}", "$media/key", "$media/hls/master", $pdf, "$course/notes"] as $address) {
            self::assertSame(200, $this->request('GET', $address, $this->buyer)->getStatusCode(), "after: $address");
        }
        self::assertTrue($this->json($this->request('POST', "$course/enrollment", $this->buyer))['data']['enrolled']);
        $lessons = array_column($this->json($this->request('GET', $course, $this->buyer))['data']['sections'][0]['lessons'], 'id');
        self::assertSame(200, $this->request('PUT', "$course/lessons/{$lessons[2]}/progress", $this->buyer, ['completed' => true])->getStatusCode());
        self::assertSame(201, $this->request('POST', "$course/lessons/{$lessons[2]}/notes", $this->buyer, ['body' => 'À revoir'])->getStatusCode());

        // Nothing else of the company: its other course, its video and file, its catalogue, its members, its tracking.
        foreach ([
            "$this->base/catalogue/{$other['course']}", "$this->base/media/{$other['video']}", "$this->base/media/{$other['video']}/key",
            "$this->base/course-files/{$other['pdf']}/content", "$this->base/catalogue", "$this->base/catalogue/paths", "$this->base/members",
            "$this->base/courses", "$this->base/tracking", "$this->base/questions", "$this->base/certificates", "$this->base/notifications",
        ] as $address) {
            self::assertContains($this->request('GET', $address, $this->buyer)->getStatusCode(), [403, 404], $address);
        }
        self::assertSame(404, $this->request('POST', "$this->base/catalogue/{$other['course']}/enrollment", $this->buyer)->getStatusCode());

        // Another buyer who has not paid, and another company, reach nothing.
        $stranger = new UserEntity(new Email('autre@exemple.test'), new FirstName('Ali'), new LastName('Ba'), AccountOrigin::BUYER);
        $this->em()->persist($stranger);
        $this->em()->flush();
        self::assertSame(404, $this->request('GET', $course, $stranger)->getStatusCode());
        $theirs = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$theirs->id()}/catalogue/{$sold['course']}", $this->buyer)->getStatusCode());

        // My purchases.
        $mine = $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'];
        self::assertSame([['Insérer un tableau', $sold['course'], $this->c->id(), 'Societe agent', false]], array_map(static fn(array $i): array => [$i['title'], $i['course_id'], $i['workspace_id'], $i['company'], $i['community_open']], $mine));
    }

    public function testTheForumAndTheAnnouncementsFollowTheSheetAndTheReviewsAreTheBuyers(): void
    {
        $sold = $this->onSale('Insérer un tableau');
        $this->paid($this->buyer, $sold);
        $course = "$this->base/catalogue/{$sold['course']}";
        $this->request('POST', "$this->base/courses/{$sold['course']}/announcements", $this->c->creator, ['title' => 'Bienvenue', 'body' => 'Bonjour à tous.']);
        $this->request('POST', "$course/enrollment", $this->buyer);
        $this->request('POST', "$course/enrollment", $this->c->learner);

        // Closed by the sheet: no forum, no announcement.
        self::assertSame(404, $this->request('GET', "$course/questions", $this->buyer)->getStatusCode());
        self::assertSame(404, $this->request('POST', "$course/questions", $this->buyer, ['title' => 'Une question ?', 'body' => 'Laquelle ?'])->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "$course/announcements", $this->buyer))['data']);
        self::assertCount(1, $this->json($this->request('GET', "$course/announcements", $this->c->learner))['data'], 'the employees read them');

        // Opened: both.
        $this->connection()->executeStatement('UPDATE listing SET community_open = 1 WHERE course_id = ?', [Uuid::fromString($sold['course'])->getBytes()], [ParameterType::BINARY]);
        self::assertSame(200, $this->request('GET', "$course/questions", $this->buyer)->getStatusCode());
        self::assertCount(1, $this->json($this->request('GET', "$course/announcements", $this->buyer))['data']);

        // A review each; the buyer and the shop window read the buyers' only.
        $lessons = array_column($this->json($this->request('GET', $course, $this->buyer))['data']['sections'][0]['lessons'], 'id');
        foreach ([$this->buyer, $this->c->learner] as $who) {
            $this->request('PUT', "$course/lessons/{$lessons[2]}/progress", $who, ['completed' => true]);
        }
        self::assertSame(200, $this->request('PUT', "$course/reviews", $this->buyer, ['rating' => 5, 'body' => 'Très clair.'])->getStatusCode());
        self::assertSame(200, $this->request('PUT', "$course/reviews", $this->c->learner, ['rating' => 1, 'body' => 'Avis interne.'])->getStatusCode());
        self::assertSame(['Très clair.'], array_column($this->json($this->request('GET', "$course/reviews", $this->buyer))['data']['reviews'], 'body'));
        self::assertCount(2, $this->json($this->request('GET', "$course/reviews", $this->c->learner))['data']['reviews'], 'inside, every review');
        $page = "/api/market/courses/{$sold['listing']}";
        self::assertSame(['Très clair.'], array_column($this->json($this->request('GET', "$page/reviews", null))['data']['reviews'], 'body'));
        $shown = $this->json($this->request('GET', $page, $this->buyer))['data'];
        self::assertSame([['average' => 5, 'count' => 1], true], [$shown['rating'], $shown['bought']]);
        self::assertFalse($this->json($this->request('GET', $page, null))['data']['bought']);
    }

    public function testTheBuyerGetsTheCertificate(): void
    {
        $sold = $this->onSale('Insérer un tableau');
        $this->paid($this->buyer, $sold);
        $course = "$this->base/catalogue/{$sold['course']}";
        $this->request('POST', "$course/enrollment", $this->buyer);
        $lessons = array_column($this->json($this->request('GET', $course, $this->buyer))['data']['sections'][0]['lessons'], 'id');
        foreach (array_slice($lessons, 1) as $lesson) {
            $this->request('PUT', "$course/lessons/$lesson/progress", $this->buyer, ['completed' => true]);
        }
        $this->request('PUT', "$course/lessons/{$lessons[0]}/progress", $this->buyer, ['position_ms' => 9000]);

        $certificates = $this->json($this->request('GET', "$this->base/certificates/mine", $this->buyer))['data'];
        self::assertSame(['Insérer un tableau'], array_column($certificates, 'title'));
        $mine = $this->json($this->request('GET', '/api/market/purchases', $this->buyer))['data'][0];
        self::assertTrue($mine['completed']);
        self::assertSame([$certificates[0]['id'], 'pending'], [$mine['certificate']['id'], $mine['certificate']['pdf']], 'printed by the worker next');

        // Printed, its PDF is handed to its buyer, and to nobody else.
        $this->connection()->executeStatement("UPDATE certificate SET pdf = 'ready'");
        $this->service(\Agent\Infrastructure\MediaStore::class)->put(sprintf('media/%s/certificates/%s.pdf', $this->c->id(), $mine['certificate']['id']), self::PDF, 'application/pdf');
        $pdf = "$this->base/certificates/{$mine['certificate']['id']}/pdf";
        $mine = $this->request('GET', $pdf, $this->buyer);
        self::assertSame([200, 'application/pdf'], [$mine->getStatusCode(), $mine->getHeaderLine('Content-Type')]);
        self::assertSame(404, $this->request('GET', $pdf, $this->c->learner)->getStatusCode());
    }

    /**
     * A course of a tutorial, a PDF and a text, published and put online on the market place.
     *
     * @return array{course: string, listing: string, video: string, pdf: string}
     */
    private function onSale(string $title): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = "$path/sections/{$course['sections'][0]['id']}/lessons";
        $video = $this->readyVideo();
        $this->request('POST', $section, $this->c->creator, ['type' => 'tutorial', 'request_id' => $video['request']]);
        $pdf = $this->send('document', "$title.pdf", self::PDF . $title);
        $this->request('POST', $section, $this->c->creator, ['type' => 'document', 'file_id' => $pdf]);
        $this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$path/listing", $this->c->creator, ['price' => 15000, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sent = $this->json($this->request('POST', "$path/listing/submit", $this->c->owner))['data'];
        self::assertSame(200, $this->request('POST', "/admin/api/market/listings/{$sent['id']}/approve", $this->root, [])->getStatusCode());

        return ['course' => $course['id'], 'listing' => $sent['id'], 'video' => $video['asset'], 'pdf' => $pdf];
    }

    /** @param array{course: string, listing: string} $sold */
    private function paid(UserEntity $buyer, array $sold): void
    {
        $id = Uuid::uuid7();
        $db = $this->connection();
        $db->insert('purchase', ['id' => $id->getBytes(), 'user_id' => $buyer->getId()->getValue()->getBytes(), 'reference' => 'buy-' . $id, 'status' => 'paid', 'total' => 15000, 'fees' => 525, 'paid_at' => time(), 'created_at' => time()], ['id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        $db->insert('purchase_item', ['id' => Uuid::uuid7()->getBytes(), 'purchase_id' => $id->getBytes(), 'workspace_id' => $this->c->workspace->getId()->getValue()->getBytes(), 'course_id' => Uuid::fromString($sold['course'])->getBytes(), 'listing_id' => Uuid::fromString($sold['listing'])->getBytes(), 'title' => 'Insérer un tableau', 'price' => 15000, 'commission' => 3000, 'fee_share' => 525, 'created_at' => time()], ['id' => ParameterType::BINARY, 'purchase_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY]);
    }

    private function send(string $kind, string $name, string $bytes): string
    {
        $started = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => $kind, 'name' => $name, 'size' => strlen($bytes)]);
        $id = $this->json($started)['data']['id'];
        $this->request('PUT', "$this->base/course-files/$id/parts/1", $this->c->creator, $bytes, ['Content-Type' => 'application/octet-stream']);
        $this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator);

        return $id;
    }
}
