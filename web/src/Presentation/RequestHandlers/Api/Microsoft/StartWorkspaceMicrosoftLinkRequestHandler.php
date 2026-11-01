<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** Product-facing entry point; hides connection identifiers from the UI. */
#[Route(path: '/link/start', method: RequestMethod::GET)]
final class StartWorkspaceMicrosoftLinkRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    /** Where Microsoft sends the person back: the page they left, not an empty chat. */
    public const RETURN_COOKIE = 'avw_microsoft_link_return';

    /** Only these pages, so the link can never redirect anywhere else. */
    public static function safeReturnPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('~\A/app/(?:chat/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|sources)\z~', $path) === 1
            ? $path : null;
    }

    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $user,
            (string) $request->getAttribute('workspace_id'),
        );
        foreach ($this->connections->listForWorkspace($workspace->getId()) as $connection) {
            if ($connection->isActive()) {
                $response = new RedirectResponse(
                    '/api/workspaces/' . $workspace->getId()
                    . '/microsoft/connections/' . $connection->getId()
                    . '/delegated/start',
                );
                $return = self::safeReturnPath($request->getQueryParams()['return'] ?? null);

                // No page given: forget an earlier one rather than reuse it.
                return $response->withAddedHeader('Set-Cookie', sprintf(
                    '%s=%s; Path=/; Max-Age=%d; HttpOnly; Secure; SameSite=Lax',
                    self::RETURN_COOKIE,
                    rawurlencode($return ?? ''),
                    $return === null ? 0 : 900,
                ));
            }
        }
        throw new NotFoundException();
    }
}
