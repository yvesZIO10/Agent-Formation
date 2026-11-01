<?php

declare(strict_types=1);

namespace Presentation\Services;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final readonly class WatchOverviewAction
{
    public function __construct(
        private WatchListRequestParser $filters,
        private WatchAccessScope $accessScope,
        private WatchListQueryService $queries,
        private WatchOverviewResponseFactory $responses,
    ) {
    }

    /** @param array{page:int,limit:int,offset:int} $pagination */
    public function respond(
        ServerRequestInterface $request,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $pagination,
    ): ResponseInterface {
        $filters = $this->filters->parse($request->getQueryParams());
        $folderIds = $this->accessScope->folderIdBytes($user, $workspace);
        $result = $this->queries->fetch(
            $workspace,
            $folderIds,
            $filters,
            $pagination,
        );

        return $this->responses->create($result, $pagination);
    }
}
