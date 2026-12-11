<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\Courses;
use Learning\Application\QuizAttempts;
use Learning\Application\Reminders;
use Learning\Application\Tracking;
use Learning\Domain\Entities\LessonEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\DownloadResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;

/**
 * Who follows what (lot 6, palier 4, PR 3), for who builds and assigns the courses: the
 * report, its export as a spreadsheet, and one attempt more on a quiz a person is blocked on.
 * The e-mails of the people are shown to those who manage the members only.
 */
#[Route(path: '/[uuid:id]/tracking', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/tracking/export', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/tracking/quiz-grants', method: RequestMethod::POST)]
class TrackingRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Tracking $tracking,
        private Courses $courses,
        private QuizAttempts $attempts,
        private Notifications $notifications,
        private Reminders $reminders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        // Who builds the courses follows the whole company; a learner marked lead, their teams (palier 7, PR 4).
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
        $teams = $this->ac->followedTeams($user, $workspace);
        $manager = $this->ac->canManageWorkspace($user, $workspace);
        $path = $request->getUri()->getPath();

        if (str_ends_with($path, '/quiz-grants')) {
            $body = (array) $request->getParsedBody();
            $lesson = $this->courses->find(LessonEntity::class, $body['lesson'] ?? null, $workspace);
            if ($lesson === null || $lesson->getType() !== LessonEntity::QUIZ) {
                throw new NotFoundException(param: 'lesson');
            }
            try {
                $learner = $workspace->getMember(new Id(is_string($body['user'] ?? null) ? $body['user'] : ''));
            } catch (WorkspaceUserNotFoundException | \InvalidArgumentException $missing) {
                throw new NotFoundException(param: 'user', previous: $missing);
            }
            if ($teams !== null && array_filter($teams, static fn(TeamEntity $team): bool => $team->hasMember($learner->getId())) === []) {
                throw new NotFoundException(param: 'user');
            }
            // A lead follows their team, not their own quiz: another manager grants them an attempt.
            if ($teams !== null && $learner->getId()->equals($user->getId())) {
                throw new HttpException(message: 'Un responsable de l’entreprise doit vous accorder cet essai.', statusCode: StatusCode::FORBIDDEN, errorCode: 'self_grant');
            }
            try {
                $this->attempts->grant($lesson, $learner, $user);
            } catch (RuntimeException $refused) {
                throw new HttpException(message: $refused->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'nothing_to_grant');
            }
            $course = $lesson->getSection()->getCourse();
            $this->notifications->notify((string) $learner->getId(), (string) $workspace->getId(), 'quiz_grant', $lesson->getTitle(), "/app/learn/{$course->getId()}?lesson={$lesson->getId()}");

            return new JsonResponse(['data' => $this->attempts->state($lesson, $learner)['attempts_left']], StatusCode::CREATED);
        }

        $report = $this->tracking->report($workspace, $manager, $teams);
        if (str_ends_with($path, '/export')) {
            return new DownloadResponse($this->csv($report), 'suivi-' . date('Y-m-d') . '.csv', headers: ['Content-Type' => 'text/csv; charset=utf-8']);
        }
        // The reminders sent, to the people followed; their e-mail, to who manages the members only.
        $reminders = array_map(
            static fn(array $sent): array => ['email' => $manager ? $sent['email'] : null] + $sent,
            $this->reminders->history($workspace, 100, $teams === null ? null : array_column($report['people'], 'id')),
        );

        return new JsonResponse(['data' => $report + ['reminders' => $reminders, 'scope' => $teams === null ? 'company' : 'teams']], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * One line per person and per course or path, as a spreadsheet in French opens it: a BOM, semicolons.
     *
     * @param array{people: list<array<string,mixed>>, teams: list<array<string,mixed>>, rows: list<array<string,mixed>>} $report
     */
    private function csv(array $report): string
    {
        $people = array_column($report['people'], null, 'id');
        $teams = array_column($report['teams'], 'name', 'id');
        $out = fopen('php://temp', 'w+');
        $line = static fn(array $cells) => fputcsv($out, $cells, ';', '"', '');
        $line(['Personne', 'E-mail', 'Équipes', 'Type', 'Titre', 'Attribué', 'Obligatoire', 'Échéance', 'Avancement', 'Terminé le', 'En retard', 'Quiz', 'Meilleur score', 'Essais']);
        foreach ($report['rows'] as $row) {
            $person = $people[$row['user']];
            $quizzes = $row['quizzes'] ?: [null];
            foreach ($quizzes as $quiz) {
                $line([
                    $person['name'],
                    $person['email'] ?? '',
                    implode(', ', array_map(static fn(string $id): string => $teams[$id] ?? '', $person['teams'])),
                    $row['kind'] === 'path' ? 'Parcours' : 'Formation',
                    $row['title'],
                    $row['assigned'] ? 'oui' : 'non',
                    $row['mandatory'] ? 'oui' : 'non',
                    $row['due_on'] ?? '',
                    "{$row['done']}/{$row['total']}",
                    $row['completed_at'] ? date('Y-m-d', $row['completed_at']) : '',
                    $row['overdue'] ? 'oui' : 'non',
                    $quiz['title'] ?? '',
                    $quiz === null || $quiz['best_percent'] === null ? '' : "{$quiz['best_percent']} %",
                    $quiz === null ? '' : ($quiz['allowed'] === null ? (string) $quiz['used'] : "{$quiz['used']}/{$quiz['allowed']}"),
                ]);
            }
        }
        rewind($out);

        return "\u{FEFF}" . stream_get_contents($out);
    }
}
