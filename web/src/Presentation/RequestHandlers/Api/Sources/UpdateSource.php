<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Dataset\Application\Commands\UpdateDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateSource extends SourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private SourceAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new UpdateDataUnitCommand($request->getAttribute('id'));

        if (property_exists($payload, 'title')) {
            $cmd->setTitle($payload->title);
        }

        if (property_exists($payload, 'visibility')) {
            $cmd->setVisibility((int) $payload->visibility);
        }

        try {
            /** @var AbstractDataUnitEntity */
            $unit = $this->dispatcher->dispatch($cmd);
        } catch (DataUnitNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        match (true) {
            $unit instanceof FileUnitEntity =>
            $res = new FileUnitResource($unit),

            $unit instanceof LinkUnitEntity =>
            $res = new LinkUnitResource($unit),

            default => $res = null,
        };

        return new JsonResponse($res);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::EDIT,
            $user,
            $req->getAttribute('id')
        );

        $this->validator->validateRequest($req, [
            'title' => 'string',
            'visibility' => 'integer|in:0,1'
        ]);
    }
}
