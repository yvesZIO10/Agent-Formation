<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Library;
use Learning\Domain\Entities\CategoryEntity;
use Learning\Domain\Entities\SoftwareEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * What the catalogue is sorted by (lot 6, palier 1): the software of the
 * company, made with their first tutorial and renamed here, and its
 * categories. Read by every member, the catalogue filters on them; changed by
 * who makes the tutorials.
 */
#[Route(path: '/[uuid:id]/software', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/software/[uuid:hid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/software/[uuid:hid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/categories', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/categories', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/categories/[uuid:hid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/categories/[uuid:hid]', method: RequestMethod::DELETE)]
class LibraryHeadingsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Library $library,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $software = str_contains($request->getUri()->getPath(), '/software');

        $workspace = $this->ac->getGrantedWorkspace(
            $method === RequestMethod::GET->value ? Permission::WORKSPACE_READ : Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id'),
        );

        if ($method === RequestMethod::GET->value) {
            return new JsonResponse(['object' => 'list', 'data' => $software ? $this->library->software() : $this->library->categories()]);
        }

        $body = $request->getParsedBody();
        $name = is_object($body) && is_string($body->name ?? null) ? $body->name : '';

        try {
            if ($method === RequestMethod::POST->value) {
                $parent = is_object($body) ? ($body->parent_id ?? null) : null;

                return new JsonResponse(['data' => $this->library->addCategory($workspace, $name, $parent)], StatusCode::CREATED);
            }

            try {
                $heading = $this->library->filed($software ? SoftwareEntity::class : CategoryEntity::class, $request->getAttribute('hid'), $workspace);
            } catch (InvalidArgumentException) {
                $heading = null;
            }
            if ($heading === null) {
                throw new NotFoundException(param: 'hid');
            }

            if ($heading instanceof SoftwareEntity) {
                if ($method === RequestMethod::DELETE->value) {
                    $this->library->removeSoftware($heading);

                    return new EmptyResponse();
                }
                $hasName = is_object($body) && property_exists($body, 'name');
                $hasVersion = is_object($body) && property_exists($body, 'version');
                if (!$hasName && !$hasVersion) {
                    throw new InvalidArgumentException('Indiquez un nom ou une version de logiciel.');
                }
                $nextName = $hasName ? (is_string($body->name) ? $body->name : '') : null;
                $nextVersion = $hasVersion ? (is_string($body->version) ? $body->version : ($body->version === null ? null : throw new InvalidArgumentException('La version du logiciel doit être un texte.'))) : null;

                return new JsonResponse(['data' => $this->library->updateSoftware($heading, $nextName, $nextVersion, $hasVersion)]);
            }
            if ($method === RequestMethod::DELETE->value) {
                $this->library->removeCategory($heading);

                return new EmptyResponse();
            }

            return new JsonResponse(['data' => $this->library->renameCategory($heading, $name)]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_heading',
            );
        }
    }
}
