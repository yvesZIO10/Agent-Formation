<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Ai\Application\VideoVision\TrainingQuiz;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Library;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Shared\Domain\ValueObjects\Id;

/** The explicit shortcut reuses the reviewed dossier. Free text still goes to the assistant. */
final class VideoCourseProposal
{
    public const MODEL = 'demobox-video-course';

    public function __construct(
        private EntityManagerInterface $em,
        private Library $library,
    ) {
    }

    /** @return array<string,mixed>|null */
    public function forJob(ConversationEntity $conversation, string $jobId): ?array
    {
        $request = $conversation->getTrainingRequest();
        if (
            $request === null || $request->getStatus() !== TrainingRequestStatus::COMPLETED
            || !$request->getWorkspace()->getId()->equals($conversation->getWorkspace()->getId())
        ) {
            return null;
        }
        $job = $this->em->find(VideoVisionJobEntity::class, new Id($jobId));
        if (
            !$job instanceof VideoVisionJobEntity || $job->getConversation() !== $conversation
            || $job->getMode() !== VideoVisionJobEntity::MODE_TRAINING
            || $job->getStatus() !== VideoVisionJobEntity::STATUS_COMPLETED
        ) {
            return null;
        }
        // Courses::assemble resolves the current active revision, even for an older card.
        $asset = $this->library->latest($request);
        if ($asset === null || !$asset->isIngested() || (string) $asset->getId() !== $job->getAssetId()) {
            return null;
        }
        $vision = $asset->getNarration()['video_vision'] ?? null;
        if (!is_array($vision) || ($vision['job_id'] ?? null) !== (string) $job->getId()) {
            return null;
        }

        return self::programme(
            (string) $request->getId(),
            (string) $request->getTitle(),
            $vision,
            (string) ($job->getStructuredResult()['summary']['objective'] ?? ''),
        );
    }

    /** @param array<string,mixed> $vision @return array<string,mixed> */
    public static function programme(string $requestId, string $title, array $vision, string $objective): array
    {
        $title = mb_substr(trim($title) ?: 'Tutoriel vidéo', 0, CourseEntity::TITLE_MAX);
        $lessons = [['type' => LessonEntity::TUTORIAL, 'title' => $title, 'request_id' => $requestId]];
        $sheet = trim((string) ($vision['vigilance_sheet_markdown'] ?? ''));
        if ($sheet !== '') {
            // Keep the complete sheet, including its own heading, as displayed in the canvas.
            $heading = preg_match('/^#\s+([^\r\n]+)/u', $sheet, $match) ? trim($match[1]) : '';
            $lessons[] = [
                'type' => LessonEntity::TEXT,
                'title' => $heading !== '' && mb_strlen($heading) <= LessonEntity::TITLE_MAX ? $heading : 'Points clés et vigilance',
                'body' => $sheet,
            ];
        }
        $quiz = $vision['course_quiz'] ?? [];
        $questions = TrainingQuiz::forCourse((array) ($quiz['questions'] ?? []));
        if ($questions !== []) {
            $lessons[] = [
                'type' => LessonEntity::QUIZ,
                'title' => 'Vérifier ses acquis',
                'quiz' => ['pass_percent' => (int) ($quiz['pass_percent'] ?? 80), 'questions' => $questions],
            ];
        }
        $lines = static fn(array $items): array => array_slice(array_values(array_filter(
            $items,
            static fn(mixed $line): bool => is_string($line) && trim($line) !== '' && mb_strlen($line) <= CourseEntity::LINE_MAX,
        )), 0, CourseEntity::LINES_MAX);

        return [
            'video_job_id' => $vision['job_id'],
            'title' => $title,
            'level' => in_array($vision['level'] ?? null, CourseEntity::LEVELS, true) ? $vision['level'] : 'all',
            'objectives' => $lines([trim($objective)]),
            'requirements' => $lines((array) ($vision['prerequisites'] ?? [])),
            'sections' => [['title' => 'Mise en pratique', 'lessons' => $lessons]],
        ];
    }
}
