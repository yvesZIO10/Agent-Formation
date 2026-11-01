<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name as AssistantName;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Resources\Api\ConversationSummaryResource;
use Presentation\Resources\Api\MessageResource;
use Presentation\Resources\Api\UserResource;
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Resources\Admin\Api\UserResource as AdminUserResource;
use Presentation\Resources\Api\ImageFileResource;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\ApiKey as WorkspaceApiKey;

final class ChatResourcePrivacyTest extends TestCase
{
    public function testUserResourceIsMinimalUnlessPrivateIsExplicit(): void
    {
        $user = $this->user();
        $payload = $this->normalize(new UserResource($user));

        self::assertSame(
            ['id', 'first_name', 'last_name', 'name', 'avatar'],
            array_keys($payload)
        );
        self::assertArrayNotHasKey('email', $payload);
        self::assertArrayNotHasKey('api_key', $payload);
        self::assertArrayNotHasKey('workspace', $payload);
        self::assertArrayNotHasKey('ip', $payload);
    }

    public function testConversationAndMessageNeverLeakOwnerAccountData(): void
    {
        $user = $this->user();
        $conversation = new ConversationEntity($user->getCurrentWorkspace(), $user);
        $message = MessageEntity::userMessage(
            $conversation,
            new Content('Hello'),
            $user,
            new Model('test-model'),
            new CreditCount(0)
        );

        $conversationPayload = $this->normalize(
            new ConversationResource($conversation, ['messages'])
        );
        $messagePayload = $this->normalize(new MessageResource($message));

        foreach ([$conversationPayload, $messagePayload] as $payload) {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('private@example.test', $json);
            self::assertStringNotContainsString('openai_api_key', $json);
            self::assertStringNotContainsString('anthropic_api_key', $json);
            self::assertStringNotContainsString('api_key', $json);
            self::assertStringNotContainsString('workspace_cap', $json);
        }
    }

    public function testConversationSummaryNeverEmbedsFullMessages(): void
    {
        $user = $this->user();
        $conversation = new ConversationEntity($user->getCurrentWorkspace(), $user);
        MessageEntity::userMessage(
            $conversation,
            new Content(str_repeat('summary ', 50)),
            $user,
            new Model('test-model'),
            new CreditCount(0)
        );

        $payload = $this->normalize(new ConversationSummaryResource(
            $conversation
        ));

        self::assertArrayNotHasKey('messages', $payload);
        self::assertArrayHasKey('message_count', $payload);
        self::assertArrayHasKey('preview', $payload);
        self::assertNull($payload['assistant']);
        self::assertLessThanOrEqual(240, mb_strlen($payload['preview']));
    }

    public function testConversationSummaryIdentifiesItsAssistantByName(): void
    {
        $user = $this->user();
        $conversation = new ConversationEntity($user->getCurrentWorkspace(), $user);
        $assistant = new AssistantEntity(new AssistantName('Assistant Finance'));

        MessageEntity::userMessage(
            $conversation,
            new Content('Analyse this report'),
            $user,
            new Model('test-model'),
            new CreditCount(0),
            assistant: $assistant
        );

        $payload = $this->normalize(new ConversationSummaryResource(
            $conversation
        ));

        self::assertSame(
            [
                'id' => (string) $assistant->getId(),
                'name' => 'Assistant Finance',
            ],
            $payload['assistant']
        );
    }

    public function testPrivateUserFieldsRequireSelfExtensionsAndNeverExposeIp(): void
    {
        $user = $this->user();
        $private = $this->normalize(new UserResource($user, ['private']));

        self::assertArrayNotHasKey('phone_number', $private);
        self::assertArrayNotHasKey('preferences', $private);
        self::assertArrayNotHasKey('api_key', $private);
        self::assertArrayNotHasKey('affiliate', $private);
        self::assertArrayNotHasKey('ip', $private);

        $self = $this->normalize(new UserResource($user, [
            'private',
            'profile',
            'preferences',
            'api_key',
        ]));
        self::assertArrayHasKey('phone_number', $self);
        self::assertArrayHasKey('preferences', $self);
        self::assertArrayHasKey('api_key', $self);
        self::assertArrayNotHasKey('ip', $self);
    }

    public function testWorkspaceIsMinimalByDefaultAndNeverExposesProviderKeys(): void
    {
        $workspace = $this->user()->getCurrentWorkspace();
        $workspace->setOpenaiApiKey(
            WorkspaceApiKey::legacyForMigration('openai-secret')
        );
        $workspace->setAnthropicApiKey(
            WorkspaceApiKey::legacyForMigration('anthropic-secret')
        );
        $listed = $this->normalize(new WorkspaceResource($workspace));

        self::assertSame(
            ['id', 'name', 'kind', 'is_personal', 'created_at', 'updated_at'],
            array_keys($listed)
        );

        $current = $this->normalize(new WorkspaceResource(
            $workspace,
            ['private', 'user', 'invitations']
        ));
        self::assertArrayHasKey('credit_count', $current);
        self::assertArrayHasKey('invitations', $current);
        self::assertArrayHasKey('owner', $current);

        foreach ([$listed, $current] as $payload) {
            self::assertArrayNotHasKey('openai_api_key', $payload);
            self::assertArrayNotHasKey('anthropic_api_key', $payload);
            self::assertStringNotContainsString(
                'api_key',
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
            self::assertStringNotContainsString(
                'openai-secret',
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
            self::assertStringNotContainsString(
                'anthropic-secret',
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
        }
    }

    public function testAdminUserResourceDoesNotExposeIp(): void
    {
        $payload = $this->normalize(new AdminUserResource($this->user()));

        self::assertArrayNotHasKey('ip', $payload);
    }

    public function testPrivateImageResourceUsesOnlyContextualUrl(): void
    {
        $file = new ImageFileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY),
            new ObjectKey('secret/internal-key.webp'),
            new Url(),
            new Size(123),
            new Width(10),
            new Height(20),
            new BlurHash('hash')
        );
        $payload = $this->normalize(new ImageFileResource(
            $file,
            '/api/library/conversations/conversation/files/file/content'
        ));

        self::assertSame(
            '/api/library/conversations/conversation/files/file/content',
            $payload['url']
        );
        self::assertArrayNotHasKey('storage', $payload);
        self::assertArrayNotHasKey('object_key', $payload);
        self::assertStringNotContainsString(
            'secret/internal-key.webp',
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    private function user(): UserEntity
    {
        return new UserEntity(
            new Email('private@example.test'),
            new FirstName('Private'),
            new LastName('Owner')
        );
    }

    private function normalize(object $resource): array
    {
        return json_decode(
            json_encode($resource, JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }
}
