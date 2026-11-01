<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\GenerationFeedback;

use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Infrastructure\Repositories\DoctrineOrm\GenerationFeedbackRepository;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\GenerationFeedbackResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
final class ReadGenerationFeedbackRequestHandler extends GenerationFeedbackApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private GenerationFeedbackRepository $feedback,
        private LibraryItemAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $item = $this->items->ofId(new Id((string) $request->getAttribute('id')));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->access->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $item);

        $feedback = $this->feedback->forItemAndUser($item, $user);

        return new JsonResponse([
            'feedback' => $feedback ? new GenerationFeedbackResource($feedback) : null,
        ], headers: ['Cache-Control' => 'no-store, private']);
    }
}
