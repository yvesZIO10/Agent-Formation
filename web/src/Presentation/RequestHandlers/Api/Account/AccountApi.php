<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Resources\Api\UserResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

#[Path('/account')]
#[Route(path: '/', method: RequestMethod::GET)]
class AccountApi extends Api implements RequestHandlerInterface
{
    public function __construct(
        #[Inject('option.features.api.is_enabled')]
        private ?bool $isApiEnabled = null,
        #[Inject('option.features.admin_api.is_enabled')]
        private ?bool $isAdminApiEnabled = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $apiKeysEnabled = ($user->getRole() === Role::ADMIN && $this->isAdminApiEnabled) || (bool) $this->isApiEnabled;

        return new JsonResponse([
            ...(new UserResource($user, [
                'private',
                'workspace',
                'profile',
                'preferences',
                'api_key',
            ]))->jsonSerialize(),
            'api_keys_enabled' => $apiKeysEnabled,
            'workspace_role' => $user->getCurrentWorkspace()?->roleOf($user)?->value,
            // The teams this person leads in the company shown: their tracking and their assignments.
            'team_leads' => array_map(static fn($team): string => (string) $team->getId(), $user->getCurrentWorkspace()?->teamsLedBy($user->getId()) ?? []),
        ]);
    }
}
