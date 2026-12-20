<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\CloudBrowserSessions;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Imports a browser `storageState` (cookies + localStorage for the target domain) directly
 * into an encrypted Cloud Browser Session without going through the remote login browser.
 */
#[Route(path: '/[uuid:id]/cloud-sessions/import', method: RequestMethod::POST)]
class CloudBrowserSessionImportRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private CloudBrowserSessions $sessions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id'),
        );

        $raw = (string) $request->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($decoded) ? $decoded : [];

        $targetUrl = is_string($payload['target_url'] ?? null) ? trim($payload['target_url']) : '';
        $label = is_string($payload['label'] ?? null) && trim($payload['label']) !== '' ? mb_substr(trim($payload['label']), 0, 120) : null;
        $storageState = is_array($payload['storage_state'] ?? null) ? $payload['storage_state'] : [];

        if ($targetUrl === '') {
            throw new HttpException(
                message: 'Veuillez indiquer l’adresse web du site.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_url',
            );
        }

        try {
            $session = $this->sessions->importStorageState($workspace, $user, $targetUrl, $storageState, $label);
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_storage_state',
                previous: $e,
            );
        }

        return new JsonResponse([
            'data' => CloudBrowserSessions::view($session),
            'message' => sprintf('Session synchronisée et chiffrée pour %s (30 jours).', $session->getDomain()),
        ], StatusCode::CREATED);
    }
}
