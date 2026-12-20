<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\Credits;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 4b: the owner caps what each member may spend over the 30 days of the plan's credits, as the
 * minutes once had. Empty: no cap. Only members of the company.
 */
#[Route(path: '/caps', method: RequestMethod::PUT)]
class CreditCapsRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, $request->getAttribute(WorkspaceEntity::class));
        $members = [];
        foreach ($workspace->getUsers() as $member) {
            $members[(string) $member->getId()->getValue()] = true;
        }
        $body = json_decode(json_encode($request->getParsedBody() ?? []), true);
        if (!is_array($body)) {
            $body = [];
        }
        $defaultLearnerCapProvided = array_key_exists('default_learner_cap', $body);
        $defaultLearnerCap = null;
        if ($defaultLearnerCapProvided) {
            $rawDefault = $body['default_learner_cap'];
            if ($rawDefault !== null && $rawDefault !== '') {
                if (!is_numeric($rawDefault) || (float) $rawDefault < 0) {
                    throw new HttpException(message: 'A cap is a number of credits, for a member of the company.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cap');
                }
                $defaultLearnerCap = (float) $rawDefault;
            }
        }
        $caps = [];
        foreach (is_array($body['members'] ?? null) ? $body['members'] : [] as $row) {
            $id = is_array($row) && is_string($row['id'] ?? null) ? strtolower($row['id']) : '';
            $cap = $row['cap'] ?? null;
            if (!isset($members[$id]) || ($cap !== null && (!is_numeric($cap) || (float) $cap < 0))) {
                throw new HttpException(message: 'A cap is a number of credits, for a member of the company.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_cap');
            }
            $caps[$id] = $cap === null ? null : (float) $cap;
        }
        if ($defaultLearnerCapProvided) {
            $this->credits->setDefaultLearnerCap($workspace, $defaultLearnerCap);
        }
        $this->credits->setCaps($workspace, $caps);

        return new JsonResponse([
            'saved' => count($caps),
            'default_learner_cap' => $this->credits->defaultLearnerCap($workspace),
        ]);
    }
}
