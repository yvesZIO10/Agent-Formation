<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\PlanEntitlements;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Payouts;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * The sales of a company on the market place (lot 6, palier 6, PR 5), for its owner and its admins: what each
 * sale brings, net of the commission and of the Paystack fees, and the payouts. The account the sales are paid
 * on is the owner's alone, as the subscription.
 */
#[Route(path: '/[uuid:id]/sales', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/payout-account/banks', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/payout-account', method: RequestMethod::PUT)]
class SalesRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Payouts $payouts,
        private Paystack $paystack,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();
        if (str_ends_with($path, '/sales')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
            $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_MARKETPLACE_SALES);

            return new JsonResponse(['data' => $this->payouts->of($workspace) + [
                'account' => $this->payouts->account($workspace),
                'may_edit_account' => $this->ac->roleOf($user, $workspace) === WorkspaceMembershipRole::OWNER,
            ]], headers: ['Cache-Control' => 'no-store']);
        }

        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, $request->getAttribute('id'));
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_MARKETPLACE_SALES);
        try {
            if (str_ends_with($path, '/banks')) {
                return new JsonResponse(['object' => 'list', 'data' => $this->paystack->banks()], headers: ['Cache-Control' => 'no-store']);
            }
            $this->payouts->saveAccount($workspace, $this->payload($request), $user);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_payout_account');
        } catch (PaymentException) {
            throw new HttpException(message: 'Paystack refused this account: check the bank or the operator, and the number.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_payout_account');
        }

        return new JsonResponse(['data' => $this->payouts->account($workspace)], headers: ['Cache-Control' => 'no-store']);
    }
}
