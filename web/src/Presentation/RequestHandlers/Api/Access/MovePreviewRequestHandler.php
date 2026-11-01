<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\ResourceMoveService;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/move-preview', method: RequestMethod::POST)]
final class MovePreviewRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private ResourceMoveService $moves,
        private WorkFolderRepositoryInterface $folders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$actor, $resource] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::MOVE,
        );

        try {
            $preview = $this->moves->preview(
                $actor,
                $resource,
                $this->destination($request),
            );
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'This resource cannot be moved to the selected folder.',
                'folder_id',
                previous: $exception,
            );
        }

        return new JsonResponse($preview);
    }

    protected function destination(ServerRequestInterface $request): ?WorkFolderEntity
    {
        $payload = (array) $request->getParsedBody();
        if (
            !array_key_exists('folder_id', $payload)
            || $payload['folder_id'] === null
            || $payload['folder_id'] === ''
        ) {
            return null;
        }
        if (!is_string($payload['folder_id'])) {
            throw new ValidationException('Invalid destination folder.', 'folder_id');
        }

        try {
            return $this->folders->ofId(new Id($payload['folder_id']));
        } catch (\Throwable $exception) {
            throw new NotFoundException(previous: $exception);
        }
    }
}
