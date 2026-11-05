<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\ForbiddenActions;
use Agent\Domain\Entities\ForbiddenActionsEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/** The list of one software, replaced whole. It is never empty: the agent would then have nothing to refuse. */
#[Route(path: '/[uuid:id]/forbidden-actions/[a:software]', method: RequestMethod::PUT)]
class UpdateForbiddenActionsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    private const MAX_ACTIONS = 30;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ForbiddenActions $forbidden,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        $software = TrainingSoftware::tryFrom((string) $request->getAttribute('software'));
        if ($software === null) {
            throw new NotFoundException(param: 'software');
        }

        $this->validator->validateRequest($request, [
            'actions' => 'required|array|max:' . self::MAX_ACTIONS,
            'actions.*' => 'nullable|string|max:200',
        ]);

        /** @var object{actions:array<string>} */
        $payload = $request->getParsedBody();
        $actions = array_values(array_unique(array_filter(array_map('trim', $payload->actions), 'strlen')));
        if ($actions === []) {
            throw new ValidationException('At least one forbidden action is required.', 'actions');
        }

        $row = $this->forbidden->row($workspace, $software);
        if ($row === null) {
            $this->em->persist(new ForbiddenActionsEntity($workspace, $software, $actions));
        } else {
            $row->replace($actions);
        }

        $this->audit->recordBestEffort(
            'agent.forbidden_actions.updated',
            'success',
            'user',
            (string) $user->getId(),
            'forbidden_actions',
            $software->value,
            (string) $workspace->getId(),
        );

        return new JsonResponse(['software' => $software, 'actions' => $actions, 'customized' => true]);
    }
}
