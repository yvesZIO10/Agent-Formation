<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Assistants;

use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Exceptions\CategoryNotFoundException;
use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Application\Commands\UpdateAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\ValueObjects\Status;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\AssistantResource;
use Presentation\Response\JsonResponse;
use Presentation\Services\AssistantAvatarService;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Throwable;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateAssistantRequestHandler extends AssistantsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private AssistantAvatarService $avatars,
    ) {
    }

    /**
     * @throws ValidationException
     * @throws NotFoundException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        $cmd = new UpdateAssistantCommand($request->getAttribute('id'));
        $oldAvatar = null;
        $newAvatar = null;

        if (property_exists($payload, 'name')) {
            $cmd->setName($payload->name);
        }

        if (property_exists($payload, 'expertise')) {
            $cmd->setExpertise($payload->expertise ?: null);
        }

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description ?: null);
        }

        if (property_exists($payload, 'instructions')) {
            $cmd->setInstructions($payload->instructions ?: null);
        }

        if (property_exists($payload, 'avatar')) {
            /** @var AssistantEntity $avatarOwner */
            $avatarOwner = $this->dispatcher->dispatch(new ReadAssistantCommand(
                $request->getAttribute('id')
            ));
            $oldAvatar = $avatarOwner->getAvatar()->value;
            $newAvatar = $this->getAvatarUrl($payload->avatar);
            $cmd->setAvatar($newAvatar);
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        if (property_exists($payload, 'model')) {
            $cmd->setModel($payload->model ?: null);
        }

        if (property_exists($payload, 'category_id')) {
            $cmd->setCategory($payload->category_id ?: null);
        }

        if (property_exists($payload, 'before')) {
            $cmd->setBefore($payload->before ?: null);
        }

        if (property_exists($payload, 'after')) {
            $cmd->setAfter($payload->after ?: null);
        }

        try {
            /** @var AssistantEntity */
            $assistant = $this->dispatcher->dispatch($cmd);
        } catch (
            CategoryNotFoundException | CategoryNotAvailableForTargetException $th
        ) {
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw new ValidationException(
                'The selected category is not available for assistants.',
                'category_id',
                previous: $th
            );
        } catch (AssistantNotFoundException $th) {
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (Throwable $th) {
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw $th;
        }

        if ($oldAvatar !== $newAvatar) {
            $this->avatars->deleteOwnedUrl($oldAvatar);
        }

        return new JsonResponse(new AssistantResource(
            $assistant,
            ['dataset']
        ));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'name' => 'sometimes|required|string|max:64',
            'expertise' => 'sometimes|nullable|string|max:128',
            'description' => 'sometimes|nullable|string|max:255',
            'instructions' => 'sometimes|nullable|string|max:32000',
            'avatar' => 'sometimes|nullable|string',
            'model' => 'string',
            'category_id' => 'sometimes|nullable|uuid',
            'status' => 'integer|in:' . implode(",", array_map(
                fn(Status $type) => $type->value,
                Status::cases()
            )),
            'before' => 'nullable|uuid',
            'after' => 'nullable|uuid'
        ]);
    }

    private function getAvatarUrl(?string $avatar): ?string
    {
        try {
            return $this->avatars->store($avatar);
        } catch (Throwable $error) {
            throw new ValidationException(
                'The avatar must be a valid JPEG, PNG or WebP image.',
                'avatar',
                previous: $error,
            );
        }
    }
}
