<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Commands\RetryEnterpriseOnboardingCommand;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/onboarding/[uuid:draft_id]/retry', method: RequestMethod::POST)]
final class RetryEnterpriseOnboardingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        /** @var EnterpriseOnboardingDraftEntity $draft */
        $draft = $this->dispatcher->dispatch(new RetryEnterpriseOnboardingCommand(
            $workspace,
            $operator,
            (string) $request->getAttribute('draft_id'),
        ));

        return new JsonResponse([
            'state' => $draft->getState()->value,
            'expires_at' => $draft->getExpiresAt()->format(DATE_ATOM),
        ]);
    }
}
