<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\RoleplayAttempts;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 17, PR 17.3: Trainer manual review endpoints for AI Oral Roleplay attempts:
 * - `GET  /[uuid:id]/roleplay-attempts` (workspace-scoped queue of learner attempts)
 * - `POST /[uuid:id]/roleplay-attempts/[uuid:aid]/review` (manual score/pass/note override + HMAC audit + Tracking/Certificates/xAPI)
 * Strictly restricted to creators/trainers/admins (`Permission::TRAINING_REQUEST`; learners receive 403).
 */
#[Route(path: '/[uuid:id]/roleplay-attempts', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/roleplay-attempts/[uuid:aid]/review', method: RequestMethod::POST)]
class RoleplayReviewsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private RoleplayAttempts $attempts,
        private Catalogue $catalogue,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        try {
            if ($request->getMethod() === RequestMethod::GET->value) {
                $query = $request->getQueryParams();
                $status = is_string($query['status'] ?? null) ? trim($query['status']) : null;

                return $this->json([
                    'data' => $this->attempts->listWorkspaceAttempts($workspace, $status ?: null),
                ]);
            }

            $attemptId = (string) $request->getAttribute('aid');
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $payload = is_array($body) ? $body : [];

            if (!isset($payload['score_percent']) || !is_numeric($payload['score_percent'])) {
                throw new InvalidArgumentException('Indiquez un score compris entre 0 et 100 %.');
            }
            $scorePercent = (int) $payload['score_percent'];
            if ($scorePercent < 0 || $scorePercent > 100) {
                throw new InvalidArgumentException('Le score doit être compris entre 0 et 100 %.');
            }
            $passed = !empty($payload['passed']);
            $note = is_string($payload['note'] ?? null) ? $payload['note'] : null;

            $reviewed = $this->attempts->reviewAttempt(
                $workspace,
                $attemptId,
                $user,
                $scorePercent,
                $passed,
                $note,
            );

            // Propagate trainer sign-off into Tracking, CourseEnrollment, Certificates & xAPI course completion.
            if ($passed) {
                $this->catalogue->record($reviewed['course'], $reviewed['lesson'], $reviewed['learner'], null, false);
            }

            return $this->json(['data' => $reviewed['attempt']]);
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_roleplay_review',
                previous: $e,
            );
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(array $payload, StatusCode $status = StatusCode::OK): ResponseInterface
    {
        return (new JsonResponse($payload, $status))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
