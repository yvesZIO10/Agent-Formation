<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Import\SharePointImportService;
use Microsoft\Application\SharePoint\SharePointSourceSynchronizationService;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The files of a source that stay out of the answers, by name and reason.
 * The owner chose the source; names of files a member may not open are not
 * shown to members.
 */
#[Route(path: '/[uuid:source_id]/files', method: RequestMethod::GET)]
final class ListSharePointSourceFilesRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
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

        $files = $this->imports->problemFiles($source->getBinding());
        $known = array_column($files, null, 'item_id');
        foreach (SharePointSourceSynchronizationService::issues($source) as $itemId => $issue) {
            if (!isset($known[(string) $itemId]) && is_array($issue)) {
                $files[] = [
                    'item_id' => (string) $itemId,
                    'name' => (string) ($issue['name'] ?? ''),
                    'url' => (string) ($issue['url'] ?? ''),
                    'reason' => (string) ($issue['reason'] ?? 'DISCOVERY_FAILED'),
                    'retry_id' => null,
                ];
            }
        }
        usort($files, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return new JsonResponse(['files' => array_map(
            static fn (array $file): array => array_diff_key($file, ['item_id' => true]),
            $files,
        )], headers: ['Cache-Control' => 'no-store']);
    }
}
