<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Ai\Domain\Exceptions\ApiException;
use Dataset\Application\Commands\IndexDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/**
 * Reprendre l'indexation d'une source entrée sans vecteur, sans la téléverser
 * à nouveau.
 */
#[Route(path: '/[uuid:id]/index', method: RequestMethod::POST)]
class IndexSource extends SourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private SourceAccessControl $ac,
        private Dispatcher $dispatcher
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::EDIT,
            $user,
            $request->getAttribute('id')
        );

        try {
            /** @var AbstractDataUnitEntity */
            $unit = $this->dispatcher->dispatch(
                new IndexDataUnitCommand($request->getAttribute('id'))
            );
        } catch (DataUnitNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        } catch (ApiException $th) {
            // Le message du fournisseur reste au journal : la personne a
            // besoin de savoir que c'est à retenter, pas de le lire.
            throw new HttpException(
                message: 'Indexing failed: the embeddings provider didn’t respond. Try again later.',
                statusCode: StatusCode::BAD_GATEWAY,
                previous: $th,
                errorCode: 'source_index_unavailable',
            );
        }

        match (true) {
            $unit instanceof FileUnitEntity => $res = new FileUnitResource($unit),
            $unit instanceof LinkUnitEntity => $res = new LinkUnitResource($unit),
            default => $res = null,
        };

        return new JsonResponse($res);
    }
}
