<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\WorkspaceMemberDepartureService;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Application;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Easy\Container\Container;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkspaceMemberDepartureServiceTest extends TestCase
{
    public function testDepartureTransfersResourcesRemovesMembershipAndPurgesOnlyTheMembersProofs(): void
    {
        $previous = array_intersect_key($_ENV, array_flip(['DB_DRIVER', 'SQLITE_PATH']));
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['SQLITE_PATH'] = ':memory:';
        $em = null;
        try {
            $container = new Container();
            (new DoctrineBootstrapper(new Application($container, true),
                $this->createMock(CacheItemPoolInterface::class), dirname(__DIR__, 3) . '/src',
                sys_get_temp_dir(), true, false))->bootstrap();
            $em = $container->get(EntityManagerInterface::class);
            (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
            $owner = new UserEntity(new Email('departure-owner@example.test'), new FirstName('Owner'), new LastName('Test'));
            $member = new UserEntity(new Email('departure-member@example.test'), new FirstName('Member'), new LastName('Test'));
            $workspace = $owner->getCurrentWorkspace();
            $workspace->addUser($member);
            $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Transferred folder', $member);
            foreach ([$owner, $member, $folder] as $entity) { $em->persist($entity); }
            $em->flush();

            $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
            $grants->expects(self::once())->method('removeDirectUser')->with($workspace, $member->getId())->willReturn(2);
            $connections = $this->createMock(MicrosoftTenantConnectionRepositoryInterface::class);
            $connections->method('listForWorkspace')->willReturn([]);
            $proofs = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
            $proofs->expects(self::once())->method('deleteForUser')->with($workspace->getId(), $member->getId());
            $service = new WorkspaceMemberDepartureService($em, $grants,
                new SecurityAuditTrail($em->getConnection(), 'test', [1 => str_repeat('x', 32)], 1),
                $connections, $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class),
                $this->createMock(DelegatedCredentialRepositoryInterface::class), $proofs);
            $result = $service->remove($workspace, $member->getId());
            self::assertSame(['transferred' => 1, 'removed_grants' => 2], $result);
            self::assertFalse($workspace->hasUser($member));
            self::assertTrue($workspace->hasUser($owner));
            $em->refresh($folder);
            self::assertTrue($folder->getOwner()->getId()->equals($owner->getId()));
            $em->refresh($workspace);
            self::assertFalse($workspace->hasUser($member));
            self::assertFalse($em->getConnection()->isTransactionActive());
        } finally {
            $em?->close();
            unset($_ENV['DB_DRIVER'], $_ENV['SQLITE_PATH']);
            $_ENV = $previous + $_ENV;
        }
    }
}