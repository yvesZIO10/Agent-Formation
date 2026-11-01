<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

final class LibraryItemReadPolicyTest extends TestCase
{
    public function testOwnerColleagueAndForeignWorkspaceMatrix(): void
    {
        [$owner, $colleague, $outsider, $workspace] = $this->actors();
        $policy = new LibraryItemReadPolicy();

        $private = $this->image($workspace, $owner, Visibility::PRIVATE);
        self::assertTrue($policy->isGranted($owner, $private, $workspace));
        self::assertFalse($policy->isGranted($colleague, $private, $workspace));
        self::assertFalse($policy->isGranted($outsider, $private, $workspace));

        $shared = $this->image($workspace, $owner, Visibility::WORKSPACE);
        self::assertTrue($policy->isGranted($owner, $shared, $workspace));
        self::assertTrue($policy->isGranted($colleague, $shared, $workspace));
        self::assertFalse($policy->isGranted($outsider, $shared, $workspace));

        // Publiée dans Explorer (exigence 9) : lisible par tout compte connecté,
        // y compris hors de l'espace ; c'est le choix explicite de l'auteur.
        $public = $this->image($workspace, $owner, Visibility::PUBLIC);
        self::assertTrue($policy->isGranted($owner, $public, $workspace));
        self::assertTrue($policy->isGranted($colleague, $public, $workspace));
        self::assertTrue($policy->isGranted($outsider, $public, $workspace));
    }

    public function testRuntimeInternalItemIsNeverReadableThroughLibraryPolicy(): void
    {
        [$owner, , , $workspace] = $this->actors();
        $item = $this->image($workspace, $owner, Visibility::PRIVATE)
            ->addMeta('coach_runtime', true);

        self::assertFalse(
            (new LibraryItemReadPolicy())->isGranted($owner, $item, $workspace)
        );
    }

    public function testMissingAndUnauthorizedIdsHaveTheSameResponseShape(): void
    {
        [, $colleague, , $workspace] = $this->actors();
        $owner = $workspace->getOwner();
        $private = $this->image($workspace, $owner, Visibility::PRIVATE);

        $unauthorized = $this->captureNotFound(function () use ($colleague, $private): void {
            $access = new LibraryItemAccessControl(
                $this->createStub(Dispatcher::class),
                new LibraryItemReadPolicy()
            );
            $access->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $colleague,
                $private
            );
        });

        $missingId = new Id('019f0000-0000-7000-8000-000000000001');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->willThrowException(new LibraryItemNotFoundException($missingId));

        $missing = $this->captureNotFound(function () use ($dispatcher, $colleague, $missingId): void {
            $access = new LibraryItemAccessControl(
                $dispatcher,
                new LibraryItemReadPolicy()
            );
            $access->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $colleague,
                (string) $missingId
            );
        });

        self::assertSame($unauthorized->getCode(), $missing->getCode());
        self::assertSame($unauthorized->getMessage(), $missing->getMessage());
        self::assertSame($unauthorized->errorCode, $missing->errorCode);
        self::assertSame($unauthorized->param, $missing->param);
    }

    /**
     * @return array{UserEntity,UserEntity,UserEntity,WorkspaceEntity}
     */
    private function actors(): array
    {
        $owner = $this->user('library-owner@example.test');
        $workspace = $owner->getCurrentWorkspace();

        $colleague = $this->user('library-colleague@example.test');
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $outsider = $this->user('library-outsider@example.test');

        return [$owner, $colleague, $outsider, $workspace];
    }

    private function image(
        WorkspaceEntity $workspace,
        UserEntity $owner,
        Visibility $visibility,
    ): ImageEntity {
        return new ImageEntity(
            $workspace,
            $owner,
            new Model('test-image-model'),
            visibility: $visibility,
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Library'),
            new LastName('Tester')
        );
    }

    private function captureNotFound(callable $callback): NotFoundException
    {
        try {
            $callback();
            self::fail('A uniform not-found response was expected.');
        } catch (NotFoundException $error) {
            return $error;
        }
    }
}
