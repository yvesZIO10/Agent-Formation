<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Ai\Domain\ValueObjects\Instructions;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\ValueObjects\Name;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Resources\Admin\Api\AssistantResource as AdminAssistantResource;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class AssistantResourceTest extends TestCase
{
    public function testInstructionsAreOnlyExposedWhenRequested(): void
    {
        $assistant = new AssistantEntity(new Name('Sales assistant'));
        $assistant->setInstructions(new Instructions('Private assistant playbook.'));

        $listed = (new AssistantResource($assistant))->jsonSerialize();
        $editable = (new AssistantResource($assistant, extend: ['instructions']))->jsonSerialize();

        self::assertArrayNotHasKey('instructions', $listed);
        self::assertSame('Private assistant playbook.', $editable['instructions']->value);
        self::assertArrayNotHasKey('skills', $editable);
        self::assertArrayNotHasKey('allowed_tools', $editable);
    }

    public function testAdminResourceDoesNotExposeSkillsOrAllowedTools(): void
    {
        $assistant = new AssistantEntity(new Name('Admin assistant'));
        $payload = (new AdminAssistantResource($assistant, extend: ['dataset']))->jsonSerialize();

        self::assertArrayNotHasKey('skills', $payload);
        self::assertArrayNotHasKey('allowed_tools', $payload);
        self::assertArrayNotHasKey('assistant' . '_runtime', $payload);
    }

    public function testPublicResourceExposesOnlyMinimalAuthorIdentity(): void
    {
        $owner = new UserEntity(
            new Email('owner-secret@example.test'),
            new FirstName('Alice'),
            new LastName('Owner')
        );
        $assistant = new AssistantEntity(new Name('Shared assistant'));
        $assistant->setOwner($owner->getCurrentWorkspace(), $owner);

        $payload = json_decode(
            json_encode(new AssistantResource($assistant), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertSame(
            ['id', 'name', 'avatar'],
            array_keys($payload['author'])
        );
        self::assertSame('Alice Owner', $payload['author']['name']);
        self::assertArrayNotHasKey('user', $payload);
        self::assertArrayNotHasKey('workspace', $payload);
        self::assertStringNotContainsString(
            'owner-secret@example.test',
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }
}
