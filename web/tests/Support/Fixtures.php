<?php

declare(strict_types=1);

namespace Tests\Support;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class Fixtures
{
    /**
     * @return array{0:UserEntity,1:WorkspaceEntity}
     */
    public static function userAndWorkspace(): array
    {
        $user = new UserEntity(
            new Email('preset-tests@example.test'),
            new FirstName('Preset'),
            new LastName('Tester')
        );

        $workspace = $user->getCurrentWorkspace();
        $workspace->setCreditCount(new CreditCount(1000));

        return [$user, $workspace];
    }

    public static function conversation(WorkspaceEntity $workspace, UserEntity $user): ConversationEntity
    {
        $conversation = new ConversationEntity($workspace, $user);
        $conversation->setTitle(new Title('Preset test conversation'));

        return $conversation;
    }

    public static function userMessage(
        ConversationEntity $conversation,
        UserEntity $user,
        string $content,
    ): MessageEntity {
        return MessageEntity::userMessage(
            $conversation,
            new Content($content),
            $user,
            new Model('test-chat-model'),
            new CreditCount(0)
        );
    }

    public static function assistantMessage(
        ConversationEntity $conversation,
        MessageEntity $parent,
    ): MessageEntity {
        return MessageEntity::assistantMessage(
            $conversation,
            new Content(''),
            $parent,
            new CreditCount(0),
            new Model('test-chat-model')
        );
    }

    public static function document(WorkspaceEntity $workspace, UserEntity $user, string $title): DocumentEntity
    {
        return new DocumentEntity(
            $workspace,
            $user,
            new Model('test-document-model'),
            new Title($title)
        );
    }

    public static function image(WorkspaceEntity $workspace, UserEntity $user, string $title): ImageEntity
    {
        $image = new ImageEntity($workspace, $user, new Model('test-image-model'));
        $image->setTitle(new Title($title));

        return $image;
    }
}
