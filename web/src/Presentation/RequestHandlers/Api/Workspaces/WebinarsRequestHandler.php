<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Webinars;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Company Webinar Studio API (Lot 10, PR 1): create, edit, schedule, duplicate, delete
 * and manage ordered Run-of-Show slide decks. Restricted to creators, admins and owners.
 */
#[Route(path: '/[uuid:id]/webinars', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/slides', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/webinars/[uuid:wid]/duplicate', method: RequestMethod::POST)]
class WebinarsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Webinars $webinars,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        $method = $request->getMethod();
        $wid = $request->getAttribute('wid');
        $path = $request->getUri()->getPath();

        if ($wid === null) {
            if ($method === RequestMethod::POST->value) {
                $body = self::body($request);
                try {
                    $created = $this->webinars->create($workspace, $user, $body);
                } catch (InvalidArgumentException $e) {
                    throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar');
                }

                return new JsonResponse(['data' => $created], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
            }

            return new JsonResponse(['data' => $this->webinars->list($workspace)], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/duplicate')) {
            $copy = $this->webinars->duplicate($workspace, $user, (string) $wid)
                ?? throw new NotFoundException(param: 'wid');

            return new JsonResponse(['data' => $copy], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PUT->value && str_ends_with($path, '/slides')) {
            $body = self::body($request);
            $slides = is_array($body['slides'] ?? null) ? $body['slides'] : [];
            try {
                $updated = $this->webinars->replaceSlides($workspace, $user, (string) $wid, $slides);
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar_slides');
            }
            if ($updated === null) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::PATCH->value) {
            try {
                $updated = $this->webinars->update($workspace, $user, (string) $wid, self::body($request));
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar');
            }
            if ($updated === null) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['data' => $updated], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::DELETE->value) {
            if (!$this->webinars->delete($workspace, $user, (string) $wid)) {
                throw new NotFoundException(param: 'wid');
            }

            return new JsonResponse(['deleted' => true], headers: ['Cache-Control' => 'no-store']);
        }

        $view = $this->webinars->find($workspace, (string) $wid)
            ?? throw new NotFoundException(param: 'wid');

        return new JsonResponse(['data' => $view], headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array<string,mixed> */
    private static function body(ServerRequestInterface $request): array
    {
        $decoded = json_decode((string) json_encode($request->getParsedBody()), true);

        return is_array($decoded) ? $decoded : [];
    }
}
