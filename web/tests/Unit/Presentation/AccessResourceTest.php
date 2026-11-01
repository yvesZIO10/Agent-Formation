<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecision;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\AccessScope;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Domain\ValueObjects\PublicationState;
use Access\Domain\ValueObjects\ResourceType;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\AccessResource;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class AccessResourceTest extends TestCase
{
    public function testSharePayloadContainsNamedWorkspaceMembersAndEmails(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $member = new UserEntity(
            new Email('alice@example.test'),
            new FirstName('Alice'),
            new LastName('Martin'),
        );
        $workspace->addUser($member);
        $document = Fixtures::document($workspace, $owner, 'Shared document');
        $grant = new ResourceAccessGrantEntity(
            $workspace,
            ResourceType::LIBRARY_ITEM,
            $document->getId(),
            PrincipalType::USER,
            $member->getId(),
            AccessRole::VIEWER,
            $owner,
        );

        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([$grant]);
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('ofId')->willReturn($member);
        $decision = new AccessDecision(
            AccessRole::OWNER,
            AccessScope::RESTRICTED,
            null,
            PublicationState::UNPUBLISHED,
            [AccessCapability::SHARE->value => true],
        );

        $payload = (new AccessResource(
            (new AccessResourceDescriptorFactory())->describe($document),
            $decision,
            $grants,
            $users,
        ))->jsonSerialize();

        self::assertSame('Alice Martin', $payload['grants']['members'][0]['user']['name']);
        self::assertSame('alice@example.test', $payload['grants']['members'][0]['user']['email']);
        // No picture is known: the panel draws initials, which a blank Gravatar hid (23/10).
        self::assertNull($payload['grants']['members'][0]['user']['avatar']);
        self::assertCount(2, $payload['workspace_members']);
        self::assertSame(
            ['alice@example.test', 'preset-tests@example.test'],
            array_column($payload['workspace_members'], 'email'),
        );
    }

    public function testSharingUiUsesNamedMembersAndTheExistingAudienceTrigger(): void
    {
        $root = dirname(__DIR__, 3);
        $panel = (string) file_get_contents(
            $root . '/resources/views/snippets/access/share-panel.twig',
        );
        $audience = (string) file_get_contents(
            $root . '/resources/views/snippets/audience.twig',
        );
        $editor = (string) file_get_contents(
            $root . '/resources/views/templates/app/editor.twig',
        );
        $chat = (string) file_get_contents(
            $root . '/resources/views/templates/app/chat.twig',
        );
        $accessScript = (string) file_get_contents(
            $root . '/resources/assets/js/app/access.js',
        );

        self::assertStringContainsString('member in searchedMembers()', $panel);
        self::assertStringContainsString('inheritedLabel(source)', $panel);
        self::assertStringNotContainsString('ID du membre du workspace', $panel);
        self::assertStringNotContainsString('ID du nouveau propriétaire', $panel);
        self::assertStringContainsString('window.openResourceAccessPanel', $audience);
        // The document is shared from the V5 head bar and Details, both bound
        // to it; share(item) routes a library item to the access panel.
        self::assertStringContainsString(
            '{% include "/snippets/head.twig" with {ref: \'document\'} %}',
            $editor,
        );
        self::assertStringContainsString("access_resource_id_expression: 'conversation.id'", $chat);
        self::assertStringNotContainsString(
            '@click="window.openResourceAccessPanel(\'library_item\', document.id)"',
            $editor,
        );
        self::assertStringNotContainsString(
            '@click="window.openResourceAccessPanel(\'library_item\', conversation.id)"',
            $chat,
        );
        // One panel, opened through the global entry point only.
        self::assertStringContainsString('@resource-access-open.window="openFor(', $panel);
        self::assertStringNotContainsString('show_trigger', $panel);
        self::assertStringContainsString(
            'return this.$nextTick().then(() => this.open());',
            $accessScript,
        );
    }
}
