<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Reminders;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** The reminders of the company (lot 6, palier 4, PR 4), for who manages it: the days, the two e-mails, the history. */
#[Route(path: '/[uuid:id]/reminders', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/reminders', method: RequestMethod::PUT)]
class RemindersRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Reminders $reminders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        if ($request->getMethod() === RequestMethod::PUT->value) {
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            try {
                $this->reminders->save($workspace, is_array($body) ? $body : []);
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_reminders');
            }
        }

        return new JsonResponse(['data' => [
            'rule' => $this->reminders->rule($workspace),
            'defaults' => $this->reminders->defaults(),
            'history' => $this->reminders->history($workspace),
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
