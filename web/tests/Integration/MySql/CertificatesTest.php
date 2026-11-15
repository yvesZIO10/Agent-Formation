<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Learning\Application\Certificates;

/**
 * The certificates (lot 6, palier 4, PR 5): one per course finished and one per path complete, delivered once,
 * printed by the worker into a PDF that only its holder and who manages the company read; the public page says
 * valid or revoked, the name, the course and the date; the template of the company, and the other company.
 */
final class CertificatesTest extends AgentTestCase
{
    private string $base;
    /** @var array<string,string> */
    private array $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->worker = ['Authorization' => 'Bearer ' . trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')))];
    }

    public function testACourseAndAPathFinishedGiveCertificatesPrintedOnceAndCheckedInPublic(): void
    {
        [$first, $firstLesson] = $this->course('Insérer un tableau');
        [$second, $secondLesson] = $this->course('Mettre en forme');
        $path = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Bien démarrer avec Word']))['data']['id'];
        $this->request('PUT', "$this->base/paths/$path/courses", $this->c->creator, ['courses' => [$first, $second]]);
        self::assertSame(200, $this->request('PATCH', "$this->base/paths/$path", $this->c->creator, ['status' => 'published'])->getStatusCode());

        // One course finished: its certificate, delivered once, and the bell.
        $this->finish($first, $firstLesson);
        self::assertSame(1, $this->service(Certificates::class)->deliver());
        self::assertSame(0, $this->service(Certificates::class)->deliver(), 'once');
        $mine = $this->json($this->request('GET', "$this->base/certificates/mine", $this->c->learner))['data'];
        self::assertSame([['course', 'Insérer un tableau', 'pending', false, date('Y-m-d')]], array_map(static fn(array $c): array => [$c['kind'], $c['title'], $c['pdf'], $c['revoked'], $c['completed_on']], $mine));
        self::assertMatchesRegularExpression(Certificates::CODE, $mine[0]['code']);
        self::assertSame(['certificate', 'Insérer un tableau', '/app/certificates'], array_values(array_intersect_key($this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0], array_flip(['kind', 'title', 'href']))));
        self::assertSame([], $this->json($this->request('GET', "$this->base/certificates/mine", $this->c->creator))['data'], 'nothing for who did not finish');

        // The second one: its certificate and the path's, delivered when the person looks, without waiting.
        $this->finish($second, $secondLesson);
        $mine = $this->json($this->request('GET', "$this->base/certificates/mine", $this->c->learner))['data'];
        self::assertEqualsCanonicalizing([['course', 'Insérer un tableau'], ['course', 'Mettre en forme'], ['path', 'Bien démarrer avec Word']], array_map(static fn(array $c): array => [$c['kind'], $c['title']], $mine));
        $byTitle = array_column($mine, null, 'title');
        // The tracking dates the path with its last course (test du palier 4 : the date stayed empty).
        $rows = $this->json($this->request('GET', "$this->base/tracking", $this->c->admin))['data']['rows'];
        $row = array_values(array_filter($rows, static fn(array $r): bool => $r['kind'] === 'path' && $r['id'] === $path))[0];
        self::assertTrue($row['completed']);
        self::assertSame(date('Y-m-d'), date('Y-m-d', (int) $row['completed_at']));
        $certificate = $byTitle['Insérer un tableau'];

