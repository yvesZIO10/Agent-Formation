<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\GenerationFeedback;

use Ai\Application\Services\GenerationFeedbackContextFactory;
use Ai\Domain\Entities\GenerationFeedbackEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\GenerationFeedbackCategory;
use Ai\Domain\ValueObjects\GenerationFeedbackSentiment;
use Ai\Domain\ValueObjects\GenerationFeedbackSurface;
use Ai\Infrastructure\Repositories\DoctrineOrm\GenerationFeedbackRepository;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\GenerationFeedbackResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
/**
 * Coordinates validation, access control and persistence for one feedback.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
final class UpsertGenerationFeedbackRequestHandler extends GenerationFeedbackApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemRepositoryInterface $items,
        private GenerationFeedbackRepository $feedback,
        private LibraryItemAccessControl $access,
        private GenerationFeedbackContextFactory $context,
        private Validator $validator,
        #[Inject('version')]
        private string $version,
    ) {
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'sentiment' => 'required|in:' . implode(',', array_map(
                static fn(GenerationFeedbackSentiment $sentiment): string => $sentiment->value,
                GenerationFeedbackSentiment::cases(),
            )),
            'category' => 'required|in:' . implode(',', array_map(
                static fn(GenerationFeedbackCategory $category): string => $category->value,
                GenerationFeedbackCategory::cases(),
            )),
            'surface' => 'required|in:' . implode(',', array_map(
                static fn(GenerationFeedbackSurface $surface): string => $surface->value,
                GenerationFeedbackSurface::cases(),
            )),
            'comment' => 'nullable|string|max:' . GenerationFeedbackEntity::MAX_COMMENT_LENGTH,
        ]);

        try {
            $item = $this->items->ofId(new Id((string) $request->getAttribute('id')));
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->access->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $item);

        $payload = (array) $request->getParsedBody();
        $sentiment = GenerationFeedbackSentiment::from((string) $payload['sentiment']);
        $category = GenerationFeedbackCategory::from((string) $payload['category']);
        $surface = GenerationFeedbackSurface::from((string) $payload['surface']);
        $comment = isset($payload['comment']) ? (string) $payload['comment'] : null;

        try {
            $resultType = $this->context->resultType($item);
            $this->context->assertSurfaceSupports($surface, $resultType);
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityException(
                'Feedback is not available for this result.',
                'id',
                $exception,
            );
        }

        $errorCode = $this->context->safeErrorCode($item);

        $feedback = $this->feedback->forItemAndUser($item, $user);
        $created = $feedback === null;

        if ($feedback !== null) {
            $feedback->updateFromUser(
                $sentiment,
                $category,
                $surface,
                $item->getState(),
                $errorCode,
                $comment,
            );
        }

        if ($feedback === null) {
            $feedback = new GenerationFeedbackEntity(
                $item,
                $user,
                $sentiment,
                $category,
                $surface,
                $resultType,
                $this->version,
                $item->getModel()->value,
                $errorCode,
                $item->getState(),
                $comment,
            );
            $this->feedback->add($feedback);
        }

        $this->feedback->flush();

        return new JsonResponse(
            new GenerationFeedbackResource($feedback),
            $created ? StatusCode::CREATED : StatusCode::OK,
            headers: ['Cache-Control' => 'no-store, private']
        );
    }
}
