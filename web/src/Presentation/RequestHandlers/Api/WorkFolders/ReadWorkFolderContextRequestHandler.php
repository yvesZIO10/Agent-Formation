<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:id]/context', method: RequestMethod::GET)]
class ReadWorkFolderContextRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderContextBuilder $contextBuilder
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_READ);
        $params = (object) $request->getQueryParams();
        $topN = max(1, min(16, (int) ($params->top_n ?? 8)));
        $blocks = $this->contextBuilder->relevantBlocks($folder);

        return new JsonResponse([
            'object' => 'work_folder_context',
            'work_folder_id' => (string) $folder->getId(),
            'work_folder_name' => $folder->getName(),
            'work_folder_type' => $folder->getType()->value,
            'context' => $this->contextBuilder->build($folder),
            'relevant_context' => array_slice($blocks, 0, $topN),
            'retrieval' => [
                'strategy' => 'work_folder_snapshot',
                'returned_count' => min($topN, count($blocks)),
                'candidate_count' => count($blocks),
            ],
        ]);
    }
}
