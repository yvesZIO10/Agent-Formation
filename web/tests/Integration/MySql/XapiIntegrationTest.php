<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\Certificates;
use Learning\Application\XapiConnector;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;

/**
 * Lot 9, PR 3 : xAPI (Tin Can) 1.0.3 LRS connector — encrypted credential storage,
 * SSRF / HTTPS validation, role & multi-tenant guards, automatic outbox enqueueing
 * from lessons, quizzes and certificates, Cron dispatch with exponential backoff,
 * and manual retry of failed deliveries.
 */
final class XapiIntegrationTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    private function fakeLrs(FakeGuardedClient $client): void
    {
        $connector = $this->service(XapiConnector::class);
        (new ReflectionProperty(XapiConnector::class, 'http'))->setValue($connector, $client);
    }

    public function testConfigGuardsEncryptionAndSsrfValidation(): void
    {
        // Only company managers (owner/admin) may configure xAPI; learner and creator are refused (403).
        self::assertSame(403, $this->request('GET', "$this->base/integrations/xapi", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('GET', "$this->base/integrations/xapi", $this->c->creator)->getStatusCode());
        self::assertSame(403, $this->request('PUT', "$this->base/integrations/xapi", $this->c->creator, ['enabled' => false])->getStatusCode());

        // Another company cannot read or change our xAPI settings (404).
        $other = $this->company('other-xapi');
        self::assertSame(404, $this->request('GET', "$this->base/integrations/xapi", $other->owner)->getStatusCode());

        // Plain HTTP, localhost, and private IP endpoints are rejected (422).
        foreach ([
            'http://lrs.example.com/xapi',
            'https://localhost/xapi',
            'https://127.0.0.1/xapi',
            'https://169.254.169.254/latest',
            'https://10.0.0.1/xapi',
            'https://user:pass@lrs.example.com/xapi',
        ] as $badUrl) {
            $resp = $this->request('PUT', "$this->base/integrations/xapi", $this->c->owner, [
                'enabled' => true,
                'endpoint' => $badUrl,
                'auth_type' => 'bearer',
                'auth_secret' => 'tok-123',
            ]);
            self::assertSame(422, $resp->getStatusCode(), "Expected 422 for bad URL: $badUrl");
        }

        // Valid HTTPS config saves encrypted secret and never leaks plaintext on GET.
        $saved = $this->request('PUT', "$this->base/integrations/xapi", $this->c->owner, [
            'enabled' => true,
            'endpoint' => 'https://lrs.example.com/xapi/',
            'auth_type' => 'basic',
            'auth_username' => 'key-agent-formation',
            'auth_secret' => 'super-secret-lrs-key',
        ]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $body = (string) $saved->getBody();
        self::assertStringNotContainsString('super-secret-lrs-key', $body);
        $cfg = $this->json($saved)['data']['config'];
        self::assertTrue($cfg['enabled']);
        self::assertSame('https://lrs.example.com/xapi', $cfg['endpoint']);
        self::assertSame('basic', $cfg['auth_type']);
        self::assertSame('key-agent-formation', $cfg['auth_username']);
        self::assertTrue($cfg['has_secret']);

        // Secret stored in DB is encrypted, never plaintext.
        $cipher = (string) $this->connection()->fetchOne('SELECT auth_secret_encrypted FROM xapi_config');
        self::assertNotSame('', $cipher);
        self::assertStringNotContainsString('super-secret-lrs-key', $cipher);

        // Updating without auth_secret preserves the previously encrypted secret.
        $updated = $this->request('PUT', "$this->base/integrations/xapi", $this->c->owner, [
            'enabled' => true,
            'endpoint' => 'https://lrs.example.com/xapi',
            'auth_type' => 'basic',
            'auth_username' => 'key-agent-formation',
        ]);
        self::assertSame(200, $updated->getStatusCode());
        self::assertTrue($this->json($updated)['data']['config']['has_secret']);

        // Connection test hits GET /about with xAPI 1.0.3 + Basic auth header.
        $lrs = new FakeGuardedClient([
            new DiactorosJsonResponse(['version' => ['1.0.3']], 200),
        ]);
        $this->fakeLrs($lrs);
        $testResp = $this->request('POST', "$this->base/integrations/xapi/test", $this->c->owner);
        self::assertSame(200, $testResp->getStatusCode(), (string) $testResp->getBody());
        $testData = $this->json($testResp)['data'];
        self::assertTrue($testData['ok']);
        self::assertSame(200, $testData['http_status']);
        self::assertTrue($testData['config']['last_test_ok']);
        self::assertTrue($lrs->httpsOnly);
        self::assertCount(1, $lrs->requests);
        self::assertSame('https://lrs.example.com/xapi/about', (string) $lrs->requests[0]->getUri());
        self::assertSame('1.0.3', $lrs->requests[0]->getHeaderLine('X-Experience-API-Version'));
        self::assertSame('Basic ' . base64_encode('key-agent-formation:super-secret-lrs-key'), $lrs->requests[0]->getHeaderLine('Authorization'));
    }

    public function testLmsEventsEnqueueValidXapiStatementsAndDispatchWithBackoffAndRetry(): void
    {
        // Build a published course with 1 text lesson + 1 quiz lesson.
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Sécurité Poste']))['data'];
        $courseId = $course['id'];
        $sectionId = $course['sections'][0]['id'];
        $textAdded = $this->request('POST', "$this->base/courses/$courseId/sections/$sectionId/lessons", $this->c->creator, [
            'type' => 'text', 'title' => 'Les bons réflexes', 'body' => 'Verrouillez toujours votre session.',
        ]);
        $textLessonId = $this->json($textAdded)['data']['sections'][0]['lessons'][0]['id'];
        $quizAdded = $this->request('POST', "$this->base/courses/$courseId/sections/$sectionId/lessons", $this->c->creator, [
            'type' => 'quiz', 'title' => 'Quiz Sécurité',
        ]);
        $quizLessonId = $this->json($quizAdded)['data']['sections'][0]['lessons'][1]['id'];
        $savedQuiz = $this->request('PATCH', "$this->base/courses/$courseId/lessons/$quizLessonId", $this->c->creator, [
            'quiz' => [
                'pass_percent' => 80,
                'questions' => [
                    ['type' => 'true_false', 'prompt' => 'Verrouiller son écran est obligatoire.', 'answers' => [true], 'explanation' => 'Oui.'],
                ],
            ],
        ]);
        self::assertSame(200, $savedQuiz->getStatusCode(), (string) $savedQuiz->getBody());
        $quizData = $this->json($this->request('GET', "$this->base/courses/$courseId/lessons/$quizLessonId/quiz", $this->c->creator))['data'];
        $questionId = $quizData['questions'][0]['id'];
        self::assertSame(200, $this->request('PATCH', "$this->base/courses/$courseId", $this->c->creator, ['status' => 'published'])->getStatusCode());

        // When xAPI is disabled, learner actions enqueue zero rows.
        self::assertSame(200, $this->request('PUT', "$this->base/catalogue/$courseId/lessons/$textLessonId/progress", $this->c->learner, ['completed' => false])->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM xapi_outbox'));

        // Enable Bearer xAPI LRS.
        self::assertSame(200, $this->request('PUT', "$this->base/integrations/xapi", $this->c->owner, [
            'enabled' => true,
            'endpoint' => 'https://lrs.acme.test/data/xAPI',
            'auth_type' => 'bearer',
            'auth_secret' => 'bearer-secret-token',
        ])->getStatusCode());

        // 1. Complete text lesson -> enqueues `completed` for text lesson.
        self::assertSame(200, $this->request('PUT', "$this->base/catalogue/$courseId/lessons/$textLessonId/progress", $this->c->learner, ['completed' => true])->getStatusCode());

        // 2. Fail quiz attempt -> enqueues `failed` (score 0).
        $start1 = $this->request('POST', "$this->base/catalogue/$courseId/lessons/$quizLessonId/quiz/attempts", $this->c->learner);
        self::assertSame(200, $start1->getStatusCode(), (string) $start1->getBody());
        $attempt1 = $this->json($start1)['data']['open']['id'];
        $handIn1 = $this->request('POST', "$this->base/catalogue/$courseId/lessons/$quizLessonId/quiz/attempts/$attempt1", $this->c->learner, [
            'answers' => [$questionId => false],
        ]);
        self::assertSame(200, $handIn1->getStatusCode(), (string) $handIn1->getBody());

        // 3. Pass quiz attempt -> enqueues `passed` (score 100), and CatalogueQuizRequestHandler finishes quiz lesson + course -> enqueues lesson `completed` + course `completed`.
        $start2 = $this->request('POST', "$this->base/catalogue/$courseId/lessons/$quizLessonId/quiz/attempts", $this->c->learner);
        $attempt2 = $this->json($start2)['data']['open']['id'];
        $handIn2 = $this->request('POST', "$this->base/catalogue/$courseId/lessons/$quizLessonId/quiz/attempts/$attempt2", $this->c->learner, [
            'answers' => [$questionId => true],
        ]);
        self::assertSame(200, $handIn2->getStatusCode());

        // 4. Issue certificate via Certificates::deliver() -> enqueues `achieved`.
        self::assertSame(1, $this->service(Certificates::class)->deliver());

        // Inspect all queued xAPI statements.
        $rows = $this->connection()->fetchAllAssociative('SELECT verb, payload, status FROM xapi_outbox ORDER BY created_at ASC');
        $verbs = array_column($rows, 'verb');
        self::assertContains('completed', $verbs);
        self::assertContains('failed', $verbs);
        self::assertContains('passed', $verbs);
        self::assertContains('achieved', $verbs);

        $passedRow = array_values(array_filter($rows, static fn(array $r): bool => $r['verb'] === 'passed'))[0];
        $stmt = json_decode((string) $passedRow['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0.3', $stmt['version']);
        self::assertSame('mailto:' . strtolower($this->c->learner->getEmail()->value), $stmt['actor']['mbox']);
        self::assertSame('http://adlnet.gov/expapi/verbs/passed', $stmt['verb']['id']);
        self::assertSame(100, $stmt['result']['score']['raw']);
        self::assertEquals(1.0, $stmt['result']['score']['scaled']);
        self::assertTrue($stmt['result']['success']);

        // 5. Simulate LRS delivery: first statement gets 500 -> scheduled for backoff retry; remaining get 200 -> sent.
        $total = count($rows);
        $answers = [new DiactorosJsonResponse(['error' => 'LRS overloaded'], 500)];
        for ($i = 1; $i < $total; $i++) {
            $answers[] = new DiactorosJsonResponse(['id' => "ok-$i"], 200);
        }
        $lrs = new FakeGuardedClient($answers);
        $this->fakeLrs($lrs);

        $flush = $this->service(XapiConnector::class)->flushOutbox(50);
        self::assertSame($total, $flush['processed']);
        self::assertSame($total - 1, $flush['sent']);
        self::assertSame(1, $flush['retried']);
        self::assertSame(0, $flush['failed']);

        // Verify Bearer header and xAPI version header on dispatched requests.
        self::assertSame('https://lrs.acme.test/data/xAPI/statements', (string) $lrs->requests[0]->getUri());
        self::assertSame('Bearer bearer-secret-token', $lrs->requests[0]->getHeaderLine('Authorization'));
        self::assertSame('1.0.3', $lrs->requests[0]->getHeaderLine('X-Experience-API-Version'));

        // 6. Push the retried row to attempt 4 and make it fail once more -> reaches MAX_ATTEMPTS (5) -> status = failed.
        $this->connection()->executeStatement("UPDATE xapi_outbox SET attempts = 4, next_retry_at = '2000-01-01 00:00:00' WHERE status = 'pending'");
        $lrsFail = new FakeGuardedClient([new DiactorosJsonResponse(['error' => 'still down'], 503)]);
        $this->fakeLrs($lrsFail);
        $flush2 = $this->service(XapiConnector::class)->flushOutbox(50);
        self::assertSame(1, $flush2['failed']);

        // 7. Manual retry endpoint requeues failed statements and flushes them successfully.
        $lrsRecover = new FakeGuardedClient([new DiactorosJsonResponse(['id' => 'recovered'], 200)]);
        $this->fakeLrs($lrsRecover);
        $retryResp = $this->request('POST', "$this->base/integrations/xapi/retry", $this->c->owner);
        self::assertSame(200, $retryResp->getStatusCode(), (string) $retryResp->getBody());
        $retryData = $this->json($retryResp)['data'];
        self::assertSame(1, $retryData['requeued']);
        self::assertSame(1, $retryData['flush']['sent']);
        self::assertSame(0, $retryData['summary']['failed']);
        self::assertSame($total, $retryData['summary']['sent']);
    }
}
