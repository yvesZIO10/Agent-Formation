<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\OrganizationRoles;
use Assistant\Application\WorkspaceKnowledge;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/** Streams a private Knowledge Base file or visual asset inline (for previews) or as download. */
#[Route(path: '/[uuid:id]/knowledge/items/[uuid:kid]/file', method: RequestMethod::GET)]
class KnowledgeItemFileRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
        private OrganizationRoles $orgRoles,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $wsId);
        $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';
        $isCreator = in_array($wsRole, ['owner', 'admin', 'creator'], true);
        $kid = (string) $request->getAttribute('kid');

        try {
            $asset = $this->knowledge->readAssetBinary(
                $workspace,
                $kid,
                !$isCreator,
                $isCreator ? null : $user,
                $this->orgRoles,
            );
        } catch (RuntimeException) {
            throw new NotFoundException(param: 'kid');
        }

        $download = ($request->getQueryParams()['download'] ?? null) === '1';
        $safeInline = in_array($asset['mime'], [
            'image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/svg+xml',
            'audio/mpeg', 'audio/wav', 'audio/x-wav', 'audio/mp4', 'audio/ogg', 'audio/webm',
            'video/mp4', 'video/webm', 'application/pdf',
        ], true);
        $disposition = (!$download && $safeInline) ? 'inline' : 'attachment';
        $filename = preg_replace('/[^a-zA-Z0-9._ -]+/', '_', $asset['name']) ?: 'asset';

        $stream = (new StreamFactory())->createStream($asset['bytes']);

        return (new Response($stream, StatusCode::OK->value))
            ->withHeader('Content-Type', $asset['mime'])
            ->withHeader('Content-Length', (string) strlen($asset['bytes']))
            ->withHeader('Content-Disposition', sprintf('%s; filename="%s"', $disposition, $filename))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self' data:; media-src 'self'; sandbox")
            ->withHeader('Cache-Control', 'private, max-age=300');
    }
}
