<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Billing\Application\Services\Credits;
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
use Shared\Infrastructure\Tenancy\WorkspaceScope;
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
        private ?Credits $credits = null,
        private ?WorkspaceScope $scope = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $apiKeysEnabled = ($user->getRole() === Role::ADMIN && $this->isAdminApiEnabled) || (bool) $this->isApiEnabled;
        $ws = $user->getCurrentWorkspace();

        return new JsonResponse([
            ...(new UserResource($user, [
                'private',
                'workspace',
                'profile',
                'preferences',
                'api_key',
            ]))->jsonSerialize(),
            'api_keys_enabled' => $apiKeysEnabled,
            'workspace_role' => $ws?->roleOf($user)?->value,
            // The teams this person leads in the company shown: their tracking and their assignments.
            'team_leads' => array_map(static fn($team): string => (string) $team->getId(), $ws?->teamsLedBy($user->getId()) ?? []),
            'credits_status' => ($this->credits !== null && $ws !== null && !$ws->isPersonal())
                ? ($this->scope !== null ? $this->scope->within($ws, fn(): array => $this->credits->statusFor($ws, $user)) : $this->credits->statusFor($ws, $user))
                : null,
        ]);
    }
}
