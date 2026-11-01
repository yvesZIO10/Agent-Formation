<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Assistants;

use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Exceptions\CategoryNotFoundException;
use Assistant\Application\Commands\CreateAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Status;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Ai\Domain\ValueObjects\Visibility as AssistantVisibility;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Presentation\Services\AssistantAvatarService;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateAssistantRequestHandler extends AssistantApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private AssistantAvatarService $avatars,
        private WorkspaceModelAccessService $modelAccess,
        #[Inject('option.features.chat.is_enabled')]
        private bool $isEnabled = false,
        #[Inject('option.features.chat.custom_assistants.is_enabled')]
        private bool $isCustomAssistantsEnabled = false,
        private ?\Doctrine\ORM\EntityManagerInterface $em = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled || !$this->isCustomAssistantsEnabled) {
            throw new NotFoundException();
        }

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        if ($ws->isAssistantCapExceeded()) {
            throw new HttpException(
                'Custom assistant limit reached for the workspace.',
                StatusCode::FORBIDDEN
            );
        }

        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();


        $cmd = new CreateAssistantCommand(
            name: $payload->name
        );
        $newAvatar = null;

        $cmd->status = Status::ACTIVE;
        $cmd->workspace = $ws;
        $cmd->user = $user;
        $cmd->setVisibility(AssistantVisibility::PRIVATE);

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
            $newAvatar = $this->getAvatarUrl($payload->avatar);
            $cmd->setAvatar($newAvatar);
        }

        if (property_exists($payload, 'model')) {
            $cmd->setModel($this->normalizeModel($payload->model ?? null, $ws));
        }

        if (property_exists($payload, 'visibility')) {
            $this->assertCanPublish((int) $payload->visibility, $user);
            $cmd->setVisibility((int) $payload->visibility);
        }

        if (property_exists($payload, 'category_id')) {
            $cmd->setCategory($payload->category_id ?: null);
        }

        try {
            $this->em?->getConnection()->beginTransaction();
            /** @var AssistantEntity */
            $assistant = $this->dispatcher->dispatch($cmd);
            $this->em?->flush();
            $this->em?->getConnection()->commit();
        } catch (
            CategoryNotFoundException | CategoryNotAvailableForTargetException $error
        ) {
            if ($this->em?->getConnection()->isTransactionActive()) { $this->em->getConnection()->rollBack(); }
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw new ValidationException(
                'The selected category is not available for assistants.',
                'category_id',
                previous: $error
            );
        } catch (Throwable $error) {
            if ($this->em?->getConnection()->isTransactionActive()) { $this->em->getConnection()->rollBack(); }
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw $error;
        }

        return new JsonResponse(
            new AssistantResource(
                $assistant,
                subscription: $ws->getSubscription(),
                extend: ['dataset', 'instructions']
            ),
            StatusCode::CREATED
        );
    }

    /**
     * A public assistant is listed to every workspace on the platform and its
     * instructions become the system prompt of other people's conversations.
     * Publishing is therefore a moderation act, reserved to administrators.
     *
     * @throws ValidationException
     */
    private function assertCanPublish(int $visibility, UserEntity $user): void
    {
        if (
            $visibility === AssistantVisibility::PUBLIC->value
            && $user->getRole() !== Role::ADMIN
        ) {
            throw new ValidationException(
                'Only an administrator can publish an assistant to the community.',
                'visibility'
            );
        }
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'name' => 'required|string|max:64',
            'expertise' => 'sometimes|nullable|string|max:128',
            'description' => 'sometimes|nullable|string|max:255',
            'instructions' => 'sometimes|nullable|string|max:32000',
            'avatar' => 'sometimes|nullable|string',
            'visibility' => 'integer|in:0,1,2',
            'model' => 'sometimes|nullable|string',
            'category_id' => 'sometimes|nullable|uuid',
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function normalizeModel(mixed $model, WorkspaceEntity $workspace): ?string
    {
        $key = is_string($model) ? trim($model) : '';

        if ($key === '') {
            return null;
        }

        if (!$this->modelAccess->isAccessible($workspace, $key, 'llm')) {
            throw new ValidationException(
                'Recommended model is not available for this workspace.',
                'model'
            );
        }

        return $key;
    }

    private function getAvatarUrl(?string $avatar): ?string
    {
        try {
            return $this->avatars->store($avatar);
        } catch (Throwable $th) {
            throw new ValidationException(
                'The avatar must be a valid JPEG, PNG or WebP image.',
                'avatar',
                previous: $th
            );
        }
    }
}
