<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\WatchFeedbackWriter;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Domain\Repositories\WatchAlertRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:alert_id]/feedback', method: RequestMethod::POST)]
final class CreateWatchAlertFeedbackRequestHandler extends WatchAlertsApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private Validator $validator,
        private WatchAlertRepositoryInterface $alerts,
        private WatchFeedbackWriter $writer,
    ) {
    }
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $this->validator->validateRequest($request, [
            'type' => 'required|string|in:useful,not_relevant,false_positive',
            'comment' => 'sometimes|nullable|string|max:2000',
        ]);
        $alert = $this->findAlert($request, $this->alerts, Permission::WORK_FOLDER_EDIT);
        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            return new JsonResponse(['error' => ['code' => 'forbidden']], StatusCode::FORBIDDEN);
        }
        $body = (array) $request->getParsedBody();
        $result = $this->writer->record(
            $alert,
            $user,
            (string) $body['type'],
            isset($body['comment']) ? (string) $body['comment'] : null,
        );

        return new JsonResponse(
            $result['payload'],
            $result['created'] ? StatusCode::CREATED : StatusCode::OK,
        );
    }
}
