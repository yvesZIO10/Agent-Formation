<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CompanyLogos;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * The logo of the company (lot 5, D): read by its members, set or removed
 * by those who manage it. Another company gets a 404.
 */
#[Route(path: '/[uuid:id]/logo', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/logo', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/logo', method: RequestMethod::DELETE)]
class WorkspaceLogoRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CompanyLogos $logos,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        // Read by its members, and by the buyers of its courses on the market place (lot 6, palier 6, PR 3).
        $workspace = $method === 'GET'
            ? $this->ac->getLearningWorkspace($user, $request->getAttribute('id'))
            : $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        if ($method === 'GET') {
            $png = $this->logos->png($workspace) ?? throw new NotFoundException(param: 'logo');
            $stream = new Stream('php://temp', 'wb+');
            $stream->write($png);
            $stream->rewind();

            return new Response($stream, StatusCode::OK, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
        }

        if ($method === 'DELETE') {
            $this->logos->remove($workspace);
        } else {
            $file = $request->getUploadedFiles()['logo'] ?? null;
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                throw new ValidationException('Un fichier est attendu.', 'logo');
            }
            try {
                $this->logos->save($workspace, $file);
            } catch (InvalidArgumentException $e) {
                throw new ValidationException($e->getMessage(), 'logo');
            }
        }
        $this->audit->recordBestEffort(
            $method === 'DELETE' ? 'workspace.logo.removed' : 'workspace.logo.updated',
            'success',
            'user',
            (string) $user->getId(),
            'workspace',
            (string) $workspace->getId(),
            (string) $workspace->getId(),
        );

        return $method === 'DELETE'
            ? new EmptyResponse()
            : new JsonResponse(['logo_url' => CompanyLogos::url($workspace)]);
    }
}
