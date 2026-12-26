<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationFolderEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The thread of the creator who is signed in. Another member of the company,
 * an owner included, gets a 404: the thread is not theirs to read or answer.
 */
abstract class ConversationApi extends WorkspaceApi
{
    protected function workspace(WorkspaceAccessControl $ac, ServerRequestInterface $request): WorkspaceEntity
    {
        return $ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $this->user($request), $request->getAttribute('id'));
    }

    protected function user(ServerRequestInterface $request): UserEntity
    {
        return $request->getAttribute(UserEntity::class);
    }

    protected function conversation(EntityManagerInterface $em, ServerRequestInterface $request, WorkspaceEntity $workspace): ConversationEntity
    {
        $conversation = $em->find(ConversationEntity::class, new Id($request->getAttribute('cid')));
        if (
            !$conversation instanceof ConversationEntity
            || (string) $conversation->getWorkspace()->getId() !== (string) $workspace->getId()
            || !$conversation->isOwnedBy($this->user($request))
            // The thread of a helper is read by the agent alone.
            || $conversation->getDelegatedBy() !== null
        ) {
            throw new NotFoundException(param: 'cid');
        }

        return $conversation;
    }

    /** A folder of the signed-in creator, in this company: anything else is a 404. */
    protected function folder(
        EntityManagerInterface $em,
        ServerRequestInterface $request,
        WorkspaceEntity $workspace,
        string $id,
        string $param,
    ): ConversationFolderEntity {
        $folder = $em->find(ConversationFolderEntity::class, new Id($id));
        if (
            !$folder instanceof ConversationFolderEntity
            || (string) $folder->getWorkspace()->getId() !== (string) $workspace->getId()
            || !$folder->isOwnedBy($this->user($request))
        ) {
            throw new NotFoundException(param: $param);
        }

        return $folder;
    }

    /** The model asked for with this request, if the plan offers it, becomes the one of the thread. */
    protected function useAskedModel(AiModels $models, ConversationEntity $conversation, ServerRequestInterface $request): void
    {
        $body = $request->getParsedBody();
        [$model, $effort] = array_map(
            static fn(string $key): string => is_object($body) && is_string($body->{$key} ?? null) ? trim($body->{$key}) : '',
            ['model', 'effort'],
        );
        if ($model === '') {
            return;
        }
        $offered = $models->forConversation($conversation->getWorkspace(), $model)
            ?? throw new ValidationException("Ce modèle n'est pas proposé à votre forfait.", 'model');
        if ($effort !== '' && !in_array($effort, $offered->getEfforts(), true)) {
            throw new ValidationException("Ce modèle ne propose pas cet effort.", 'effort');
        }
        $conversation->useModel($model);
        $conversation->useEffort($effort === '' ? null : $effort);
    }

    /** Claude costs: a company without an active subscription reads its threads, and nothing more. */
    protected function ensureSubscribed(WorkspaceEntity $workspace): void
    {
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }
    }

    protected function busy(): HttpException
    {
        return new HttpException(
            message: 'The assistant is still answering in this conversation.',
            statusCode: StatusCode::CONFLICT,
            errorCode: 'turn_running',
        );
    }
}
