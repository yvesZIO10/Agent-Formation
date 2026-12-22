<?php

declare(strict_types=1);

/**
 * Vérifie le brouillon réellement ouvert à partir d'un tutoriel, sans exporter les réponses.
 * Dans le conteneur web, fournir QA_WORKSPACE, QA_MEDIA et QA_COURSE.
 */
use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Courses;
use Learning\Application\Quizzes;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

$app = require 'bootstrap/app.php';
$ws = new Id(getenv('QA_WORKSPACE') ?: throw new RuntimeException('QA_WORKSPACE requis'));
$mid = new Id(getenv('QA_MEDIA') ?: throw new RuntimeException('QA_MEDIA requis'));
$cid = new Id(getenv('QA_COURSE') ?: throw new RuntimeException('QA_COURSE requis'));
$em = $app->get(EntityManagerInterface::class);
$db = $em->getConnection();
$db->executeStatement('START TRANSACTION READ ONLY');
try {
    $passed = $app->get(WorkspaceScope::class)->within($ws, function () use ($app, $em, $db, $ws, $mid, $cid): bool {
        $source = $em->find(MediaAssetEntity::class, $mid);
        $course = $em->find(CourseEntity::class, $cid);
        if (!$source?->getWorkspace()->getId()->equals($ws) || !$source->isIngested()
            || !$course?->getWorkspace()->getId()->equals($ws)) {
            throw new RuntimeException('Dossier absent de cet espace');
        }
        $vision = $source->getNarration()['video_vision'] ?? throw new RuntimeException('Analyse absente');
        $sheet = trim((string) ($vision['vigilance_sheet_markdown'] ?? ''));
        $quiz = $vision['course_quiz'] ?? null;
        $checks = [
            'draft' => $course->getStatus() === CourseEntity::DRAFT,
            'no_enrollments' => 0 === (int) $db->fetchOne(
                'SELECT COUNT(*) FROM enrollment WHERE workspace_id=UUID_TO_BIN(?) AND course_id=UUID_TO_BIN(?)',
                [(string) $ws, (string) $cid],
            ),
        ];
        $lessons = $app->get(Courses::class)->lessons($course);
        $video = array_shift($lessons);
        $checks['source_video'] = $video?->getType() === LessonEntity::TUTORIAL && $video->getVideo()?->getId()->equals($mid);
        if ($sheet !== '') {
            $text = array_shift($lessons);
            $checks['sheet'] = $text?->getType() === LessonEntity::TEXT && trim((string) $text->getBody()) === $sheet;
        }
        if (!empty($quiz['questions'])) {
            $exam = array_shift($lessons);
            if ($exam?->getType() !== LessonEntity::QUIZ) {
                throw new RuntimeException('Quiz absent du programme');
            }
            $written = $app->get(Quizzes::class)->view($exam);
            $checks['pass_percent'] = $written['pass_percent'] === $quiz['pass_percent'];
            foreach (['type', 'prompt', 'choices', 'answers', 'explanation'] as $key) {
                $checks[$key] = array_column($written['questions'], $key) === array_column($quiz['questions'], $key);
            }
        }
        $checks['no_extra_lesson'] = $lessons === [];
        echo json_encode($checks, JSON_THROW_ON_ERROR), PHP_EOL;

        return !in_array(false, $checks, true);
    });
} finally {
    $db->executeStatement('ROLLBACK');
}
exit($passed ? 0 : 1);
