<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Subscriptions;

use Billing\Application\Commands\CreateSubscriptionCommand;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Admin\Api\SubscriptionResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateSubscriptionRequestHandler extends SubscriptionApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new CreateSubscriptionCommand(
            $payload->workspace_id,
            $payload->plan_id
        );
        // Given by the seat, as Claude Team: what the company counts on, at least the seat of its owner.
        if (isset($payload->creator_seats)) {
            $cmd->seats = [max(1, (int) $payload->creator_seats), (int) ($payload->learner_seats ?? 0)];
        }

        try {
            /** @var SubscriptionEntity */
            $sub = $this->dispatcher->dispatch($cmd);
        } catch (WorkspaceNotFoundException $th) {
            throw new HttpException(
                'Workspace not found',
                StatusCode::UNPROCESSABLE_ENTITY,
                'workspace_id',
                $th,
            );
        } catch (PlanNotFoundException $th) {
            throw new HttpException(
                'Plan not found',
                StatusCode::UNPROCESSABLE_ENTITY,
                'plan_id',
                $th,
            );
        }

        return new JsonResponse(
            new SubscriptionResource($sub, ["workspace", "plan"]),
            StatusCode::CREATED
        );
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'plan_id' => 'required|uuid',
            'workspace_id' => 'required|uuid',
            'creator_seats' => 'integer|min:1|max:1000',
            'learner_seats' => 'integer|min:0|max:100000',
        ]);
    }
}