        // The worker prints it: the signed page, the one file it may write, the PDF checked in the storage.
        $job = $this->json($this->request('POST', '/api/media-worker/jobs/next', null, '{}', $this->worker));
        self::assertSame([$certificate['id'], 'render', 'certificate.pdf', 'pdf'], [$job['id'], $job['kind'], $job['pages'][0]['name'], $job['pages'][0]['format']]);
        $page = (string) $this->request('GET', $job['pages'][0]['path'], null)->getBody();
        $name = $this->c->learner->getFirstName()->value . ' ' . $this->c->learner->getLastName()->value;
        foreach (['Attestation de réussite', $name, 'Insérer un tableau', $certificate['code'], '/verifier/' . $certificate['code']] as $seen) {
            self::assertStringContainsString(htmlspecialchars($seen, ENT_QUOTES), $page);
        }
        self::assertSame(404, $this->request('GET', str_replace('/certificate?', '/guide?', $job['pages'][0]['path']), null)->getStatusCode(), 'signed for one page only');
        self::assertSame(404, $this->request('GET', substr($job['pages'][0]['path'], 0, -4) . 'beef', null)->getStatusCode(), 'a signature changed');
        self::assertSame(422, $this->request('POST', "/api/media-worker/jobs/{$job['id']}/uploads", null, ['files' => ['guide.pdf']], $this->worker)->getStatusCode());
        self::assertSame(422, $this->request('POST', "/api/media-worker/jobs/{$job['id']}/complete", null, ['files' => ['certificate.pdf']], $this->worker)->getStatusCode(), 'nothing written yet');
        $url = $this->json($this->request('POST', "/api/media-worker/jobs/{$job['id']}/uploads", null, ['files' => ['certificate.pdf']], $this->worker))['urls']['certificate.pdf'];
        (new \GuzzleHttp\Client())->put($url, ['body' => '%PDF-1.7 attestation']);
        self::assertSame(200, $this->request('POST', "/api/media-worker/jobs/{$job['id']}/complete", null, ['files' => ['certificate.pdf']], $this->worker)->getStatusCode());
        self::assertSame(404, $this->request('POST', "/api/media-worker/jobs/{$job['id']}/complete", null, ['files' => ['certificate.pdf']], $this->worker)->getStatusCode(), 'printed once');

