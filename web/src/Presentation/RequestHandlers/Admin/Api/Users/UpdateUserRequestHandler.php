<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Users;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Resources\Admin\Api\UserResource;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use User\Application\Commands\UpdateUserCommand;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;
use User\Domain\Entities\UserEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Workspace\Domain\Entities\McpTokenEntity;
use Agent\Domain\Entities\WorkstationEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateUserRequestHandler extends UserApi implements
    RequestHandlerInterface
{
    /**
     * @param Validator $validator
     * @param Dispatcher $dispatcher
     * @return void
     */
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private ?SecurityAuditTrail $audit = null,
        private ?EntityManagerInterface $em = null,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws ValidationException
     * @throws NotFoundException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();
        /** @var UserEntity|null $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $targetId = (string) $request->getAttribute('id');

        // Prevent super-admin self-demotion or self-deactivation lockout.
        if ($actor !== null && (string) $actor->getId()->getValue() === $targetId) {
            if (property_exists($payload, 'role') && (int) $payload->role !== Role::ADMIN->value) {
                throw new HttpException(
                    message: 'Vous ne pouvez pas retirer votre propre rôle administrateur.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'cannot_self_demote',
                );
            }
            if (property_exists($payload, 'status') && (int) $payload->status !== Status::ACTIVE->value) {
                throw new HttpException(
                    message: 'Vous ne pouvez pas désactiver votre propre compte.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'cannot_self_deactivate',
                );
            }
        }

        $cmd = new UpdateUserCommand($targetId);

        if (property_exists($payload, 'first_name')) {
            $cmd->setFirstName($payload->first_name);
        }

        if (property_exists($payload, 'last_name')) {
            $cmd->setLastName($payload->last_name);
        }

        if (property_exists($payload, 'phone_number')) {
            $cmd->setPhoneNumber($payload->phone_number ?: null);
        }

        if (property_exists($payload, 'language')) {
            $cmd->setLanguage($payload->language);
        }

        if (property_exists($payload, 'workspace_cap')) {
            $cmd->setWorkspaceCap(
                $payload->workspace_cap === null
                    ? $payload->workspace_cap
                    : (int) $payload->workspace_cap
            );
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        if (property_exists($payload, 'role')) {
            $cmd->setRole((int) $payload->role);
        }

        try {
            $user = $this->dispatcher->dispatch($cmd);
        } catch (UserNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        if (
            property_exists($payload, 'status')
            && (int) $payload->status !== Status::ACTIVE->value
            && $this->em !== null
        ) {
            /** @var list<WorkstationEntity> $workstations */
            $workstations = $this->em->getRepository(WorkstationEntity::class)->findBy(['user' => $user]);
            foreach ($workstations as $wsDev) {
                $wsDev->revoke();
            }
            /** @var list<McpTokenEntity> $oauthTokens */
            $oauthTokens = $this->em->getRepository(McpTokenEntity::class)->findBy([
                'createdBy' => $user,
                'grantType' => McpTokenEntity::GRANT_OAUTH,
            ]);
            foreach ($oauthTokens as $tok) {
                $tok->revoke();
            }
            $this->em->flush();
        }

        if (
            property_exists($payload, 'role')
            || property_exists($payload, 'status')
        ) {
            $this->audit?->recordBestEffort(
                'admin.account_change',
                'success',
                'admin',
                $actor ? (string) $actor->getId()->getValue() : null,
                'account',
                (string) $user->getId()->getValue(),
                (string) $user->getCurrentWorkspace()?->getId()->getValue(),
                [
                    'role_changed' => property_exists($payload, 'role'),
                    'status_changed' => property_exists($payload, 'status'),
                    'new_role' => property_exists($payload, 'role')
                        ? (int) $payload->role
                        : null,
                    'new_status' => property_exists($payload, 'status')
                        ? (int) $payload->status
                        : null,
                ],
            );
        }

        return new JsonResponse(
            new UserResource($user, ['workspace'])
        );
    }

    /**
     * @param ServerRequestInterface $req
     * @return void
     * @throws ValidationException
     */
    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'first_name' => 'string|max:50',
            'last_name' => 'string|max:50',
            'phone_number' => 'string|max:30',
            'workspace_cap' => 'integer|min:0',
            'status' => 'integer|in:' . implode(",", array_map(
                fn(Status $type) => $type->value,
                Status::cases()
            )),
            'role' => 'integer|in:' . implode(",", array_map(
                fn(Role $type) => $type->value,
                Role::cases()
            ))
        ]);
    }
}
