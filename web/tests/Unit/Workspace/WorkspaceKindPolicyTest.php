<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use DomainException;
use PHPUnit\Framework\TestCase;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\OwnedWorkspaceCapException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\WorkspaceCap;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceKind;

final class WorkspaceKindPolicyTest extends TestCase
{
    private string|false $previousGlobalFlag;

    protected function setUp(): void
    {
        $this->previousGlobalFlag = getenv('PINECONE_GLOBAL_ENABLED');
        putenv('PINECONE_GLOBAL_ENABLED=true');
    }

    protected function tearDown(): void
    {
        if ($this->previousGlobalFlag === false) {
            putenv('PINECONE_GLOBAL_ENABLED');
        } else {
            putenv('PINECONE_GLOBAL_ENABLED=' . $this->previousGlobalFlag);
        }
    }

    public function testNewAccountReceivesOnePersonalWorkspaceAndLaterWorkspacesAreShared(): void
    {
        $user = $this->user('owner@example.test');
        $owned = iterator_to_array($user->getOwnedWorkspaces());

        self::assertCount(1, $owned);
        self::assertTrue($owned[0]->isPersonal());

        $owned[0]->setName(new Name('Mon espace'));
        self::assertTrue($owned[0]->isPersonal(), 'Renaming must never change workspace type.');

        $shared = $user->createWorkspace(new Name('Comptabilité'));
        self::assertTrue($shared->isShared());
    }

    public function testWorkspaceCapOneMeansPersonalOnly(): void
    {
        $user = $this->user('limited@example.test');
        $user->setWorkspaceCap(new WorkspaceCap(1));

        $this->expectException(OwnedWorkspaceCapException::class);
        $user->createWorkspace(new Name('Équipe'));
    }

    public function testPersonalClassificationRejectsMembers(): void
    {
        $owner = $this->user('owner2@example.test');
        $shared = $owner->createWorkspace(new Name('Équipe'));
        $shared->addUser($this->user('member@example.test'));

        $this->expectException(DomainException::class);
        $shared->classifyAs(WorkspaceKind::PERSONAL);
    }

    public function testPersonalWorkspaceAlwaysBlocksKnowledgeBeforeConfigurationChecks(): void
    {
        $workspace = $this->user('policy@example.test')->getCurrentWorkspace();
        self::assertNotNull($workspace);
        $policy = new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService(true));

        self::assertSame(
            'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE',
            $policy->workspaceReason($workspace),
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Test'),
            new LastName('User'),
        );
    }
}
