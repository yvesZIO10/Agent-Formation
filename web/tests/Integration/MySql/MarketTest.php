<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * The public shop window (lot 6, palier 6, PR 2), read with no sign-in: only the courses put online, their course
 * published; searched and by category; of a course, its lessons open to all read whole, its video and its files,
 * the others by their title only; nothing of another course, nor of another company, through it.
 */
final class MarketTest extends AgentTestCase
{
    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private string $base;
    private UserEntity $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->em()->flush();
    }

    public function testOnlyTheCoursesOnSaleAreShownSearchedAndByCategory(): void
    {
        $office = $this->category('Bureautique');
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Word', 'parent_id' => $office]);
        $word = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Word'];
        $online = $this->onSale('Insérer un tableau', $word);
        $this->onSale('Facturer un client', $office, approve: false);
        $withdrawn = $this->onSale('Ancienne formation', $office);
        $this->request('POST', "/admin/api/market/listings/{$withdrawn['listing']}/withdraw", $this->root, ['reason' => 'Retirée.']);
        $archived = $this->onSale('Formation archivée', $office);
        $this->request('PATCH', "$this->base/courses/{$archived['course']}", $this->c->creator, ['status' => 'archived']);

        $home = $this->json($this->request('GET', '/api/market', null))['data'];
        self::assertSame(['Bureautique', 'Word'], array_column($home['categories'], 'name'));
        self::assertSame([[$online['listing'], 'Insérer un tableau', 15000, 'Societe agent', 'Word']], array_map(static fn(array $c): array => [$c['id'], $c['title'], $c['price'], $c['company'], $c['category']], $home['courses']), 'online and published only');
        self::assertSame(1, $home['courses'][0]['preview_count']);
        self::assertArrayNotHasKey('workspace_id', $home['courses'][0]);

        $titles = fn(string $query): array => array_column($this->json($this->request('GET', "/api/market?$query", null))['data']['courses'], 'title');
        self::assertSame(['Insérer un tableau'], $titles('q=tableau'));
        self::assertSame(['Insérer un tableau'], $titles('q=Apprendre'), 'the text of the shop window is searched');
        self::assertSame(['Insérer un tableau'], $titles('q=Societe'), 'the company name is searched');
        self::assertSame(['Insérer un tableau'], $titles('q=Bureautique'), 'the parent category name is searched');
        self::assertSame([], $titles('q=%25'), 'a % is a character, not a joker');
        self::assertSame(['Insérer un tableau'], $titles("category=$office"), 'a main category holds its sub-categories');
        self::assertSame(['Insérer un tableau'], $titles("category=$word"));

        // Signed in, the same; a sheet not online is not found.
        self::assertSame(['Insérer un tableau'], array_column($this->json($this->request('GET', '/api/market', $this->c->learner))['data']['courses'], 'title'));
        self::assertSame(404, $this->request('GET', "/api/market/courses/{$withdrawn['listing']}", null)->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/market/courses/{$archived['listing']}", null)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/formations', null)->getStatusCode(), 'the page is drawn with no sign-in');
    }

    public function testOnlyTheLessonsOpenToAllAreRead(): void
    {
        $sale = $this->onSale('Insérer un tableau', $this->category('Bureautique'));
        $page = "/api/market/courses/{$sale['listing']}";
        $course = $this->json($this->request('GET', $page, null))['data'];
        [$tutorial, $document, $text] = $course['sections'][0]['lessons'];
        self::assertSame(['Societe agent', 15000, 'Bureautique', true], [$course['company']['name'], $course['price'], $course['category']['name'], $course['on_sale']]);
        self::assertFalse($course['own_company']);
        self::assertTrue($this->json($this->request('GET', $page, $this->c->learner))['data']['own_company'], 'company members see own_company=true');
        self::assertSame($sale['video'], $tutorial['video_id'], 'open to all: read whole');
        self::assertArrayNotHasKey('request_id', $tutorial);
        self::assertSame(['id' => $document['id'], 'type' => 'document', 'title' => $document['title'], 'duration_ms' => null, 'locked' => true], $document, 'closed: its title only');
        self::assertTrue($text['locked']);

        // The video open to all plays; the file of a closed lesson, and its resource, are not reached.
        $media = "$page/media/{$sale['video']}";
        foreach ([$media, "$media/key", "$media/subtitles", "$media/hls/master", "$media/hls/720p"] as $address) {
            self::assertSame(200, $this->request('GET', $address, null)->getStatusCode(), $address);
        }
        self::assertSame("$media/hls/master", $this->json($this->request('GET', $media, null))['data']['master_url']);
        self::assertSame(404, $this->request('GET', "$media/slides", null)->getStatusCode(), 'the staged documents stay inside');
        foreach (["$page/course-files/{$sale['pdf']}/content", "$page/course-files/{$sale['zip']}/content"] as $address) {
            self::assertSame(404, $this->request('GET', $address, null)->getStatusCode(), $address);
        }

        // The PDF opened to all: read in the page, its resource taken away, the PDF itself kept in the page.
        $this->request('PUT', "$this->base/courses/{$sale['course']}/listing", $this->c->creator, ['preview_lessons' => [$document['id']]]);
        self::assertSame(self::PDF . 'Insérer un tableau', (string) $this->request('GET', "$page/course-files/{$sale['pdf']}/content", null)->getBody());
        self::assertSame(200, $this->request('GET', "$page/course-files/{$sale['zip']}/content", null)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$page/course-files/{$sale['pdf']}/content?download=1", null)->getStatusCode(), 'not let go by its creator');
        self::assertSame(404, $this->request('GET', "$media/key", null)->getStatusCode(), 'the video is closed now');

        // Withdrawn: nothing is read any more.
        $this->request('POST', "/admin/api/market/listings/{$sale['listing']}/withdraw", $this->root, ['reason' => 'Retirée.']);
        foreach ([$page, "$page/course-files/{$sale['pdf']}/content", "$page/logo"] as $address) {
            self::assertSame(404, $this->request('GET', $address, null)->getStatusCode(), $address);
        }
    }

    public function testNothingOfAnotherCourseNorOfAnotherCompany(): void
    {
        $sale = $this->onSale('Insérer un tableau', $this->category('Bureautique'));
        $page = "/api/market/courses/{$sale['listing']}";
        // A video of the same company, in no lesson open to all of this course.
        $loose = $this->readyVideo()['asset'];
        // A video and a file of another company.
        $other = $this->company('autre');
        $theirs = $this->readyVideo($other, $this->paired($other)['token'])['asset'];
        foreach (["$page/media/$loose", "$page/media/$loose/key", "$page/media/$theirs", "$page/media/$theirs/hls/master", "$page/course-files/$theirs/content"] as $address) {
            self::assertSame(404, $this->request('GET', $address, null)->getStatusCode(), $address);
        }
        self::assertSame(200, $this->request('GET', "$page/media/{$sale['video']}/key", null)->getStatusCode());
        self::assertSame(404, $this->request('GET', '/api/market/courses/' . $this->c->id(), null)->getStatusCode(), 'an id of another kind is not a sheet');
    }

    /**
     * A course of a tutorial, a PDF with an attachment, and a text, put on sale at 15 000 F, its tutorial open to
     * all; put online unless asked.
     *
     * @return array{course: string, listing: string, video: string, pdf: string, zip: string}
     */
    private function onSale(string $title, string $category, bool $approve = true): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $this->request('PATCH', $path, $this->c->creator, ['description' => 'Apprendre Word.']);
        $section = "$path/sections/{$course['sections'][0]['id']}/lessons";
        $video = $this->readyVideo();
        $this->request('POST', $section, $this->c->creator, ['type' => 'tutorial', 'request_id' => $video['request']]);
        $pdf = $this->send('document', "$title.pdf", self::PDF . $title);
        $view = $this->json($this->request('POST', $section, $this->c->creator, ['type' => 'document', 'file_id' => $pdf]))['data'];
        $zip = $this->send('attachment', "$title.zip", "PK\x03\x04" . str_repeat("\x00", 40) . $title);
        $this->request('POST', "$path/lessons/{$view['sections'][0]['lessons'][1]['id']}/resources", $this->c->creator, ['file_id' => $zip]);
        $lessons = $this->json($this->request('POST', $section, $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data']['sections'][0]['lessons'];
        $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        $this->request('PUT', "$path/listing", $this->c->creator, ['price' => 15000, 'category' => $category, 'preview_lessons' => [$lessons[0]['id']]]);
        $sent = $this->json($this->request('POST', "$path/listing/submit", $this->c->owner))['data'];
        if ($approve) {
            self::assertSame(200, $this->request('POST', "/admin/api/market/listings/{$sent['id']}/approve", $this->root, [])->getStatusCode());
        }

        return ['course' => $course['id'], 'listing' => $sent['id'], 'video' => $video['asset'], 'pdf' => $pdf, 'zip' => $zip];
    }

    private function category(string $name): string
    {
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => $name]);

        return array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')[$name];
    }

    private function send(string $kind, string $name, string $bytes): string
    {
        $started = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => $kind, 'name' => $name, 'size' => strlen($bytes)]);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['data']['id'];
        $this->request('PUT', "$this->base/course-files/$id/parts/1", $this->c->creator, $bytes, ['Content-Type' => 'application/octet-stream']);
        self::assertSame(200, $this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator)->getStatusCode());

        return $id;
    }
}
