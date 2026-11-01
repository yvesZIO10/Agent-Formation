<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Assistants;

use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Exceptions\CategoryNotFoundException;
use Assistant\Application\Commands\UpdateAssistantCommand;
use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;
use Ai\Domain\ValueObjects\Visibility as AssistantVisibility;
use Presentation\Services\AssistantAvatarService;
use Throwable;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateAssistantRequestHandler extends AssistantApi implements
    RequestHandlerInterface
{
    public function __construct(
        private AssistantAccessControl $ac,
        private Validator $validator,
        private Dispatcher $dispatcher,
        private AssistantAvatarService $avatars,
        private WorkspaceModelAccessService $modelAccess,
        private ?\Doctrine\ORM\EntityManagerInterface $em = null,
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

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $this->assertPublicSourcesConfirmed(
            $payload,
            $request->getAttribute('id')
        );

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

        if (property_exists($payload, 'model')) {
            $cmd->setModel($this->normalizeModel($payload->model ?? null, $workspace));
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
            CategoryNotFoundException | CategoryNotAvailableForTargetException $th
        ) {
            if ($this->em?->getConnection()->isTransactionActive()) { $this->em->getConnection()->rollBack(); }
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw new ValidationException(
                'The selected category is not available for assistants.',
                'category_id',
                previous: $th
            );
        } catch (AssistantNotFoundException $th) {
            if ($this->em?->getConnection()->isTransactionActive()) { $this->em->getConnection()->rollBack(); }
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (Throwable $th) {
            if ($this->em?->getConnection()->isTransactionActive()) { $this->em->getConnection()->rollBack(); }
            $this->avatars->deleteOwnedUrl($newAvatar);
            throw $th;
        }

        if ($oldAvatar !== $newAvatar && !$request->getAttribute('defer_avatar_cleanup', false)) {
            $this->avatars->deleteOwnedUrl($oldAvatar);
        }

        return new JsonResponse(new AssistantResource(
            $assistant,
            subscription: $workspace->getSubscription(),
            extend: ['dataset', 'instructions']
        ));
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::ASSISTANT_EDIT,
            $user,
            $req->getAttribute('id')
        );

        $this->validator->validateRequest($req, [
            'name' => 'sometimes|required|string|max:64',
            'expertise' => 'sometimes|nullable|string|max:128',
            'description' => 'sometimes|nullable|string|max:255',
            'instructions' => 'sometimes|nullable|string|max:32000',
            'avatar' => 'sometimes|nullable|string',
            'visibility' => 'integer|in:0,1,2',
            // Sans modèle recommandé, l'écran renvoie la valeur vide qu'il a lue ;
            // normalizeModel() l'accepte déjà, la validation doit l'accepter aussi.
            'model' => 'sometimes|nullable|string',
            'confirm_public_sources' => 'sometimes|boolean',
            'category_id' => 'sometimes|nullable|uuid',
        ]);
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

    private function assertPublicSourcesConfirmed(
        object $payload,
        string $assistantId,
    ): void {
        if (
            !property_exists($payload, 'visibility')
            || (int) $payload->visibility
                !== AssistantVisibility::PUBLIC->value
            || ($payload->confirm_public_sources ?? false) === true
        ) {
            return;
        }

        /** @var AssistantEntity $existing */
        $existing = $this->dispatcher->dispatch(
            new ReadAssistantCommand($assistantId)
        );
        if ($existing->hasDataset()) {
            throw new ValidationException(
                'Publishing an assistant with sources requires explicit confirmation.',
                'confirm_public_sources'
            );
        }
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
