<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/** « Réessayer » on one file of a source. */
#[Route(path: '/[uuid:source_id]/files/[uuid:job_id]/retry', method: RequestMethod::POST)]
final class RetrySharePointSourceFileRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointSourceScopeRepositoryInterface $sources,
        private SharePointImportService $imports,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string) $request->getAttribute('workspace_id'));
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new NotFoundException(); }
        $source = $this->sources->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('source_id')));
        if ($source === null) { throw new NotFoundException(); }
        if (!$this->imports->requeueFile($source->getBinding(), (string) $request->getAttribute('job_id'))) {
            throw new HttpException('This file can’t be retried: its content is the cause.', StatusCode::CONFLICT, errorCode: 'SHAREPOINT_FILE_NOT_RETRYABLE');
        }

        return new JsonResponse(['state' => 'queued'], headers: ['Cache-Control' => 'no-store']);
    }
}
