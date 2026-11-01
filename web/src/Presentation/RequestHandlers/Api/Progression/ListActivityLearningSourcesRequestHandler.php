<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\ActivityLearningSourceResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Progression\Domain\Repositories\ActivityLearningSourceRepositoryInterface;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::GET)]
class ListActivityLearningSourcesRequestHandler extends ProgressionSourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private ActivityLearningSourceRepositoryInterface $sources
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $this->denyUnlessProgressionGranted(Permission::PROGRESSION_READ, $request, $workspace);

        $params = (object) $request->getQueryParams();
        $sources = $this->sources->filterByWorkspace($workspace)->filterByUser($user);

        if (property_exists($params, 'source_type') && $params->source_type) {
            $sources = $sources->filterByType(ActivityLearningSourceType::from((string) $params->source_type));
        }

        if (property_exists($params, 'limit')) {
            $sources = $sources->setMaxResults(new MaxResults(max(1, (int) $params->limit)));
        }

        $res = new ListResource();
        foreach ($sources->sortByCreated(SortDirection::DESC) as $source) {
            $res->pushData(new ActivityLearningSourceResource($source));
        }

        return new JsonResponse($res);
    }
}
