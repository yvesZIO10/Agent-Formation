<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Title;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * US-058: the application entities are written to and read back from MySQL
 * through Doctrine, with the constraints of the production schema.
 */
final class EntityPersistenceTest extends MySqlTestCase
{
    public function testUserAndWorkspaceAreStoredAndReadBack(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();

        $found = $entityManager->find(UserEntity::class, $user->getId());

        self::assertInstanceOf(UserEntity::class, $found);
        self::assertNotSame($user, $found, 'read back from the database, not from memory');
        self::assertSame('preset-tests@example.test', $found->getEmail()->value);
        self::assertInstanceOf(WorkspaceEntity::class, $found->getCurrentWorkspace());
        self::assertTrue($workspace->getId()->getValue()->equals(
            $found->getCurrentWorkspace()->getId()->getValue(),
        ));
    }

    public function testIdentifiersAreStoredAsSixteenBytes(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        $length = $this->connection()->fetchOne(
            'SELECT LENGTH(id) FROM `user` WHERE id = ?',
            [$user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        self::assertSame(16, (int) $length);
    }

    public function testFourByteCharactersSurviveTheRoundTrip(): void
    {
        $title = 'Café crème, 日本語, مرحبا, 🚀 👩🏽‍💻';
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->setTitle(new Title($title));

        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->persist($conversation);
        $entityManager->flush();
        $entityManager->clear();

        $found = $entityManager->find(ConversationEntity::class, $conversation->getId());

        self::assertInstanceOf(ConversationEntity::class, $found);
        self::assertSame($title, $found->getTitle()->value);
    }

    public function testEmailUniquenessIsEnforcedByTheDatabase(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist($this->user('duplicate@example.test'));
        $entityManager->flush();

        $entityManager->persist($this->user('duplicate@example.test'));

        $this->expectException(UniqueConstraintViolationException::class);
        $entityManager->flush();
    }

    public function testRolledBackWorkLeavesNothingBehind(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $this->entityManager()->persist($this->user('rolled-back@example.test'));
        $this->entityManager()->flush();
        self::assertSame(1, $this->countUsers('rolled-back@example.test'));

        $connection->rollBack();

        self::assertSame(0, $this->countUsers('rolled-back@example.test'));
    }

    public function testDeletingAUserIsRefusedWhileAWorkspaceReferencesIt(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        $this->expectException(\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException::class);
        $this->connection()->executeStatement(
            'DELETE FROM `user` WHERE id = ?',
            [$user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Integration'), new LastName('Test'));
    }

    private function countUsers(string $email): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM `user` WHERE email = ?', [$email]);
    }
}
