<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use DOMDocument;
use ZipArchive;

/**
 * Lot 9, PR 2 : self-contained ADL SCORM 1.2 ZIP export for published courses,
 * validating XML manifest, bundled assets, quiz data, SCORM runtime calls,
 * embedded vs linked modes, and strict role / multi-tenant guards.
 */
final class ScormExportTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testPublishedCourseExportsValidSelfContainedScorm12Package(): void
    {
        $video = $this->readyVideo();
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Maîtriser Excel Facturation']))['data'];
        $courseId = $course['id'];
        $sectionId = $course['sections'][0]['id'];

        // 1. Add tutorial lesson, text lesson, and quiz lesson with all 4 question types.
        self::assertSame(201, $this->request('POST', "$this->base/courses/$courseId/sections/$sectionId/lessons", $this->c->creator, [
            'type' => 'tutorial', 'request_id' => $video['request'],
        ])->getStatusCode());
        self::assertSame(201, $this->request('POST', "$this->base/courses/$courseId/sections/$sectionId/lessons", $this->c->creator, [
            'type' => 'text', 'title' => 'Points clés', 'body' => 'Vérifier le numéro de facture avant envoi.',
        ])->getStatusCode());
        $quizAdded = $this->request('POST', "$this->base/courses/$courseId/sections/$sectionId/lessons", $this->c->creator, [
            'type' => 'quiz', 'title' => 'Évaluation finale',
        ]);
        self::assertSame(201, $quizAdded->getStatusCode(), (string) $quizAdded->getBody());
        $quizLessonId = $this->json($quizAdded)['data']['sections'][0]['lessons'][2]['id'];

        $quizSaved = $this->request('PATCH', "$this->base/courses/$courseId/lessons/$quizLessonId", $this->c->creator, [
            'quiz' => [
                'pass_percent' => 75,
                'questions' => [
                    ['type' => 'single', 'prompt' => 'Quel bouton crée une facture ?', 'choices' => ['Nouvelle facture', 'Supprimer'], 'answers' => [0], 'explanation' => 'Bouton en haut à gauche.'],
                    ['type' => 'multiple', 'prompt' => 'Champs obligatoires ?', 'choices' => ['Client', 'Montant', 'Couleur'], 'answers' => [0, 1], 'explanation' => 'Client et Montant.'],
                    ['type' => 'true_false', 'prompt' => 'La TVA est calculée automatiquement.', 'answers' => [true], 'explanation' => 'Oui.'],
                    ['type' => 'blank', 'prompt' => 'Saisir le nom du ___ dans le champ.', 'answers' => ['client'], 'explanation' => 'Le client.'],
                ],
            ],
        ]);
        self::assertSame(200, $quizSaved->getStatusCode(), (string) $quizSaved->getBody());

        // Draft course is refused (422).
        self::assertSame(422, $this->request('GET', "$this->base/courses/$courseId/export/scorm", $this->c->creator)->getStatusCode());

        // Publish course.
        self::assertSame(200, $this->request('PATCH', "$this->base/courses/$courseId", $this->c->creator, ['status' => 'published'])->getStatusCode());

        // Learner is refused (403) and another company gets 404.
        self::assertSame(403, $this->request('GET', "$this->base/courses/$courseId/export/scorm", $this->c->learner)->getStatusCode());
        $other = $this->company('other-scorm');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/courses/$courseId/export/scorm", $other->creator)->getStatusCode());

        // 2. Export in embedded (offline) mode.
        $resp = $this->request('GET', "$this->base/courses/$courseId/export/scorm?media=embedded", $this->c->creator);
        self::assertSame(200, $resp->getStatusCode(), (string) $resp->getBody());
        self::assertSame('application/zip', $resp->getHeaderLine('Content-Type'));
        self::assertSame('1.2', $resp->getHeaderLine('X-Scorm-Version'));
        self::assertSame('embedded', $resp->getHeaderLine('X-Scorm-Media-Mode'));

        $tmp = (string) tempnam(sys_get_temp_dir(), 'scorm_verify_');
        file_put_contents($tmp, (string) $resp->getBody());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($tmp) === true);

        // Validate imsmanifest.xml structure & verify every referenced <file> exists in ZIP.
        $manifestXml = (string) $zip->getFromName('imsmanifest.xml');
        self::assertNotSame('', $manifestXml);
        $dom = new DOMDocument();
        self::assertTrue($dom->loadXML($manifestXml));
        self::assertStringContainsString('<schema>ADL SCORM</schema>', $manifestXml);
        self::assertStringContainsString('<schemaversion>1.2</schemaversion>', $manifestXml);
        self::assertStringContainsString('adlcp:scormtype="sco"', $manifestXml);
        self::assertStringContainsString('Maîtriser Excel Facturation', $manifestXml);
        foreach ($dom->getElementsByTagName('file') as $fileNode) {
            $href = $fileNode->getAttribute('href');
            self::assertNotFalse($zip->locateName($href), "Manifest references missing file: $href");
        }

        // Validate SCORM 1.2 JS API calls.
        $scormJs = (string) $zip->getFromName('scorm.js');
        foreach (['LMSInitialize', 'LMSSetValue', 'cmi.core.lesson_status', 'cmi.core.score.raw', 'cmi.core.session_time', 'LMSCommit', 'LMSFinish'] as $token) {
            self::assertStringContainsString($token, $scormJs);
        }

        // Validate zero external CDN links in index.html.
        $html = (string) $zip->getFromName('index.html');
        self::assertStringNotContainsString('https://', $html);
        self::assertStringNotContainsString('http://', $html);

        // Validate course-data.json includes embedded video, subtitles & all 4 quiz question types.
        $data = json_decode((string) $zip->getFromName('course-data.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('embedded', $data['media_mode']);
        self::assertCount(3, $data['sections'][0]['lessons']);
        self::assertSame('assets/l01_video.mp4', $data['sections'][0]['lessons'][0]['video_src']);
        self::assertSame('source', (string) $zip->getFromName('assets/l01_video.mp4'));
        self::assertStringStartsWith('WEBVTT', (string) $zip->getFromName('assets/l01_subtitles.vtt'));
        self::assertSame(75, $data['sections'][0]['lessons'][2]['quiz']['pass_percent']);
        self::assertSame(['single', 'multiple', 'true_false', 'blank'], array_column($data['sections'][0]['lessons'][2]['quiz']['questions'], 'type'));
        $zip->close();
        @unlink($tmp);

        // 3. Export in linked (lightweight) mode does NOT embed video bytes.
        $linkedResp = $this->request('GET', "$this->base/courses/$courseId/export/scorm?media=linked", $this->c->creator);
        self::assertSame(200, $linkedResp->getStatusCode());
        self::assertSame('linked', $linkedResp->getHeaderLine('X-Scorm-Media-Mode'));
        $tmp2 = (string) tempnam(sys_get_temp_dir(), 'scorm_linked_');
        file_put_contents($tmp2, (string) $linkedResp->getBody());
        $zip2 = new ZipArchive();
        self::assertTrue($zip2->open($tmp2) === true);
        self::assertFalse($zip2->locateName('assets/l01_video.mp4'));
        $linkedData = json_decode((string) $zip2->getFromName('course-data.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('X-Amz-Signature', (string) $linkedData['sections'][0]['lessons'][0]['video_src']);
        $zip2->close();
        @unlink($tmp2);

        // Audit trail recorded both exports.
        self::assertSame(['success', 'success'], $this->audited('learning.course.scorm_exported'));
    }
}
