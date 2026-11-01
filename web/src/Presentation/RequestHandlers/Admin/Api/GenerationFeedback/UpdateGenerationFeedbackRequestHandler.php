<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\GenerationFeedback;

use Ai\Domain\ValueObjects\GenerationFeedbackStatus;
use Ai\Infrastructure\Repositories\DoctrineOrm\GenerationFeedbackRepository;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\GenerationFeedbackResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Role;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
/**
 * Coordinates validation, administrator lookup and feedback triage.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.StaticAccess)
 */
final class UpdateGenerationFeedbackRequestHandler extends GenerationFeedbackApi implements RequestHandlerInterface
{
    public function __construct(
        private GenerationFeedbackRepository $feedback,
        private UserRepositoryInterface $users,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'required|in:' . implode(',', array_map(
                static fn(GenerationFeedbackStatus $status): string => $status->value,
                GenerationFeedbackStatus::cases(),
            )),
            'assignee_id' => 'nullable|uuid',
        ]);

        $feedback = $this->feedback->ofId(new Id((string) $request->getAttribute('id')));
        if ($feedback === null) {
            throw new NotFoundException(param: 'id');
        }

        $payload = (array) $request->getParsedBody();
        $assignee = null;
        if (!empty($payload['assignee_id'])) {
            try {
                $assignee = $this->users->ofId(new Id((string) $payload['assignee_id']));
            } catch (UserNotFoundException $exception) {
                throw new ValidationException('Unknown assignee.', 'assignee_id', previous: $exception);
            }

            if ($assignee->getRole() !== Role::ADMIN) {
                throw new ValidationException('The assignee must be an administrator.', 'assignee_id');
            }
        }

        $feedback->triage(
            GenerationFeedbackStatus::from((string) $payload['status']),
            $assignee,
        );
        $this->feedback->flush();

        return new JsonResponse(
            new GenerationFeedbackResource($feedback),
            headers: ['Cache-Control' => 'no-store, private']
        );
    }
}
