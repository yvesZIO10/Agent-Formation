<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Presentations;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi;
use Presentation\Resources\Api\ClientPresentationResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:folder_id]/presentations', method: RequestMethod::POST)]
class CreateWorkFolderPresentationRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);

        $presentation = null;
        foreach (
            $this->presentations
                ->filterByFolder($folder)
                ->filterByUser($user)
                ->sortByUpdated(SortDirection::DESC)
                ->setMaxResults(new MaxResults(1)) as $candidate
        ) {
            $presentation = $candidate;
            break;
        }

        if (!$presentation instanceof ClientPresentationEntity) {
            $presentation = new ClientPresentationEntity(
                $workspace,
                $user,
                $folder,
                __('Presentation - :name', [':name' => $folder->getName()]),
                [
                    'time' => (int) floor(microtime(true) * 1000),
                    'blocks' => [[
                        'id' => 'intro-' . bin2hex(random_bytes(6)),
                        'type' => 'header',
                        'data' => [
                            'text' => __('Presentation - :name', [':name' => $folder->getName()]),
                            'level' => 1,
                        ],
                    ]],
                    'version' => '2.0.0',
                ]
            );
            $presentation->setMetadata([
                'template' => 'project_presentation',
                'folder_type' => $folder->getType()->value,
            ]);
            $this->presentations->add($presentation)->flush();
        }

        return new JsonResponse(
            new ClientPresentationResource(
                $presentation,
                [],
                []
            ),
            StatusCode::CREATED
        );
    }
}
