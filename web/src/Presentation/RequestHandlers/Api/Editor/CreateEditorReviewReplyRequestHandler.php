<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorReviewStateService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\DateTimeResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]/review/comments/[:commentId]/replies', method: RequestMethod::POST)]
final class CreateEditorReviewReplyRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private EntityManagerInterface $em,
        private EditorReviewStateService $review,
        private ?\Presentation\Services\CommentMentions $mentions = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'text' => 'required|string',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_COMMENT
        );

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();
        [$state, $comment] = $this->review->addReply(
            $document,
            $user,
            (string) $request->getAttribute('commentId'),
            (string) $payload->text
        );

        if ($comment === null) {
            throw new NotFoundException(param: 'commentId');
        }

        $document->setEditorReviewState($state);
        $this->em->flush();
        // « @First Last »: the person named hears of it (e21).
        $this->mentions?->notify($document, $user, (string) $payload->text, (string) ($comment['id'] ?? ''));

        return new JsonResponse([
            'state' => $document->getEditorReviewState(),
            'version' => $document->getEditorReviewVersion(),
            'updated_at' => $document->getEditorReviewUpdatedAt()
                ? new DateTimeResource($document->getEditorReviewUpdatedAt())
                : null,
            'comment' => $comment,
        ]);
    }
}
