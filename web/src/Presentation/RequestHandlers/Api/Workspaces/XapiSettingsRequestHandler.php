<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\XapiConnector;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Workspace xAPI (Tin Can) 1.0.3 LRS integration settings, connection test & failed delivery retry (Lot 9, PR 3).
 * Restricted to company managers, admins and owners (`Permission::WORKSPACE_MANAGE`).
 */
#[Route(path: '/[uuid:id]/integrations/xapi', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/integrations/xapi', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/integrations/xapi/test', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/integrations/xapi/retry', method: RequestMethod::POST)]
class XapiSettingsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private XapiConnector $xapi,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));

        $path = $request->getUri()->getPath();
        $method = $request->getMethod();

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/test')) {
            try {
                $result = $this->xapi->testConnection($workspace, $user);
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_xapi_config');
            }

            return new JsonResponse(['data' => $result], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/retry')) {
            $result = $this->xapi->retryFailed($workspace);
            $deliveries = $this->xapi->statusAndDeliveries($workspace);

            return new JsonResponse(['data' => [
                'requeued' => $result['requeued'],
                'flush' => $result['flush'],
                'summary' => $deliveries['summary'],
                'deliveries' => $deliveries['deliveries'],
            ]], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PUT->value) {
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            try {
                $this->xapi->saveConfig($workspace, $user, is_array($body) ? $body : []);
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_xapi_config');
            }
        }

        $deliveries = $this->xapi->statusAndDeliveries($workspace);

        return new JsonResponse(['data' => [
            'config' => $this->xapi->config($workspace),
            'summary' => $deliveries['summary'],
            'deliveries' => $deliveries['deliveries'],
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
