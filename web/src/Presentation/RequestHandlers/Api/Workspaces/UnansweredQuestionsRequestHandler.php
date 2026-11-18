<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\UnansweredQuestions;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * The questions the assistant could not answer (lot 7, PR 3): read by who builds the courses, gathered; a tutorial
 * asked for a group, a group set aside or opened again. And the choice of the company to show who asked them.
 */
#[Route(path: '/[uuid:id]/assistant/unanswered', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/assistant/unanswered/[request|dismiss|reopen:action]', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/assistant/settings', method: RequestMethod::PUT)]
class UnansweredQuestionsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private UnansweredQuestions $questions,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $body = (array) $request->getParsedBody();

        if (str_ends_with($request->getUri()->getPath(), '/settings')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
            if (!is_bool($body['show_names'] ?? null)) {
                throw new HttpException(message: 'Say whether the names are shown.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_assistant_settings');
            }
            $workspace->showAssistantNames($body['show_names']);
            $this->em->flush();
            $this->audit->recordBestEffort('workspace.assistant.updated', 'success', 'user', (string) $user->getId(), 'workspace', (string) $workspace->getId(), (string) $workspace->getId(), ['show_names' => $body['show_names']]);

            return new JsonResponse(['data' => ['show_names' => $workspace->showsAssistantNames()]]);
        }

        // Who builds the courses: the owner, the admins, the creators.
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $action = $request->getAttribute('action');
        if (is_string($action)) {
            $ids = $body['ids'] ?? null;
            if (!is_array($ids) || $ids === [] || count($ids) > 1000 || array_filter($ids, static fn(mixed $id): bool => !is_string($id) || !Uuid::isValid($id)) !== []) {
                throw new HttpException(message: 'Name the questions.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_questions');
            }
            $this->questions->handle($workspace, $user, array_values($ids), $action);
        }

        return new JsonResponse(['data' => $this->questions->of($workspace), 'show_names' => $workspace->showsAssistantNames()], headers: ['Cache-Control' => 'no-store']);
    }
}