        // The PDF: its holder and who manages the company; not a colleague, not the other company.
        $pdf = "$this->base/certificates/{$certificate['id']}/pdf";
        $read = $this->request('GET', $pdf, $this->c->learner);
        self::assertSame(['%PDF-1.7 attestation', 'application/pdf'], [(string) $read->getBody(), $read->getHeaderLine('Content-Type')]);
        self::assertSame(200, $this->request('GET', $pdf, $this->c->admin)->getStatusCode());
        self::assertSame(404, $this->request('GET', $pdf, $this->c->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/certificates/{$byTitle['Mettre en forme']['id']}/pdf", $this->c->learner)->getStatusCode(), 'not printed yet');

        // The public page: valid, the name, the course, the date; nothing else.
        $public = $this->request('GET', '/verifier/' . strtolower($certificate['code']), null);
        $text = (string) $public->getBody();
        self::assertSame(200, $public->getStatusCode());
        foreach (['Attestation valide', htmlspecialchars($name, ENT_QUOTES), 'Insérer un tableau', date('d/m/Y')] as $seen) {
            self::assertStringContainsString($seen, $text);
        }
        self::assertStringNotContainsString((string) $this->c->learner->getEmail()?->value, $text);
        self::assertStringContainsString('Attestation valide', (string) $this->request('GET', '/verifier?code=' . $certificate['code'], null)->getBody(), 'the form at the bottom');
        self::assertSame(404, $this->request('GET', '/verifier/AAAA-BBBB-CCCC', null)->getStatusCode());

        // Revoked, with a reason: the page says so, its holder no longer gets the PDF; restored, valid again.
        $revoke = "$this->base/certificates/{$certificate['id']}/revoke";
        self::assertSame(403, $this->request('POST', $revoke, $this->c->creator, ['reason' => 'Erreur'])->getStatusCode());
        self::assertSame(422, $this->request('POST', $revoke, $this->c->admin, ['reason' => ' '])->getStatusCode());
        $list = $this->json($this->request('POST', $revoke, $this->c->admin, ['reason' => 'Quiz passé par un autre']))['data']['certificates'];
        $revoked = array_column($list, null, 'id')[$certificate['id']];
        self::assertSame([true, 'Quiz passé par un autre'], [$revoked['revoked'], $revoked['revoked_reason']]);
        self::assertStringContainsString('Attestation révoquée', (string) $this->request('GET', '/verifier/' . $certificate['code'], null)->getBody());
        self::assertSame(404, $this->request('GET', $pdf, $this->c->learner)->getStatusCode());
        self::assertSame(200, $this->request('GET', $pdf, $this->c->owner)->getStatusCode());
        self::assertSame(0, $this->service(Certificates::class)->deliver(), 'revoked, never delivered again');
        $this->request('POST', "$this->base/certificates/{$certificate['id']}/restore", $this->c->admin);
        self::assertStringContainsString('Attestation valide', (string) $this->request('GET', '/verifier/' . $certificate['code'], null)->getBody());
    }

    public function testTheTemplateWhoSetsItAndTheOtherCompany(): void
    {
        foreach (['creator' => $this->c->creator, 'learner' => $this->c->learner] as $who => $user) {
            self::assertSame(403, $this->request('GET', "$this->base/certificates", $user)->getStatusCode(), $who);
            self::assertSame(403, $this->request('PUT', "$this->base/certificates/template", $user, ['title' => 'Moi'])->getStatusCode(), $who);
        }
        foreach (['no title' => ['title' => ' '], 'a title too long' => ['title' => str_repeat('a', 121)], 'a sentence as a list' => ['sentence' => ['a']]] as $case => $body) {
            $answer = $this->request('PUT', "$this->base/certificates/template", $this->c->admin, $body);
            self::assertSame([422, 'invalid_certificate'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        self::assertSame(Certificates::defaults(), $this->json($this->request('GET', "$this->base/certificates", $this->c->admin))['data']['template']);

        // Delivered with the template of the day: what is set after does not change it.
        [$course, $lesson] = $this->course('Insérer un tableau');
        $this->finish($course, $lesson);
        $this->service(Certificates::class)->deliver();
        $saved = $this->json($this->request('PUT', "$this->base/certificates/template", $this->c->admin, ['title' => 'Certificat Word', 'signer_name' => '  Yves   Sieni ', 'signer_role' => 'Directeur']))['data']['template'];
        self::assertSame(['title' => 'Certificat Word', 'sentence' => 'a suivi avec succès', 'signer_name' => 'Yves Sieni', 'signer_role' => 'Directeur'], $saved);
        $preview = $this->request('GET', "$this->base/certificates/preview?" . http_build_query(['title' => 'Essai du titre', 'kind' => 'path']), $this->c->admin);
        self::assertStringContainsString('Essai du titre', (string) $preview->getBody());
        self::assertStringContainsString('PARCOURS', (string) $preview->getBody());
        $job = $this->json($this->request('POST', '/api/media-worker/jobs/next', null, '{}', $this->worker));
        $page = (string) $this->request('GET', $job['pages'][0]['path'], null)->getBody();
        self::assertStringContainsString('Attestation de réussite', $page);
        self::assertStringNotContainsString('Certificat Word', $page);

        // The other company sees none of it, and reaches none of it.
        $ours = $this->json($this->request('GET', "$this->base/certificates", $this->c->admin))['data']['certificates'][0];
        $other = $this->company('autre');
        $theirs = $this->json($this->request('GET', "/api/workspaces/{$other->id()}/certificates", $other->admin))['data'];
        self::assertSame([Certificates::defaults(), []], [$theirs['template'], $theirs['certificates']]);
        self::assertSame(404, $this->request('GET', "$this->base/certificates", $other->admin)->getStatusCode());
        self::assertSame(404, $this->request('POST', "/api/workspaces/{$other->id()}/certificates/{$ours['id']}/revoke", $other->admin, ['reason' => 'Non'])->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/certificates/{$ours['id']}/pdf", $other->admin)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/certificates/mine", $other->learner))['data']);
    }

    private function finish(string $course, string $lesson): void
    {
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $done = $this->json($this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]))['data'];
        self::assertTrue($done['completed'], 'finished');
    }

    /** @return array{0: string, 1: string} a published course of one text lesson, and that lesson */
    private function course(string $title): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $made = $this->json($this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data'];
        $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return [$course['id'], $made['sections'][0]['lessons'][0]['id']];
    }
}
