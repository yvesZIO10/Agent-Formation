<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\TrainingRequestEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Library;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The library of the company (lot 6, palier 1): its tutorials with a video
 * ready, and what a creator changes on one: its words, its software, archived
 * or not. Closed to the learners: a course is what they are shown.
 */
#[Route(path: '/[uuid:id]/library', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/library/[uuid:rid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/library/[uuid:rid]', method: RequestMethod::DELETE)]
class LibraryRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private Library $library,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        if ($request->getMethod() === RequestMethod::GET->value) {
            $query = $request->getQueryParams();
            if (!isset($query['limit'])) {
                return new JsonResponse(['object' => 'list', 'data' => $this->library->items()]);
            }
            $limit = max(1, min(100, (int) $query['limit']));
            $offset = max(0, (int) ($query['offset'] ?? 0));
            if (isset($query['state'])) {
                return new JsonResponse($this->library->gallery(
                    $workspace,
                    (string) $query['state'],
                    (string) ($query['q'] ?? ''),
                    (string) ($query['sort'] ?? ''),
                    $limit,
                    $offset
                ));
            }
            $items = $this->library->items($limit + 1, $offset);

            return new JsonResponse([
                'object' => 'list',
                'data' => array_slice($items, 0, $limit),
                'next_offset' => count($items) > $limit ? $offset + $limit : null,
            ]);
        }

        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('rid')));
        if (
            !$training instanceof TrainingRequestEntity
            || !$training->getWorkspace()->getId()->equals($workspace->getId())
            || $this->library->latest($training) === null
        ) {
            throw new NotFoundException(param: 'rid');
        }

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            try {
                $this->library->removeTutorial($training);
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(
                    message: $invalid->getMessage(),
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'tutorial_in_use',
                );
            }

            return new EmptyResponse();
        }

        $changes = json_decode((string) json_encode($request->getParsedBody()), true);

        try {
            return new JsonResponse(['data' => $this->library->edit($training, is_array($changes) ? $changes : [])]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_tutorial',
            );
        }
    }
}
