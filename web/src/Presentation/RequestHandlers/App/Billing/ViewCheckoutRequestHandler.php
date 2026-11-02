<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Billing;

use Billing\Application\Commands\ReadPlanCommand;
use Billing\Domain\Entities\PlanEntity;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Exception;
use Presentation\Resources\Api\PlanResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Symfony\Component\Intl\Countries;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/checkout/[uuid:id]', method: RequestMethod::GET)]
class ViewCheckoutRequestHandler extends BillingView implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PaymentGatewayFactoryInterface $factory,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $user->getCurrentWorkspace();

        try {
            $plan = $this->getPlan($id, $ws);
        } catch (Exception $e) {
            return new RedirectResponse('/app/billing/plans');
        }

        $data = [
            'plan' => new PlanResource($plan),
            'countries' => Countries::getNames(),
            'states' => [
                'AL' => 'Alabama',
                'AK' => 'Alaska',
                'AZ' => 'Arizona',
                'AR' => 'Arkansas',
                'CA' => 'California',
                'CO' => 'Colorado',
                'CT' => 'Connecticut',
                'DE' => 'Delaware',
                'FL' => 'Florida',
                'GA' => 'Georgia',
                'HI' => 'Hawaii',
                'ID' => 'Idaho',
                'IL' => 'Illinois',
                'IN' => 'Indiana',
                'IA' => 'Iowa',
                'KS' => 'Kansas',
                'KY' => 'Kentucky',
                'LA' => 'Louisiana',
                'ME' => 'Maine',
                'MD' => 'Maryland',
                'MA' => 'Massachusetts',
                'MI' => 'Michigan',
                'MN' => 'Minnesota',
                'MS' => 'Mississippi',
                'MO' => 'Missouri',
                'MT' => 'Montana',
                'NE' => 'Nebraska',
                'NV' => 'Nevada',
                'NH' => 'New Hampshire',
                'NJ' => 'New Jersey',
                'NM' => 'New Mexico',
                'NY' => 'New York',
                'NC' => 'North Carolina',
                'ND' => 'North Dakota',
                'OH' => 'Ohio',
                'OK' => 'Oklahoma',
                'OR' => 'Oregon',
                'PA' => 'Pennsylvania',
                'RI' => 'Rhode Island',
                'SC' => 'South Carolina',
                'SD' => 'South Dakota',
                'TN' => 'Tennessee',
                'TX' => 'Texas',
                'UT' => 'Utah',
                'VT' => 'Vermont',
                'VA' => 'Virginia',
                'WA' => 'Washington',
                'WV' => 'West Virginia',
                'WI' => 'Wisconsin',
                'WY' => 'Wyoming',
            ]
        ];

        $data = array_merge($data, $this->getGateways($plan));

        return new ViewResponse(
            '/templates/app/billing/checkout.twig',
            $data
        );
    }

    private function getPlan(
        string $id,
        WorkspaceEntity $ws
    ): PlanEntity {
        $command = new ReadPlanCommand($id);
        /** @var PlanEntity */
        $plan = $this->dispatcher->dispatch($command);

        if (!$plan->isAvailable()) {
            throw new Exception('Plan is not available');
        }

        if ($plan->getPrice()->value <= 0) {
            if (
                $ws->getSubscription()
                && $ws->getSubscription()->getPlan()->getPrice()->value <= 0
            ) {
                throw new Exception('Workspace has a free plan');
            }
        }

        return $plan;
    }

    private function getGateways(PlanEntity $plan): array
    {
        $gateways = [];

        foreach ($this->factory as $key => $gateway) {
            try {
                $gateways[$key] = $this->factory->createAvailableForPlan($key, $plan);
            } catch (\Throwable) {
                continue;
            }
        }

        return [
            'gateways' => $gateways,
        ];
    }
}
