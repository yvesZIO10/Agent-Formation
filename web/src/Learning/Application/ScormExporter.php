<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use DOMDocument;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonResourceEntity;
use Learning\Domain\Entities\QuizEntity;
use Learning\Domain\Entities\QuizQuestionEntity;
use RuntimeException;
use ZipArchive;

/**
 * Generates an ADL SCORM 1.2 compliant `.zip` package for a published (or archived) course (Lot 9, PR 2).
 * Includes `imsmanifest.xml`, a zero-dependency SCORM 1.2 runtime (`scorm.js`), an offline-ready
 * HTML5 player (`index.html`), structured `course-data.json`, and embedded (or signed-link) media assets.
 */
final class ScormExporter
{
    public const MODE_EMBEDDED = 'embedded';
    public const MODE_LINKED = 'linked';
    public const LINKED_URL_SECONDS = 7 * 86400;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private MediaPlayback $playback,
        private Webinars $webinars,
    ) {
    }

    /**
     * @return array{zip:string,filename:string,lessons_count:int,files_count:int,mode:string}
     */
    public function export(CourseEntity $course, string $mode = self::MODE_EMBEDDED): array
    {
        if (!in_array($mode, [self::MODE_EMBEDDED, self::MODE_LINKED], true)) {
            throw new InvalidArgumentException('Le mode média SCORM doit être embedded ou linked.');
        }
        if ($course->getStatus() === CourseEntity::DRAFT) {
            throw new InvalidArgumentException('Publiez la formation avant de l’exporter en SCORM 1.2.');
        }

        /** @var list<CourseSectionEntity> $sections */
        $sections = $this->em->getRepository(CourseSectionEntity::class)->findBy(
            ['course' => $course],
            ['position' => 'ASC', 'id.value' => 'ASC'],
        );

        $tmpPath = tempnam(sys_get_temp_dir(), 'scorm_');
        if ($tmpPath === false) {
            throw new RuntimeException('Impossible de créer un fichier temporaire pour le paquet SCORM.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('Impossible d’ouvrir l’archive ZIP SCORM.');
        }

        $bundledFiles = ['index.html', 'scorm.js', 'course-data.json'];
        $sectionsData = [];
        $lessonsCount = 0;

        try {
            foreach ($sections as $section) {
                /** @var list<LessonEntity> $lessons */
                $lessons = $this->em->getRepository(LessonEntity::class)->findBy(
                    ['section' => $section],
                    ['position' => 'ASC', 'id.value' => 'ASC'],
                );
                $lessonViews = [];
                foreach ($lessons as $lesson) {
                    if ($lesson->isPlanned()) {
                        throw new InvalidArgumentException('Toutes les leçons « À produire » doivent être remplies avant l’export SCORM.');
                    }
                    $lessonsCount++;
                    $lessonViews[] = $this->packLesson($lesson, $mode, $zip, $bundledFiles, $lessonsCount);
                }
                if ($lessonViews !== []) {
                    $sectionsData[] = [
                        'id' => (string) $section->getId(),
                        'title' => $section->getTitle(),
                        'lessons' => $lessonViews,
                    ];
                }
            }

            if ($lessonsCount === 0) {
                throw new InvalidArgumentException('La formation doit contenir au moins une leçon pour être exportée en SCORM.');
            }

            $courseData = [
                'id' => (string) $course->getId(),
                'title' => $course->getTitle(),
                'subtitle' => $course->getSubtitle(),
                'description' => $course->getDescription(),
                'objectives' => $course->getObjectives(),
                'requirements' => $course->getRequirements(),
                'language' => $course->getLanguage(),
                'progressive' => $course->isProgressive(),
                'media_mode' => $mode,
                'exported_at' => gmdate('c'),
                'sections' => $sectionsData,
            ];

            $zip->addFromString('course-data.json', json_encode($courseData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $zip->addFromString('scorm.js', self::scormRuntimeJs());
            $zip->addFromString('index.html', self::playerHtml($courseData));
            $zip->addFromString('imsmanifest.xml', self::buildManifest($course, $sectionsData, $bundledFiles));
            $zip->close();

            $bytes = (string) file_get_contents($tmpPath);
            @unlink($tmpPath);

            $slug = trim((string) preg_replace('/[^a-z0-9]+/i', '-', mb_strtolower($course->getTitle())), '-');
            $filename = ($slug !== '' ? mb_substr($slug, 0, 64) : 'formation') . '-scorm12.zip';

            return [
                'zip' => $bytes,
                'filename' => $filename,
                'lessons_count' => $lessonsCount,
                'files_count' => count($bundledFiles) + 1,
                'mode' => $mode,
            ];
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($tmpPath);
            throw $e;
        }
    }

    /**
     * @param list<string> $bundledFiles
     * @return array<string,mixed>
     */
    private function packLesson(
        LessonEntity $lesson,
        string $mode,
        ZipArchive $zip,
        array &$bundledFiles,
        int $index,
    ): array {
        $base = [
            'id' => (string) $lesson->getId(),
            'type' => $lesson->getType(),
            'title' => $lesson->getTitle(),
            'resources' => [],
        ];

        // Bundle attached lesson resources (PDFs, sheets, etc.).
        /** @var list<LessonResourceEntity> $resources */
        $resources = $this->em->getRepository(LessonResourceEntity::class)->findBy(
            ['lesson' => $lesson],
            ['createdAt' => 'ASC', 'id.value' => 'ASC'],
        );
        foreach ($resources as $rIdx => $res) {
            $file = $res->getFile();
            $ext = self::safeExtension($file->getName(), 'bin');
            $href = sprintf('assets/l%02d_res%02d.%s', $index, $rIdx + 1, $ext);
            $added = $this->bundleStorageKey($file->key(), $href, self::MODE_EMBEDDED, $zip, $bundledFiles);
            if ($added !== null) {
                $base['resources'][] = ['name' => $file->getName(), 'href' => $added];
            }
        }

        return match ($lesson->getType()) {
            LessonEntity::TUTORIAL => $base + $this->packTutorial($lesson->getVideo(), $mode, $zip, $bundledFiles, $index),
            LessonEntity::TEXT => $base + ['body' => (string) ($lesson->getBody() ?? '')],
            LessonEntity::LINK => $base + ['url' => (string) ($lesson->getUrl() ?? '')],
            LessonEntity::VIDEO, LessonEntity::AUDIO, LessonEntity::DOCUMENT => $base + $this->packCourseFile($lesson->getFile(), $mode, $zip, $bundledFiles, $index),
            LessonEntity::QUIZ => $base + $this->packQuiz($lesson),
            LessonEntity::WEBINAR => $base + $this->packWebinar($lesson),
            default => $base,
        };
    }

    /**
     * @param list<string> $bundledFiles
     * @return array<string,mixed>
     */
    private function packTutorial(
        ?MediaAssetEntity $asset,
        string $mode,
        ZipArchive $zip,
        array &$bundledFiles,
        int $index,
    ): array {
        if (!$asset instanceof MediaAssetEntity || $asset->getStatus() !== MediaAssetEntity::READY) {
            return ['video_src' => null, 'subtitles_src' => null, 'chapters' => [], 'guide_steps' => []];
        }

        // Prefer rendered downloadable MP4 when present; fallback to raw filmed master `source.mp4`.
        $mp4Key = is_string($asset->getOutput()['mp4'] ?? null)
            ? $asset->prefix() . 'hls/' . $asset->getOutput()['mp4']
            : $asset->sourceKey();
        $videoHref = sprintf('assets/l%02d_video.mp4', $index);
        $videoSrc = $this->bundleStorageKey($mp4Key, $videoHref, $mode, $zip, $bundledFiles);

        // Bundle WebVTT subtitles directly into the ZIP (always tiny text).
        $vttHref = sprintf('assets/l%02d_subtitles.vtt', $index);
        $zip->addFromString($vttHref, $this->playback->subtitles($asset));
        $bundledFiles[] = $vttHref;

        $chapters = [];
        $guideSteps = [];
        $guideImages = is_array($asset->getOutput()['guide'] ?? null) ? $asset->getOutput()['guide'] : [];
        foreach ($this->playback->chapters($asset) as $c) {
            $stepNum = (int) $c['step'];
            $chapters[] = [
                'step' => $stepNum,
                'title' => (string) $c['title'],
                'start_ms' => (int) $c['start_ms'],
                'end_ms' => (int) $c['end_ms'],
            ];
            $imgHref = null;
            $imgName = $guideImages[(string) $stepNum] ?? null;
            if (is_string($imgName) && $imgName !== '') {
                $target = sprintf('assets/l%02d_step%02d.jpg', $index, $stepNum);
                $imgHref = $this->bundleStorageKey($asset->prefix() . 'hls/' . $imgName, $target, self::MODE_EMBEDDED, $zip, $bundledFiles);
            }
            $guideSteps[] = [
                'step' => $stepNum,
                'title' => (string) $c['title'],
                'comment' => (string) ($c['comment'] ?? ''),
                'image_src' => $imgHref,
            ];
        }

        return [
            'video_src' => $videoSrc,
            'subtitles_src' => $vttHref,
            'duration_ms' => $asset->getDurationMs(),
            'chapters' => $chapters,
            'guide_steps' => $guideSteps,
        ];
    }

    /**
     * @param list<string> $bundledFiles
     * @return array<string,mixed>
     */
    private function packCourseFile(
        ?CourseFileEntity $file,
        string $mode,
        ZipArchive $zip,
        array &$bundledFiles,
        int $index,
    ): array {
        if (!$file instanceof CourseFileEntity) {
            return ['file_src' => null, 'file_name' => null, 'mime' => null];
        }
        $ext = self::safeExtension($file->getName(), match ($file->getKind()) {
            CourseFileEntity::VIDEO => 'mp4',
            CourseFileEntity::AUDIO => 'mp3',
            default => 'pdf',
        });
        $href = sprintf('assets/l%02d_file.%s', $index, $ext);
        $useMode = $file->getKind() === CourseFileEntity::VIDEO ? $mode : self::MODE_EMBEDDED;
        $src = $this->bundleStorageKey($file->key(), $href, $useMode, $zip, $bundledFiles);

        return [
            'file_src' => $src,
            'file_name' => $file->getName(),
            'mime' => $file->getMime(),
        ];
    }

    /** @return array<string,mixed> */
    private function packQuiz(LessonEntity $lesson): array
    {
        $quiz = $this->em->getRepository(QuizEntity::class)->findOneBy(['lesson' => $lesson]);
        if (!$quiz instanceof QuizEntity) {
            return ['quiz' => ['pass_percent' => QuizEntity::PASS_DEFAULT, 'time_limit_s' => null, 'attempts_max' => null, 'questions' => []]];
        }
        /** @var list<QuizQuestionEntity> $questions */
        $questions = $this->em->getRepository(QuizQuestionEntity::class)->findBy(
            ['quiz' => $quiz],
            ['position' => 'ASC', 'id.value' => 'ASC'],
        );

        return [
            'quiz' => [
                'pass_percent' => $quiz->getPassPercent(),
                'time_limit_s' => $quiz->getTimeLimitS(),
                'attempts_max' => $quiz->getAttemptsMax(),
                'questions' => array_map(static fn(QuizQuestionEntity $q): array => [
                    'id' => (string) $q->getId(),
                    'type' => $q->getType(),
                    'prompt' => $q->getPrompt(),
                    'choices' => $q->getChoices(),
                    'answers' => $q->getAnswers(),
                    'explanation' => $q->getExplanation(),
                ], $questions),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function packWebinar(LessonEntity $lesson): array
    {
        $summary = $this->webinars->lmsSummary($lesson->getWorkspace(), $lesson->getWebinarId());

        return ['webinar' => $summary];
    }

    /**
     * Either embeds the S3 object into the ZIP or returns a long-lived signed URL when `$mode === linked`.
     *
     * @param list<string> $bundledFiles
     */
    private function bundleStorageKey(
        string $storageKey,
        string $zipHref,
        string $mode,
        ZipArchive $zip,
        array &$bundledFiles,
    ): ?string {
        if (!$this->store->isConfigured() || $this->store->size($storageKey) === null) {
            return null;
        }
        if ($mode === self::MODE_LINKED) {
            return $this->store->getUrl($storageKey, self::LINKED_URL_SECONDS);
        }
        $bytes = $this->store->read($storageKey);
        $zip->addFromString($zipHref, $bytes);
        $bundledFiles[] = $zipHref;

        return $zipHref;
    }

    private static function safeExtension(string $filename, string $fallback): string
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return preg_match('/\A[a-z0-9]{1,8}\z/', $ext) === 1 ? $ext : $fallback;
    }

    /**
     * Generates a strictly valid ADL SCORM 1.2 `imsmanifest.xml`.
     *
     * @param list<array<string,mixed>> $sections
     * @param list<string> $bundledFiles
     */
    public static function buildManifest(CourseEntity $course, array $sections, array $bundledFiles): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $manifest = $dom->createElementNS('http://www.imsproject.org/xsd/imscp_rootv1p1p2', 'manifest');
        $manifest->setAttribute('identifier', 'MANIFEST_' . strtoupper(str_replace('-', '', (string) $course->getId())));
        $manifest->setAttribute('version', '1.0');
        $manifest->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:adlcp', 'http://www.adlnet.org/xsd/adlcp_rootv1p2');
        $manifest->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $dom->appendChild($manifest);

        $metadata = $dom->createElement('metadata');
        $metadata->appendChild($dom->createElement('schema', 'ADL SCORM'));
        $metadata->appendChild($dom->createElement('schemaversion', '1.2'));
        $manifest->appendChild($metadata);

        $organizations = $dom->createElement('organizations');
        $organizations->setAttribute('default', 'ORG_1');
        $manifest->appendChild($organizations);

        $org = $dom->createElement('organization');
        $org->setAttribute('identifier', 'ORG_1');
        $org->appendChild($dom->createElement('title', $course->getTitle()));
        $organizations->appendChild($org);

        // Single SCO launching index.html with full multi-section player & bookmarking.
        $rootItem = $dom->createElement('item');
        $rootItem->setAttribute('identifier', 'ITEM_COURSE');
        $rootItem->setAttribute('identifierref', 'RES_COURSE');
        $rootItem->setAttribute('isvisible', 'true');
        $rootItem->appendChild($dom->createElement('title', $course->getTitle()));
        $org->appendChild($rootItem);

        // Document sections & lessons cleanly as metadata comments / structure.
        $resources = $dom->createElement('resources');
        $manifest->appendChild($resources);

        $resource = $dom->createElement('resource');
        $resource->setAttribute('identifier', 'RES_COURSE');
        $resource->setAttribute('type', 'webcontent');
        $resource->setAttribute('adlcp:scormtype', 'sco');
        $resource->setAttribute('href', 'index.html');
        foreach (array_values(array_unique($bundledFiles)) as $href) {
            $fileEl = $dom->createElement('file');
            $fileEl->setAttribute('href', $href);
            $resource->appendChild($fileEl);
        }
        $resources->appendChild($resource);

        return (string) $dom->saveXML();
    }

    /** Zero-dependency ADL SCORM 1.2 API runtime wrapper. */
    private static function scormRuntimeJs(): string
    {
        return <<<'JS'
(function (global) {
  'use strict';
  var api = null;
  var initialized = false;
  var finished = false;
  var startedAt = Date.now();

  function findAPI(win) {
    var tries = 0;
    while (win && tries < 10) {
      try {
        if (win.API) return win.API;
        if (!win.parent || win.parent === win) break;
        win = win.parent;
      } catch (e) {
        break;
      }
      tries++;
    }
    return null;
  }

  function getAPI() {
    if (api) return api;
    api = findAPI(global);
    if (!api && global.opener) {
      api = findAPI(global.opener);
    }
    return api;
  }

  function formatDuration(ms) {
    var totalSeconds = Math.max(0, Math.floor(ms / 1000));
    var h = Math.floor(totalSeconds / 3600);
    var m = Math.floor((totalSeconds % 3600) / 60);
    var s = totalSeconds % 60;
    var pad = function (n, len) { return String(n).padStart(len, '0'); };
    return pad(h, 4) + ':' + pad(m, 2) + ':' + pad(s, 2);
  }

  global.Scorm12 = {
    init: function () {
      var a = getAPI();
      if (!a || initialized) return false;
      var ok = String(a.LMSInitialize('')) === 'true';
      initialized = ok;
      if (ok) {
        var status = String(a.LMSGetValue('cmi.core.lesson_status') || '');
        if (!status || status === 'not attempted') {
          a.LMSSetValue('cmi.core.lesson_status', 'incomplete');
          a.LMSCommit('');
        }
      }
      return ok;
    },
    getLocation: function () {
      var a = getAPI();
      return a && initialized ? String(a.LMSGetValue('cmi.core.lesson_location') || '') : '';
    },
    setLocation: function (loc) {
      var a = getAPI();
      if (!a || !initialized) return;
      a.LMSSetValue('cmi.core.lesson_location', String(loc || ''));
      a.LMSCommit('');
    },
    getSuspendData: function () {
      var a = getAPI();
      if (!a || !initialized) return {};
      try {
        var raw = String(a.LMSGetValue('cmi.suspend_data') || '');
        return raw ? JSON.parse(raw) : {};
      } catch (e) {
        return {};
      }
    },
    setSuspendData: function (obj) {
      var a = getAPI();
      if (!a || !initialized) return;
      try {
        a.LMSSetValue('cmi.suspend_data', JSON.stringify(obj || {}).slice(0, 4000));
        a.LMSCommit('');
      } catch (e) {}
    },
    recordProgress: function (completed, total, quizScore) {
      var a = getAPI();
      if (!a || !initialized) return;
      if (quizScore && typeof quizScore.raw === 'number') {
        a.LMSSetValue('cmi.core.score.min', '0');
        a.LMSSetValue('cmi.core.score.max', '100');
        a.LMSSetValue('cmi.core.score.raw', String(Math.round(quizScore.raw)));
      }
      var status = 'incomplete';
      if (total > 0 && completed >= total) {
        status = quizScore ? (quizScore.passed ? 'passed' : 'failed') : 'completed';
      }
      a.LMSSetValue('cmi.core.lesson_status', status);
      a.LMSSetValue('cmi.core.session_time', formatDuration(Date.now() - startedAt));
      a.LMSCommit('');
    },
    finish: function () {
      var a = getAPI();
      if (!a || !initialized || finished) return;
      finished = true;
      a.LMSSetValue('cmi.core.session_time', formatDuration(Date.now() - startedAt));
      a.LMSCommit('');
      a.LMSFinish('');
    }
  };

  global.addEventListener('beforeunload', function () { global.Scorm12.finish(); });
})(window);
JS;
    }

    /**
     * Self-contained, zero-CDN HTML5 SCORM 1.2 player supporting videos, chapters, WebVTT subtitles,
     * illustrated guides, Markdown texts, documents, audio, links and all 4 quiz question types.
     *
     * @param array<string,mixed> $courseData
     */
    private static function playerHtml(array $courseData): string
    {
        $title = htmlspecialchars((string) $courseData['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lang = htmlspecialchars((string) ($courseData['language'] ?? 'fr'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $inlineJson = str_replace('</script>', '<\/script>', json_encode($courseData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<style>
  :root { --bg:#f8f7f4; --card:#ffffff; --fg:#111111; --muted:#57554f; --border:#e5e4df; --accent:#fa5d19; --accent-fg:#ffffff; }
  * { box-sizing:border-box; }
  body { margin:0; font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; font-optical-sizing:auto; background:var(--bg); color:var(--fg); line-height:1.5; }
  .layout { display:grid; grid-template-columns:280px 1fr; min-height:100vh; }
  aside { background:var(--card); border-right:1px solid var(--border); padding:16px; overflow-y:auto; }
  main { padding:24px; max-width:960px; width:100%; margin:0 auto; }
  h1 { font-size:1.1rem; margin:0 0 8px; }
  h2 { font-size:1.35rem; margin:0 0 12px; }
  .sec-title { font-size:0.75rem; text-transform:uppercase; letter-spacing:0.04em; color:var(--muted); margin:16px 0 6px; font-weight:600; }
  .lesson-btn { display:flex; align-items:center; gap:8px; width:100%; text-align:left; border:0; background:transparent; padding:8px 10px; border-radius:8px; cursor:pointer; color:var(--fg); font-size:0.88rem; }
  .lesson-btn:hover { background:#f4f4f5; }
  .lesson-btn.active { background:var(--accent); color:var(--accent-fg); font-weight:600; }
  .lesson-btn:disabled { opacity:0.45; cursor:not-allowed; }
  .card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:20px; margin-bottom:16px; }
  video, audio { width:100%; border-radius:8px; background:#000; }
  .chapters { display:flex; flex-wrap:wrap; gap:6px; margin-top:10px; }
  .pill { border:1px solid var(--border); background:var(--card); border-radius:999px; padding:4px 10px; font-size:0.8rem; cursor:pointer; }
  .pill:hover { border-color:var(--accent); }
  .btn { display:inline-flex; align-items:center; gap:6px; border:0; border-radius:8px; padding:9px 14px; font-size:0.9rem; font-weight:600; cursor:pointer; background:var(--accent); color:var(--accent-fg); }
  .btn.secondary { background:#e4e4e7; color:var(--fg); }
  .progress { font-size:0.8rem; color:var(--muted); margin-bottom:12px; }
  .quiz-q { border-top:1px solid var(--border); padding-top:14px; margin-top:14px; }
  .quiz-q:first-child { border-top:0; padding-top:0; margin-top:0; }
  .choice { display:flex; align-items:center; gap:8px; margin:6px 0; cursor:pointer; }
  .guide-step { border-top:1px solid var(--border); padding-top:12px; margin-top:12px; }
  .guide-step img { max-width:100%; border-radius:8px; border:1px solid var(--border); margin-top:8px; }
  @media (max-width:800px) { .layout { grid-template-columns:1fr; } aside { border-right:0; border-bottom:1px solid var(--border); } }
</style>
</head>
<body>
<div class="layout">
  <aside>
    <h1 id="course-title"></h1>
    <div class="progress" id="progress-label"></div>
    <nav id="sidebar"></nav>
  </aside>
  <main>
    <div id="stage"></div>
  </main>
</div>
<script src="scorm.js"></script>
<script>
(function () {
  'use strict';
  var COURSE = {$inlineJson};
  var flat = [];
  COURSE.sections.forEach(function (sec) {
    sec.lessons.forEach(function (l) { flat.push({ section: sec.title, lesson: l }); });
  });

  window.Scorm12.init();
  var saved = window.Scorm12.getSuspendData();
  var done = {};
  (saved.done || []).forEach(function (id) { done[id] = true; });
  var lastQuizScore = saved.quizScore || null;
  var loc = window.Scorm12.getLocation();
  var currentIdx = Math.max(0, flat.findIndex(function (x) { return x.lesson.id === loc; }));

  function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function (c) {
      return ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' })[c];
    });
  }
  function fold(s) {
    return String(s || '').trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ');
  }
  function persist() {
    var doneIds = Object.keys(done);
    window.Scorm12.setSuspendData({ done: doneIds, quizScore: lastQuizScore });
    window.Scorm12.recordProgress(doneIds.length, flat.length, lastQuizScore);
    if (flat[currentIdx]) window.Scorm12.setLocation(flat[currentIdx].lesson.id);
  }
  function markDone(id) {
    done[id] = true;
    persist();
    render();
  }
  function canOpen(idx) {
    if (!COURSE.progressive || idx === 0) return true;
    for (var i = 0; i < idx; i++) {
      if (!done[flat[i].lesson.id]) return false;
    }
    return true;
  }

  function renderSidebar() {
    document.getElementById('course-title').textContent = COURSE.title;
    var count = Object.keys(done).length;
    document.getElementById('progress-label').textContent = count + ' / ' + flat.length + ' leçons terminées';
    var nav = document.getElementById('sidebar');
    nav.innerHTML = '';
    var globalIdx = 0;
    COURSE.sections.forEach(function (sec) {
      var h = document.createElement('div');
      h.className = 'sec-title';
      h.textContent = sec.title;
      nav.appendChild(h);
      sec.lessons.forEach(function (l) {
        var idx = globalIdx++;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'lesson-btn' + (idx === currentIdx ? ' active' : '');
        btn.disabled = !canOpen(idx);
        btn.textContent = (done[l.id] ? '✓ ' : '• ') + l.title;
        btn.onclick = function () { currentIdx = idx; persist(); render(); };
        nav.appendChild(btn);
      });
    });
  }

  function renderQuiz(container, lesson) {
    var quiz = lesson.quiz || { pass_percent: 80, questions: [] };
    var form = document.createElement('form');
    quiz.questions.forEach(function (q, qIdx) {
      var box = document.createElement('div');
      box.className = 'quiz-q';
      var title = document.createElement('p');
      title.innerHTML = '<strong>' + (qIdx + 1) + '.</strong> ' + esc(q.prompt);
      box.appendChild(title);
      if (q.type === 'single' || q.type === 'multiple') {
        q.choices.forEach(function (choice, cIdx) {
          var lbl = document.createElement('label');
          lbl.className = 'choice';
          var inp = document.createElement('input');
          inp.type = q.type === 'single' ? 'radio' : 'checkbox';
          inp.name = 'q_' + qIdx;
          inp.value = String(cIdx);
          lbl.appendChild(inp);
          lbl.appendChild(document.createTextNode(choice));
          box.appendChild(lbl);
        });
      } else if (q.type === 'true_false') {
        [['true', 'Vrai'], ['false', 'Faux']].forEach(function (pair) {
          var lbl = document.createElement('label');
          lbl.className = 'choice';
          var inp = document.createElement('input');
          inp.type = 'radio';
          inp.name = 'q_' + qIdx;
          inp.value = pair[0];
          lbl.appendChild(inp);
          lbl.appendChild(document.createTextNode(pair[1]));
          box.appendChild(lbl);
        });
      } else if (q.type === 'blank') {
        var inp = document.createElement('input');
        inp.type = 'text';
        inp.name = 'q_' + qIdx;
        inp.placeholder = 'Votre réponse…';
        inp.style.cssText = 'width:100%;padding:8px;border:1px solid var(--border);border-radius:6px;';
        box.appendChild(inp);
      }
      var exp = document.createElement('div');
      exp.className = 'exp';
      exp.style.cssText = 'font-size:0.85rem;margin-top:6px;';
      box.appendChild(exp);
      form.appendChild(box);
    });
    var resultBox = document.createElement('p');
    resultBox.style.fontWeight = '600';
    var submit = document.createElement('button');
    submit.type = 'submit';
    submit.className = 'btn';
    submit.style.marginTop = '14px';
    submit.textContent = 'Valider le quiz';
    form.appendChild(submit);
    form.appendChild(resultBox);
    form.onsubmit = function (ev) {
      ev.preventDefault();
      var right = 0;
      quiz.questions.forEach(function (q, qIdx) {
        var ok = false;
        if (q.type === 'single') {
          var sel = form.querySelector('input[name="q_' + qIdx + '"]:checked');
          ok = !!sel && Number(sel.value) === q.answers[0];
        } else if (q.type === 'multiple') {
          var vals = Array.from(form.querySelectorAll('input[name="q_' + qIdx + '"]:checked')).map(function (el) { return Number(el.value); }).sort();
          ok = JSON.stringify(vals) === JSON.stringify(q.answers);
        } else if (q.type === 'true_false') {
          var tf = form.querySelector('input[name="q_' + qIdx + '"]:checked');
          ok = !!tf && (tf.value === 'true') === Boolean(q.answers[0]);
        } else if (q.type === 'blank') {
          var txt = form.querySelector('input[name="q_' + qIdx + '"]');
          ok = !!txt && q.answers.map(fold).indexOf(fold(txt.value)) !== -1;
        }
        if (ok) right++;
        var expEl = form.querySelectorAll('.exp')[qIdx];
        expEl.style.color = ok ? '#15803d' : '#b91c1c';
        expEl.textContent = (ok ? '✓ Bonne réponse. ' : '✗ Réponse incorrecte. ') + (q.explanation || '');
      });
      var pct = quiz.questions.length ? Math.round((right / quiz.questions.length) * 100) : 100;
      var passed = pct >= (quiz.pass_percent || 80);
      lastQuizScore = { raw: pct, passed: passed };
      resultBox.textContent = 'Score : ' + pct + ' % (' + right + '/' + quiz.questions.length + ') — ' + (passed ? 'Réussi' : 'Seuil requis : ' + quiz.pass_percent + ' %');
      if (passed) {
        markDone(lesson.id);
      } else {
        persist();
      }
    };
    container.appendChild(form);
  }

  function render() {
    renderSidebar();
    var stage = document.getElementById('stage');
    stage.innerHTML = '';
    var entry = flat[currentIdx];
    if (!entry) return;
    var l = entry.lesson;
    var card = document.createElement('div');
    card.className = 'card';
    var h2 = document.createElement('h2');
    h2.textContent = l.title;
    card.appendChild(h2);

    if (l.type === 'tutorial') {
      if (l.video_src) {
        var v = document.createElement('video');
        v.controls = true;
        v.src = l.video_src;
        if (l.subtitles_src) {
          var tr = document.createElement('track');
          tr.kind = 'subtitles';
          tr.label = COURSE.language || 'fr';
          tr.srclang = COURSE.language || 'fr';
          tr.src = l.subtitles_src;
          tr.default = true;
          v.appendChild(tr);
        }
        v.onended = function () { markDone(l.id); };
        card.appendChild(v);
        if (l.chapters && l.chapters.length) {
          var chBar = document.createElement('div');
          chBar.className = 'chapters';
          l.chapters.forEach(function (c) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'pill';
            b.textContent = c.title;
            b.onclick = function () { v.currentTime = (c.start_ms || 0) / 1000; v.play(); };
            chBar.appendChild(b);
          });
          card.appendChild(chBar);
        }
      }
      if (l.guide_steps && l.guide_steps.length) {
        var det = document.createElement('details');
        det.style.marginTop = '16px';
        var sum = document.createElement('summary');
        sum.textContent = 'Guide illustré (' + l.guide_steps.length + ' étapes)';
        sum.style.cursor = 'pointer';
        det.appendChild(sum);
        l.guide_steps.forEach(function (st) {
          var d = document.createElement('div');
          d.className = 'guide-step';
          d.innerHTML = '<strong>' + esc(st.title) + '</strong>' + (st.comment ? '<p>' + esc(st.comment) + '</p>' : '') + (st.image_src ? '<img src="' + esc(st.image_src) + '" alt="">' : '');
          det.appendChild(d);
        });
        card.appendChild(det);
      }
    } else if (l.type === 'text') {
      var pre = document.createElement('div');
      pre.style.whiteSpace = 'pre-wrap';
      pre.textContent = l.body || '';
      card.appendChild(pre);
    } else if (l.type === 'link') {
      var a = document.createElement('a');
      a.href = l.url;
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
      a.textContent = l.url;
      card.appendChild(a);
    } else if (l.type === 'video' && l.file_src) {
      var vid = document.createElement('video');
      vid.controls = true;
      vid.src = l.file_src;
      vid.onended = function () { markDone(l.id); };
      card.appendChild(vid);
    } else if (l.type === 'audio' && l.file_src) {
      var aud = document.createElement('audio');
      aud.controls = true;
      aud.src = l.file_src;
      aud.onended = function () { markDone(l.id); };
      card.appendChild(aud);
    } else if (l.type === 'document' && l.file_src) {
      var docLink = document.createElement('a');
      docLink.className = 'btn secondary';
      docLink.href = l.file_src;
      docLink.target = '_blank';
      docLink.textContent = 'Ouvrir le document : ' + (l.file_name || 'PDF');
      card.appendChild(docLink);
    } else if (l.type === 'quiz') {
      renderQuiz(card, l);
    } else if (l.type === 'webinar') {
      var wb = l.webinar || {};
      var meta = document.createElement('p');
      meta.style.color = 'var(--muted)';
      meta.textContent = wb.subtitle || wb.description || 'Webinaire interactif IA';
      card.appendChild(meta);
      var chs = (wb.replay && wb.replay.chapters && wb.replay.chapters.length) ? wb.replay.chapters : (wb.agenda || []);
      if (chs.length) {
        var chH = document.createElement('h3');
        chH.textContent = wb.has_replay ? 'Chapitres du replay' : 'Programme du webinaire';
        card.appendChild(chH);
        chs.forEach(function (ch, idx) {
          var box = document.createElement('div');
          box.className = 'guide-step';
          var html = '<strong>' + (idx + 1) + '. ' + esc(ch.title || '') + '</strong>';
          if (ch.heading) html += '<p>' + esc(ch.heading) + '</p>';
          if (ch.bullets && ch.bullets.length) {
            html += '<ul>' + ch.bullets.map(function (b) { return '<li>' + esc(b) + '</li>'; }).join('') + '</ul>';
          }
          box.innerHTML = html;
          card.appendChild(box);
        });
      }
      if (wb.replay && wb.replay.qa && wb.replay.qa.length) {
        var qaH = document.createElement('h3');
        qaH.style.marginTop = '16px';
        qaH.textContent = 'Questions & Réponses';
        card.appendChild(qaH);
        wb.replay.qa.forEach(function (item) {
          var qBox = document.createElement('div');
          qBox.className = 'guide-step';
          qBox.innerHTML = '<p><strong>Q :</strong> ' + esc(item.question || '') + '</p>' + (item.answer ? '<p><strong>R :</strong> ' + esc(item.answer) + '</p>' : '');
          card.appendChild(qBox);
        });
      }
    }

    if (l.resources && l.resources.length) {
      var rBox = document.createElement('div');
      rBox.style.marginTop = '16px';
      rBox.innerHTML = '<strong>Ressources</strong>';
      l.resources.forEach(function (r) {
        var p = document.createElement('p');
        var a = document.createElement('a');
        a.href = r.href;
        a.download = r.name;
        a.textContent = r.name;
        p.appendChild(a);
        rBox.appendChild(p);
      });
      card.appendChild(rBox);
    }

    stage.appendChild(card);

    var footer = document.createElement('div');
    footer.style.cssText = 'display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;';
    if (l.type !== 'quiz') {
      var markBtn = document.createElement('button');
      markBtn.type = 'button';
      markBtn.className = done[l.id] ? 'btn secondary' : 'btn';
      markBtn.textContent = done[l.id] ? '✓ Leçon terminée' : 'Marquer comme terminée';
      markBtn.onclick = function () { markDone(l.id); };
      footer.appendChild(markBtn);
    }
    if (currentIdx + 1 < flat.length) {
      var nextBtn = document.createElement('button');
      nextBtn.type = 'button';
      nextBtn.className = 'btn secondary';
      nextBtn.textContent = 'Leçon suivante →';
      nextBtn.onclick = function () {
        if (!done[l.id] && l.type !== 'quiz') done[l.id] = true;
        if (canOpen(currentIdx + 1)) { currentIdx++; persist(); render(); }
      };
      footer.appendChild(nextBtn);
    }
    stage.appendChild(footer);
  }

  render();
})();
</script>
</body>
</html>
HTML;
    }
}
