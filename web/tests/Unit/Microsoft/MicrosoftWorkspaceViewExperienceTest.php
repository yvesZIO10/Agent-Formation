<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\App\Workspace\MicrosoftWorkspaceView;
use Presentation\Response\RedirectResponse;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\WorkspaceKnowledgePolicyService;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftWorkspaceViewExperienceTest extends TestCase
{
    private string|false $previousGlobalFlag;

    protected function setUp(): void
    {
        $this->previousGlobalFlag = getenv('PINECONE_GLOBAL_ENABLED');
        putenv('PINECONE_GLOBAL_ENABLED=false');
    }

    protected function tearDown(): void
    {
        if ($this->previousGlobalFlag === false) {
            putenv('PINECONE_GLOBAL_ENABLED');
        } else {
            putenv('PINECONE_GLOBAL_ENABLED=' . $this->previousGlobalFlag);
        }
    }

    public function testDisabledKnowledgeRedirectsToWorkspaceInsteadOfReturningApiError(): void
    {
        $owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User'),
        );
        $workspace = $owner->createWorkspace(new Name('Agence X'));
        $access = $this->createMock(WorkspaceAccessControl::class);
        $access->expects(self::once())
            ->method('denyUnlessGranted')
            ->with(Permission::WORKSPACE_OWNER, $owner, $workspace);
        $view = new MicrosoftWorkspaceView(
            $access,
            new WorkspaceKnowledgePolicyService(new OpaqueRagReferenceService(false)),
        );
        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $owner)
            ->withAttribute(WorkspaceEntity::class, $workspace);

        $response = $view->handle($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(
            '/app/workspace?knowledge=unavailable#microsoft-365',
            $response->getHeaderLine('Location'),
        );
    }
}
