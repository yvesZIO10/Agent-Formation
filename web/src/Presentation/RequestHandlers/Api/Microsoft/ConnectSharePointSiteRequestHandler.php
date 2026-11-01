<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointAuthorizationRequiredException;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/sites', method: RequestMethod::POST)]
final class ConnectSharePointSiteRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkspaceKnowledgeAccessControl $access, private MicrosoftTenantConnectionRepositoryInterface $connections, private MicrosoftWorkspaceIdentityRepositoryInterface $identities, private SharePointConnectionService $service, private SharePointUrlPolicy $urls)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['site' => 'required|string|max:2048']);
/** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string)$request->getAttribute('workspace_id'));
        $connection = $this->connections->findForWorkspaceAndId($workspace->getId(), new Id((string)$request->getAttribute('connection_id')));
        if ($connection === null || $connection->getDelegatedClientId() === null) {
            throw new NotFoundException();
        } $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $user);
        if ($identity === null) {
            throw new NotFoundException();
        } /** @var object{site:string} $body */ $body = $request->getParsedBody();
        // A plain message instead of an unexpected error for an address that
        // is not a SharePoint site (a site id has no slash).
        try {
            if (str_contains($body->site, '/')) {
                $this->urls->canonicalize(trim($body->site));
            }
        } catch (\DomainException $exception) {
            throw new HttpException('This address isn’t a SharePoint site address.', StatusCode::UNPROCESSABLE_ENTITY, 'site', $exception, 'SHAREPOINT_SITE_ADDRESS_INVALID');
        }
        try {
            $site = $this->service->connectSite($user, $connection, new GraphSecurityContext($workspace->getId(), $connection->getId(), $connection->getTenantId(), $connection->getDelegatedClientId(), GraphAccessMode::DELEGATED, 'site_connect', $identity->getObjectId()), $body->site);
        } catch (GraphClientException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }
            throw new HttpException('Microsoft doesn’t know any SharePoint site at this address.', StatusCode::UNPROCESSABLE_ENTITY, 'site', $exception, 'SHAREPOINT_SITE_NOT_FOUND');
        } catch (SharePointAuthorizationRequiredException $exception) {
            throw new HttpException(
                'Microsoft 365 authorization for this SharePoint site isn’t complete.',
                StatusCode::UNPROCESSABLE_ENTITY,
                'site',
                $exception,
                'SHAREPOINT_SITE_AUTHORIZATION_REQUIRED',
                [
                    'action' => 'complete_microsoft_authorization',
                    // What the owner hands to the Microsoft administrator:
                    // which applications still need read access to which site.
                    'missing' => $exception->missing,
                    'site_id' => $exception->siteId,
                    'applications' => [
                        'delegated' => $connection->getDelegatedClientId()?->value,
                        'service' => $connection->getServiceClientId()?->value,
                    ],
                ],
            );
        }
        return new JsonResponse(['id' => (string)$site->getId(),'state' => $site->getState()->value,'site_ref' => substr(hash('sha256', $site->getSiteId()), 0, 12),'hostname' => $site->getHostname()], headers:['Cache-Control' => 'no-store']);
    }
}
