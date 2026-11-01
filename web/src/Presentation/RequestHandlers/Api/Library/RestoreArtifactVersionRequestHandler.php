<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\RestoreArtifactVersionCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\ArtifactVersionNotFoundException;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ArtifactResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Route(path: '/[uuid:id]/restore', method: RequestMethod::POST)]
class RestoreArtifactVersionRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private Validator $validator,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'version' => 'required|integer',
        ]);

        $payload = (object) $request->getParsedBody();

        $cmd = new RestoreArtifactVersionCommand(
            $request->getAttribute('id'),
            (int) $payload->version,
        );

        try {
            /** @var ArtifactEntity */
            $artifact = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException | ArtifactVersionNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        // Every revision comes back, so the panel can move to the restored
        // state and keep stepping without another request.
        return new JsonResponse(new ArtifactResource($artifact, ['versions']));
    }
}
