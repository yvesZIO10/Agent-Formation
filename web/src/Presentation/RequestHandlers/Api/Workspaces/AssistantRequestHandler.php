<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\LearnerAssistant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The assistant of the learners (lot 7, PR 2): every member asks it about the courses they may read, and finds their
 * questions again; a buyer of the market place about the courses they bought of this company (PR 5). The answer comes as Claude writes it (server-sent `delta`, then `done` or `error`), or whole as
 * JSON for a client that does not read a stream. Everything is checked before Claude is called.
 */
#[Route(path: '/[uuid:id]/assistant/questions', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/assistant/questions', method: RequestMethod::POST)]
class AssistantRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private LearnerAssistant $assistant,
        private Connection $db,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        // A member of the company, or a buyer of one of its courses on the market place (lot 7, PR 5).
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'));

        if ($request->getMethod() === RequestMethod::GET->value) {
            $settings = $this->assistant->settings();

            return new JsonResponse([
                'data' => $this->assistant->history($workspace, $user),
                'left' => max(0, $settings['daily_limit'] - $this->assistant->askedToday($user)),
            ], headers: ['Cache-Control' => 'no-store']);
        }

        $body = (array) $request->getParsedBody();
        $question = is_string($body['question'] ?? null) ? trim($body['question']) : '';
        if ($question === '' || mb_strlen($question) > LearnerAssistant::QUESTION_MAX) {
            throw new HttpException(message: 'Write your question, in 1000 characters at most.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_question');
        }
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(message: 'This company has no active subscription.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'subscription_required');
        }
        $courses = $this->assistant->readableIn($workspace, $user);
        [$course, $lesson, $follows] = $this->context($body, $courses, $workspace);
        if ($this->assistant->askedToday($user) >= $this->assistant->settings()['daily_limit']) {
            throw new HttpException(message: 'You have asked every question of the day.', statusCode: StatusCode::TOO_MANY_REQUESTS, errorCode: 'too_many_questions');
        }
        if (!$this->assistant->isConfigured($workspace)) {
            throw new HttpException(message: 'Claude is not configured.', statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'claude_unavailable');
        }
        $ask = fn(\Closure $onText): array => $this->assistant->ask($workspace, $user, $courses, $question, $course, $lesson, $follows, $onText);

        if (!str_contains($request->getHeaderLine('Accept'), 'text/event-stream')) {
            try {
                return new JsonResponse(['data' => $ask(static function (string $text): void {
                })], StatusCode::CREATED);
            } catch (Throwable $failed) {
                throw new HttpException(message: 'The assistant could not answer.', statusCode: StatusCode::BAD_GATEWAY, errorCode: 'assistant_failed', previous: $failed);
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return (new Response())
            ->withHeader('Content-Type', 'text/event-stream; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Accel-Buffering', 'no')
            ->withBody(new CallbackStream(static fn(): string => self::stream($ask)));
    }

    /** The answer as server-sent frames: `delta` as Claude writes, then `done` with the question kept, or `error`. */
    private static function stream(\Closure $ask): string
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (string $event, array $data): void {
            echo "event: {$event}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };
        try {
            $send('done', $ask(static fn(string $text) => $send('delta', ['text' => $text])));
        } catch (Throwable) {
            $send('error', ['message' => "L'assistant n'a pas pu répondre. Réessayez dans un instant."]);
        }

        return '';
    }

    /**
     * The course read while asking, the lesson open in it, the question it follows: each checked, or none.
     *
     * @param array<mixed> $body
     * @param list<string> $courses
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function context(array $body, array $courses, WorkspaceEntity $workspace): array
    {
        $id = static fn(string $key): ?string => is_string($body[$key] ?? null) && Uuid::isValid($body[$key]) ? strtolower($body[$key]) : null;
        $course = $id('course');
        if ($course !== null && !in_array($course, $courses, true)) {
            throw new NotFoundException(param: 'course');
        }
        $lesson = $course === null ? null : $id('lesson');
        $found = $lesson === null || $this->db->fetchOne(
            'SELECT 1 FROM lesson l JOIN course_section s ON s.id = l.course_section_id WHERE l.id = ? AND s.course_id = ? AND l.workspace_id = ?',
            [Uuid::fromString($lesson)->getBytes(), Uuid::fromString((string) $course)->getBytes(), $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        ) !== false;
        if (!$found) {
            throw new NotFoundException(param: 'lesson');
        }

        return [$course, $lesson, $id('follows')];
    }
}
