<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessResourceResolver;
use Dataset\Application\Commands\DeleteDataUnitCommand;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Dataset\Domain\Repositories\DataUnitRepositoryInterface;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Shared\Domain\ValueObjects\Id;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteSource extends SourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private SourceAccessControl $ac,
        private Dispatcher $dispatcher,
        private DataUnitRepositoryInterface $sources,
        private ?AccessResourceResolver $resolver = null,
        private ?ResourceTrashService $trash = null,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        $id = $request->getAttribute('id');

        if ($this->sources->isInUse(new Id($id))) {
            throw new HttpException(
                // A sentence, not the code (r20).
                __('This source is used by an assistant or a routine: remove it from there first.'),
                StatusCode::CONFLICT,
                'id',
                errorCode: 'source_in_use',
            );
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            $resource = ($this->resolver ?? throw new \LogicException('Access resource resolver is unavailable.'))
                ->resolve(ResourceType::DATA_UNIT, new Id((string) $id));
            ($this->trash ?? throw new \LogicException('Resource trash service is unavailable.'))
                ->trash($request->getAttribute(UserEntity::class), $resource);
            return new EmptyResponse();
        }

        try {
            $cmd = new DeleteDataUnitCommand($id);
            $this->dispatcher->dispatch($cmd);
        } catch (DataUnitNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        return new EmptyResponse();
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::DELETE,
            $user,
            $req->getAttribute('id')
        );
    }
}
