<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\DateTimeResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]/review', method: RequestMethod::PATCH)]
class UpdateEditorReviewRequestHandler extends EditorApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private EntityManagerInterface $em
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'state' => 'required|array',
            'version' => 'sometimes|integer',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );

        $payload = (object) $request->getParsedBody();

        if (
            property_exists($payload, 'version')
            && (int) $payload->version < $document->getEditorReviewVersion()
        ) {
            return new JsonResponse([
                'message' => __('Comments changed in another tab. Reload the review state before saving again.'),
                'state' => $document->getEditorReviewState(),
                'version' => $document->getEditorReviewVersion(),
                'updated_at' => $document->getEditorReviewUpdatedAt()
                    ? new DateTimeResource($document->getEditorReviewUpdatedAt())
                    : null,
            ], StatusCode::CONFLICT);
        }

        $document->setEditorReviewState(
            is_array($payload->state) ? $payload->state : (array) $payload->state,
            property_exists($payload, 'version') ? (int) $payload->version : null
        );

        $this->em->flush();

        return new JsonResponse([
            'state' => $document->getEditorReviewState(),
            'version' => $document->getEditorReviewVersion(),
            'updated_at' => $document->getEditorReviewUpdatedAt()
                ? new DateTimeResource($document->getEditorReviewUpdatedAt())
                : null,
        ]);
    }
}
