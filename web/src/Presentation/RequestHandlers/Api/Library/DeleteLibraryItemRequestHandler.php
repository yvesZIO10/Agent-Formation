<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessResourceResolver;
use Ai\Application\Commands\DeleteLibraryItemCommand;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use LogicException;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteLibraryItemRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $ac,
        private Dispatcher $dispatcher,
        private ?AccessResourceResolver $resolver = null,
        private ?ResourceTrashService $trash = null,
    ) {
    }

    /**
     * @throws NotFoundException
     * @throws NoHandlerFoundException
     * @throws LogicException
     * @throws HttpException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            $resolver = $this->resolver
                ?? throw new \LogicException('Access resource resolver is unavailable.');
            $resource = $resolver->resolve(
                ResourceType::LIBRARY_ITEM,
                new \Shared\Domain\ValueObjects\Id((string) $request->getAttribute('id')),
            );
            ($this->trash ?? throw new \LogicException('Resource trash service is unavailable.'))
                ->trash($request->getAttribute(UserEntity::class), $resource);
            return new EmptyResponse();
        }

        $cmd = new DeleteLibraryItemCommand($request->getAttribute("id"));

        try {
            $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        return new EmptyResponse();
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::LIBRARY_ITEM_DELETE,
            $user,
            $request->getAttribute("id")
        );
    }
}
