<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\CourseGovernance;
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
 * Lot 14, PR 14.2: Course review schedule & immutable formal approval workflow endpoints.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/review-schedule', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/approvals', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/approvals', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/approvals/[uuid:aid]/decide', method: RequestMethod::POST)]
class CourseGovernanceRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CourseGovernance $governance,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();
        $courseId = (string) $request->getAttribute('kid');
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];

        try {
            // 1. PATCH .../courses/{kid}/review-schedule (Creator / Admin / Owner)
            if (str_ends_with($path, '/review-schedule')) {
                $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
                $dueAt = isset($payload['review_due_at']) && is_numeric($payload['review_due_at'])
                    ? (int) $payload['review_due_at']
                    : null;
                $interval = isset($payload['review_interval_days']) && is_numeric($payload['review_interval_days'])
                    ? (int) $payload['review_interval_days']
                    : null;

                return new JsonResponse(
                    ['data' => $this->governance->setReviewSchedule($workspace, $courseId, $dueAt, $interval)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            // 2. POST .../courses/{kid}/approvals/{aid}/decide (Admin / Owner only, Enterprise tier)
            if (str_ends_with($path, '/decide')) {
                $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
                $approvalId = (string) $request->getAttribute('aid');
                $decision = is_string($payload['decision'] ?? null) ? $payload['decision'] : '';
                $note = is_string($payload['note'] ?? null) ? $payload['note'] : null;

                return new JsonResponse(
                    ['data' => $this->governance->decideApproval($workspace, $user, $courseId, $approvalId, $decision, $note)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            // 3. GET / POST .../courses/{kid}/approvals (Creator / Admin / Owner)
            $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
            if ($request->getMethod() === RequestMethod::GET->value) {
                return new JsonResponse(
                    ['data' => $this->governance->listApprovals($workspace, $courseId)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            $note = is_string($payload['note'] ?? null) ? $payload['note'] : null;

            return new JsonResponse(
                ['data' => $this->governance->requestApproval($workspace, $user, $courseId, $note)],
                StatusCode::CREATED,
                ['Cache-Control' => 'no-store'],
            );
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (DomainException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::CONFLICT,
                errorCode: 'approval_conflict',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            $status = str_contains($e->getMessage(), 'introuvable')
                ? StatusCode::NOT_FOUND
                : StatusCode::UNPROCESSABLE_ENTITY;
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: $status,
                errorCode: 'invalid_governance_request',
                previous: $e,
            );
        }
    }
}
