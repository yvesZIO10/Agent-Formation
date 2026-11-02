<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\SubscriptionResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What the subscription screen shows beyond the plans and the orders. */
#[Route(path: '/overview', method: RequestMethod::GET)]
class BillingOverviewRequestHandler extends BillingApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private PaymentGatewayFactoryInterface $gateways,
        private QuotaService $quotas,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $user,
            $request->getAttribute(WorkspaceEntity::class)
        );

        $gateways = [];
        foreach ($this->gateways as $key => $gateway) {
            if ($gateway->isEnabled()) {
                $gateways[] = $key;
            }
        }

        $subscription = $ws->getSubscription();
        $plan = $ws->getEntitledSubscription()?->getPlan();
        $usage = $this->quotas->usage($ws);

        return new JsonResponse([
            'gateways' => $gateways,
            'subscription' => $subscription ? new SubscriptionResource($subscription) : null,
            'usage' => [
                'members' => [
                    'used' => $usage['members'],
                    'cap' => $plan ? Quota::MEMBERS->capOf($plan) : 0,
                ],
                'storage_bytes' => [
                    'used' => $usage['storage_bytes'],
                    'cap' => $plan ? Quota::STORAGE_BYTES->capOf($plan) : 0,
                ],
                'video_seconds' => [
                    'used' => $usage['video_seconds'],
                    'cap' => $plan ? Quota::VIDEO_SECONDS->capOf($plan) : 0,
                ],
            ],
        ]);
    }
}
