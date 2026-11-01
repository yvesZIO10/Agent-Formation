<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WatchSignalResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Presentation\Validation\WatchRequestValues;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Watch\Application\Services\WatchFeatureGate;
use Watch\Application\Services\WatchAlertManager;
use Watch\Application\Services\WatchNotificationService;
use Watch\Domain\Repositories\WatchSignalRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/[uuid:signal_id]/review', method: RequestMethod::POST)]
final class ReviewWatchSignalRequestHandler extends WatchSignalsApi implements RequestHandlerInterface
{
    public function __construct(
        private WatchFeatureGate $feature,
        private Validator $validator,
        private WatchSignalRepositoryInterface $signals,
        private WatchAlertManager $alertManager,
        private WatchNotificationService $notifications,
        private WatchRequestValues $values,
    ) {
    }
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->feature->assertEnabled($request->getAttribute(WorkspaceEntity::class));
        $this->validator->validateRequest($request, [
            'disposition' => 'required|string|in:review,digest,immediate,dismissed',
            'note' => 'sometimes|nullable|string|max:2000',
        ]);
        $signal = $this->findSignal($request, $this->signals, Permission::WORK_FOLDER_EDIT);
        $body = (array) $request->getParsedBody();
        $disposition = $this->values->signalDisposition(
            (string) $body['disposition'],
        );
        $signal->review($disposition, isset($body['note']) ? (string) $body['note'] : null);
        $this->signals->flush();
        if ($disposition->value === 'immediate') {
            $alert = $this->alertManager->ensureForSignal($signal);
            if ($alert !== null) {
                $this->notifications->deliverAlert($alert);
            }
        }
        return new JsonResponse(new WatchSignalResource($signal));
    }
}
