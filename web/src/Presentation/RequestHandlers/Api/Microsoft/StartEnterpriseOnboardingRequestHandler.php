<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Commands\StartEnterpriseOnboardingCommand;
use Microsoft\Domain\Entities\EnterpriseOnboardingDraftEntity;
use Microsoft\Domain\ValueObjects\EnterpriseOnboardingChannel;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/onboarding', method: RequestMethod::POST)]
final class StartEnterpriseOnboardingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $access,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'tenant_id' => 'required|uuid',
            'channel' => 'required|string|in:assisted,self_service',
        ]);
        /** @var UserEntity $operator */
        $operator = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $operator,
            (string) $request->getAttribute('workspace_id'),
        );
        /** @var object{tenant_id:string,channel:string} $payload */
        $payload = $request->getParsedBody();
        /** @var EnterpriseOnboardingDraftEntity $draft */
        $draft = $this->dispatcher->dispatch(new StartEnterpriseOnboardingCommand(
            $workspace,
            $operator,
            $payload->tenant_id,
            EnterpriseOnboardingChannel::from($payload->channel),
        ));

        return new JsonResponse([
            'id' => (string) $draft->getId(),
            'state' => $draft->getState()->value,
            'expires_at' => $draft->getExpiresAt()->format(DATE_ATOM),
            'authorization_url' => '/oauth/start/microsoft?intent=enterprise_onboarding'
                . '&workspace=' . rawurlencode((string) $workspace->getId())
                . '&draft=' . rawurlencode((string) $draft->getId()),
        ], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
    }
}
