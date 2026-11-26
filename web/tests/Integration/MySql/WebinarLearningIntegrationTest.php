<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\KnowledgeSources;
use Doctrine\DBAL\ParameterType;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use ZipArchive;

/**
 * Lot 10, PR 4 — End-to-end verification of E-Learning LMS integration (`lesson.type = 'webinar'`),
 * automatic chaptered replay + Q&A synthesis (excluding dry-runs & private speaker notes),
 * Qdrant knowledge indexing (`KnowledgeSources`), SCORM 1.2 + xAPI 1.0.3 support,
 * funnel analytics and formula-safe CSV registrant export with strict multi-tenant isolation.
 */
final class WebinarLearningIntegrationTest extends AgentTestCase
{
    public function testWebinarLmsReplayQdrantScormXapiAndAnalyticsEndToEnd(): void
    {
        $owner = $this->c->creator;
        $learner = $this->c->learner;
        $ws = $this->c->workspace;
        $other = $this->company('other-wb-lms');
        $otherOwner = $other->creator;

        $wsId = $this->c->id();
        $otherWsId = $other->id();

        // Enable xAPI on this workspace so lesson & course events enqueue statements.
        $this->connection()->insert('xapi_config', [
            'workspace_id' => $ws->getId()->getValue()->getBytes(),
            'enabled' => 1,
            'endpoint' => 'https://lrs.example.com/xapi',
            'auth_type' => 'bearer',
            'auth_username' => null,
            'auth_secret_encrypted' => 'enc_dummy_secret',
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['workspace_id' => ParameterType::BINARY]);

        // 1. Create webinar with editorial slide + poll + private speaker notes.
        $created = $this->request('POST', "/api/workspaces/{$wsId}/webinars", $owner, [
            'title' => 'Automatiser la facturation B2B',
            'subtitle' => 'Réduisez de 70 % le temps de clôture mensuelle',
            'description' => 'Webinaire pratique avec démo et questions-réponses en direct.',
            'schedule_mode' => 'evergreen',
            'duration_min' => 35,
            'cta' => ['label' => 'Réserver un audit', 'url' => 'https://example.com/audit'],
            'slides' => [
                [
                    'kind' => 'slide',
                    'title' => 'Architecture du flux de facturation',
                    'duration_sec' => 180,
                    'speaker_notes' => 'NOTE PRIVÉE INTERNE NE JAMAIS FUITER DANS LE LMS OU QDRANT',
                    'content' => [
                        'heading' => 'De la commande au rapprochement bancaire',
                        'bullets' => ['Import automatique des bons de commande', 'Relances intelligentes J+7'],
                        'highlight' => 'Zéro ressaisie manuelle',
                    ],
                ],
                [
                    'kind' => 'poll',
                    'title' => 'Votre priorité Q4',
                    'duration_sec' => 90,
                    'speaker_notes' => 'CONFIDENTIEL INTERNE',
                    'content' => [
                        'question' => 'Quel processus souhaitez-vous automatiser en premier ?',
                        'options' => ['Facturation', 'Notes de frais'],
                    ],
                ],
            ],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $webinar = $this->json($created)['data'];
        $wid = (string) $webinar['id'];
        $slug = (string) $webinar['slug'];
        $pollSlideId = (string) $webinar['slides'][1]['id'];

        // Open webinar to registrations.
        $scheduled = $this->request('PATCH', "/api/workspaces/{$wsId}/webinars/{$wid}", $owner, ['status' => 'live']);
        self::assertSame(200, $scheduled->getStatusCode(), (string) $scheduled->getBody());

        // 2. Public registrant with formula-like company name (tests CSV formula neutralization), attendance, poll vote, CTA click & Q&A turns.
        $pubReg = $this->request('POST', "/api/public/webinars/{$slug}/register", null, [
            'first_name' => 'Awa',
            'last_name' => 'Diallo',
            'email' => 'awa.public@prospect.test',
            'company_name' => '=HYPERLINK("https://evil.example","Click")',
        ]);
        self::assertSame(201, $pubReg->getStatusCode(), (string) $pubReg->getBody());
        $pubData = $this->json($pubReg)['data'];
        parse_str((string) parse_url((string) $pubData['live_path'], PHP_URL_QUERY), $qParams);
        $token = (string) ($qParams['token'] ?? '');
        self::assertNotSame('', $token);

        // Attend, vote poll, click CTA, record real Q&A + one dry_run turn that must NOT leak.
        self::assertSame(200, $this->request('GET', "/api/public/webinars/{$slug}/live/state?token={$token}", null)->getStatusCode());
        self::assertSame(200, $this->request('POST', "/api/public/webinars/{$slug}/live/polls/{$pollSlideId}/vote?token={$token}", null, ['option_index' => 0])->getStatusCode());
        self::assertSame(200, $this->request('POST', "/api/public/webinars/{$slug}/cta-click", null, ['token' => $token])->getStatusCode());
        self::assertSame(201, $this->request('POST', "/api/public/webinars/{$slug}/live/turns?token={$token}", null, [
            'kind' => 'participant_q',
            'slide_position' => 1,
            'content' => 'Est-ce compatible avec Sage et Pennylane ?',
        ])->getStatusCode());
        self::assertSame(201, $this->request('POST', "/api/public/webinars/{$slug}/live/turns?token={$token}", null, [
            'kind' => 'presenter_a',
            'slide_position' => 1,
            'content' => 'Oui, les connecteurs natifs synchronisent les écritures comptables avec Sage et Pennylane.',
        ])->getStatusCode());
        self::assertSame(201, $this->request('POST', "/api/workspaces/{$wsId}/webinars/{$wid}/rehearsal/turns", $owner, [
            'kind' => 'participant_q',
            'slide_position' => 1,
            'content' => 'TEST DRY RUN SECRET A EXCLURE',
        ])->getStatusCode());

        // Set watch duration (15 min = 900s) on public registration for avg_duration_min check.
        $this->connection()->executeStatement(
            "UPDATE webinar_registration SET left_at = DATE_ADD(attended_at, INTERVAL 900 SECOND) WHERE webinar_id = ? AND email = 'awa.public@prospect.test'",
            [Uuid::fromString($wid)->getBytes()],
            [ParameterType::BINARY],
        );

        // 3. Create an E-Learning course containing a `webinar` lesson and publish it.
        $courseRes = $this->request('POST', "/api/workspaces/{$wsId}/courses", $owner, ['title' => 'Parcours Finance Automatisée']);
        self::assertSame(201, $courseRes->getStatusCode(), (string) $courseRes->getBody());
        $courseData = $this->json($courseRes)['data'];
        $courseId = (string) $courseData['id'];
        $sectionId = (string) $courseData['sections'][0]['id'];

        // Cross-tenant webinar injection into course MUST fail (422).
        $badLesson = $this->request('POST', "/api/workspaces/{$otherWsId}/courses", $otherOwner, ['title' => 'Autre cours']);
        $otherCourseData = $this->json($badLesson)['data'];
        $crossTenant = $this->request('POST', "/api/workspaces/{$otherWsId}/courses/{$otherCourseData['id']}/sections/{$otherCourseData['sections'][0]['id']}/lessons", $otherOwner, [
            'type' => 'webinar',
            'title' => 'Vol de webinaire',
            'webinar_id' => $wid,
        ]);
        self::assertSame(422, $crossTenant->getStatusCode());

        // Valid webinar lesson in owner's course (auto-inherits title when empty).
        $addedLesson = $this->request('POST', "/api/workspaces/{$wsId}/courses/{$courseId}/sections/{$sectionId}/lessons", $owner, [
            'type' => 'webinar',
            'webinar_id' => $wid,
        ]);
        self::assertSame(201, $addedLesson->getStatusCode(), (string) $addedLesson->getBody());
        $lessonData = $this->json($addedLesson)['data']['sections'][0]['lessons'][0];
        $lessonId = (string) $lessonData['id'];
        self::assertSame('webinar', $lessonData['type']);
        self::assertSame($wid, $lessonData['webinar_id']);
        self::assertSame('Automatiser la facturation B2B', $lessonData['title']);
        self::assertStringNotContainsString('NOTE PRIVÉE INTERNE', json_encode($lessonData, JSON_THROW_ON_ERROR));

        // Duplicate course preserves webinar link.
        $dupRes = $this->request('POST', "/api/workspaces/{$wsId}/courses/{$courseId}/duplicate", $owner);
        self::assertSame(201, $dupRes->getStatusCode(), (string) $dupRes->getBody());
        self::assertSame($wid, $this->json($dupRes)['data']['sections'][0]['lessons'][0]['webinar_id']);

        // Publish course.
        $pubCourse = $this->request('PATCH', "/api/workspaces/{$wsId}/courses/{$courseId}", $owner, ['status' => 'published']);
        self::assertSame(200, $pubCourse->getStatusCode(), (string) $pubCourse->getBody());

        // 4. Learner views published course in catalogue & registers in 1 click from the LMS!
        $catBefore = $this->request('GET', "/api/workspaces/{$wsId}/catalogue/{$courseId}", $learner);
        self::assertSame(200, $catBefore->getStatusCode(), (string) $catBefore->getBody());
        self::assertFalse($this->json($catBefore)['data']['sections'][0]['lessons'][0]['webinar']['registered']);

        $lmsReg = $this->request('POST', "/api/workspaces/{$wsId}/catalogue/{$courseId}/lessons/{$lessonId}/webinar/register", $learner);
        self::assertSame(201, $lmsReg->getStatusCode(), (string) $lmsReg->getBody());
        $lmsRegPayload = $this->json($lmsReg);
        self::assertStringStartsWith("/w/{$slug}/live?token=", (string) $lmsRegPayload['data']['live_path']);
        self::assertTrue($lmsRegPayload['course']['enrolled']);
        self::assertTrue($lmsRegPayload['course']['sections'][0]['lessons'][0]['webinar']['registered']);

        // 5. Publish chaptered replay + Q&A synthesis -> transitions webinar to `ended` and invalidates Qdrant.
        $this->connection()->insert('knowledge_course', [
            'course_id' => Uuid::fromString($courseId)->getBytes(),
            'workspace_id' => $ws->getId()->getValue()->getBytes(),
            'indexed_at' => gmdate('Y-m-d H:i:s'),
            'checked_at' => gmdate('Y-m-d H:i:s'),
        ], ['course_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);

        $replayRes = $this->request('POST', "/api/workspaces/{$wsId}/webinars/{$wid}/replay", $owner);
        self::assertSame(200, $replayRes->getStatusCode(), (string) $replayRes->getBody());
        $replayed = $this->json($replayRes)['data'];
        self::assertSame('ended', $replayed['status']);
        self::assertTrue($replayed['has_replay']);
        self::assertCount(2, $replayed['replay']['chapters']);
        self::assertCount(1, $replayed['replay']['qa']);
        self::assertStringContainsString('Pennylane', (string) $replayed['replay']['qa'][0]['answer']);
        self::assertStringNotContainsString('TEST DRY RUN SECRET', json_encode($replayed['replay'], JSON_THROW_ON_ERROR));
        self::assertSame(1, $replayed['replay']['polls'][0]['options'][0]['votes']);

        // Qdrant tracking row was invalidated so Cron re-indexes the course immediately.
        self::assertFalse($this->connection()->fetchOne(
            'SELECT 1 FROM knowledge_course WHERE course_id = ?',
            [Uuid::fromString($courseId)->getBytes()],
            [ParameterType::BINARY],
        ));

        // 6. KnowledgeSources emits webinar & webinar_qa chunks without leaking private speaker_notes.
        $courseEntity = $this->entityManager()->find(CourseEntity::class, new Id($courseId));
        self::assertInstanceOf(CourseEntity::class, $courseEntity);
        /** @var KnowledgeSources $sources */
        $sources = $this->service(KnowledgeSources::class);
        /** @var WorkspaceScope $scope */
        $scope = $this->service(WorkspaceScope::class);
        $chunks = $scope->within($ws, static fn(): array => $sources->of($courseEntity));
        $chunkKinds = array_column($chunks, 'kind');
        $allBody = implode("\n", array_column($chunks, 'body'));
        self::assertContains('webinar', $chunkKinds);
        self::assertContains('webinar_qa', $chunkKinds);
        self::assertStringContainsString('Pennylane', $allBody);
        self::assertStringNotContainsString('NOTE PRIVÉE INTERNE', $allBody);

        // 7. Learner completes the webinar lesson -> completes course + enqueues xAPI `meeting` statements.
        $doneRes = $this->request('PUT', "/api/workspaces/{$wsId}/catalogue/{$courseId}/lessons/{$lessonId}/progress", $learner, ['completed' => true]);
        self::assertSame(200, $doneRes->getStatusCode(), (string) $doneRes->getBody());
        self::assertTrue($this->json($doneRes)['data']['completed']);

        $xapiRows = $this->connection()->fetchAllAssociative(
            'SELECT verb, payload FROM xapi_outbox WHERE workspace_id = ? ORDER BY created_at ASC',
            [$ws->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $verbs = array_column($xapiRows, 'verb');
        self::assertContains('experienced', $verbs);
        self::assertContains('completed', $verbs);
        $allXapiJson = implode("\n", array_column($xapiRows, 'payload'));
        self::assertStringContainsString('http://adlnet.gov/expapi/activities/meeting', $allXapiJson);

        // 8. SCORM 1.2 export includes webinar chapters and Q&A synthesis.
        $scormRes = $this->request('GET', "/api/workspaces/{$wsId}/courses/{$courseId}/export/scorm?media=linked", $owner);
        self::assertSame(200, $scormRes->getStatusCode(), (string) $scormRes->getBody());
        $tmpZip = tempnam(sys_get_temp_dir(), 'wb_scorm_');
        self::assertIsString($tmpZip);
        file_put_contents($tmpZip, (string) $scormRes->getBody());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($tmpZip) === true);
        $courseJson = (string) $zip->getFromName('course-data.json');
        $indexHtml = (string) $zip->getFromName('index.html');
        $zip->close();
        @unlink($tmpZip);
        self::assertStringContainsString('"type": "webinar"', $courseJson);
        self::assertStringContainsString('Pennylane', $courseJson);
        self::assertStringContainsString("l.type === 'webinar'", $indexHtml);

        // 9. Funnel analytics & formula-safe CSV export + multi-tenant isolation.
        $analyticsRes = $this->request('GET', "/api/workspaces/{$wsId}/webinars/{$wid}/analytics", $owner);
        self::assertSame(200, $analyticsRes->getStatusCode(), (string) $analyticsRes->getBody());
        $analytics = $this->json($analyticsRes)['data'];
        self::assertSame(2, $analytics['metrics']['registrations']); // 1 public + 1 LMS (dry_run excluded)
        self::assertSame(1, $analytics['metrics']['attendees']);
        self::assertEquals(50.0, $analytics['metrics']['show_up_rate']);
        self::assertEquals(15.0, $analytics['metrics']['avg_duration_min']);
        self::assertSame(1, $analytics['metrics']['questions_count']);
        self::assertSame(1, $analytics['metrics']['cta_clicks']);
        self::assertEquals(100.0, $analytics['metrics']['cta_rate']);

        $csvRes = $this->request('GET', "/api/workspaces/{$wsId}/webinars/{$wid}/registrants.csv", $owner);
        self::assertSame(200, $csvRes->getStatusCode(), (string) $csvRes->getBody());
        self::assertStringContainsString('text/csv', $csvRes->getHeaderLine('Content-Type'));
        $csvBody = (string) $csvRes->getBody();
        self::assertStringContainsString('awa.public@prospect.test', $csvBody);
        self::assertStringContainsString("'=HYPERLINK(", $csvBody);

        // Cross-tenant isolation on analytics & CSV.
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$otherWsId}/webinars/{$wid}/analytics", $otherOwner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$otherWsId}/webinars/{$wid}/registrants.csv", $otherOwner)->getStatusCode());

        // Deleting webinar cleanly unlinks lesson.webinar_id without breaking course.
        self::assertSame(200, $this->request('DELETE', "/api/workspaces/{$wsId}/webinars/{$wid}", $owner)->getStatusCode());
        $unlinked = $this->connection()->fetchOne(
            'SELECT webinar_id FROM lesson WHERE id = ?',
            [Uuid::fromString($lessonId)->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertNull($unlinked);
    }
}
