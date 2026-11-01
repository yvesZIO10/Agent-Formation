<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\AccessRole;
use Ai\Application\Services\EditorReviewStateService;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]/review/comments/[:commentId]', method: RequestMethod::DELETE)]
final class DeleteEditorReviewCommentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
        private EditorReviewStateService $review,
        private ?AccessDecisionService $access = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_COMMENT,
        );
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $canModerate = AccessPolicyMode::current() !== AccessPolicyMode::ENFORCE
            || ($this->access?->decide($user, $document)->role?->includes(AccessRole::MANAGER) ?? false);
        [$state, $comment] = $this->review->removeComment(
            $document,
            $user,
            (string) $request->getAttribute('commentId'),
            $canModerate,
        );
        if ($comment === null) {
            throw new NotFoundException(param: 'commentId');
        }

        $document->setEditorReviewState($state);
        $this->em->flush();

        return new JsonResponse(['deleted' => true, 'state' => $document->getEditorReviewState()]);
    }
}
