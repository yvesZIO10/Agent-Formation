<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Microsoft\Application\Security\MasterKeyProviderInterface;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftTokenSecretEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Repositories\MicrosoftTokenSecretRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Infrastructure\Security\EnvelopeTokenVault;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

final class MicrosoftTokenVaultTest extends TestCase
{
    public function testEnvelopeRoundTripAndDebugOutputNeverExposeToken(): void
    {
        [$credential] = $this->credentialFixture();
        $repository = $this->repository();
        $vault = new EnvelopeTokenVault($repository, $this->keys(), $this->entityManager());
        $vault->store($credential, 'refresh-token-value');

        $value = $vault->retrieveForUse($credential->getWorkspace()->getId(), $credential)
            ->use(static fn (string $token): string => $token);
        self::assertSame('refresh-token-value', $value);
        self::assertStringNotContainsString('refresh-token-value', print_r($repository->secret, true));
    }

    public function testCiphertextTamperingFailsClosed(): void
    {
        [$credential] = $this->credentialFixture();
        $repository = $this->repository();
        $vault = new EnvelopeTokenVault($repository, $this->keys(), $this->entityManager());
        $vault->store($credential, 'refresh-token-value');
        $payload = $repository->secret?->encryptedPayload() ?? throw new \LogicException();
        $repository->secret?->replace(
            'not-valid-base64',
            $payload['nonce'],
            $payload['wrapped_key'],
            $payload['key_nonce'],
            $payload['key_version'],
        );

        $this->expectException(DomainException::class);
        $vault->retrieveForUse($credential->getWorkspace()->getId(), $credential);
    }

    public function testWorkspaceSubstitutionIsRejectedWithoutRevealingExistence(): void
    {
        [$credential] = $this->credentialFixture();
        $repository = $this->repository();
        $vault = new EnvelopeTokenVault($repository, $this->keys(), $this->entityManager());
        $vault->store($credential, 'refresh-token-value');

        $this->expectException(DomainException::class);
        $vault->retrieveForUse(new Id('eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'), $credential);
    }

    public function testKeyAndRefreshTokenRotationRemainReadable(): void
    {
        [$credential] = $this->credentialFixture();
        $repository = $this->repository();
        $keys = $this->keys();
        $vault = new EnvelopeTokenVault($repository, $keys, $this->entityManager());
        $vault->store($credential, 'old-refresh-token');
        $keys->version = 'v2';
        $vault->rotate(
            $credential->getWorkspace()->getId(),
            $credential,
            'new-refresh-token',
        );

        self::assertSame('v2', $repository->secret?->encryptedPayload()['key_version']);
        self::assertSame(
            'new-refresh-token',
            $vault->retrieveForUse($credential->getWorkspace()->getId(), $credential)
                ->use(static fn (string $token): string => $token),
        );
    }

    /**
     * 26/09 → 02/10: the access warm-up cron rotated the token while a chat
     * request still held the credential at its previous version, and every
     * SharePoint check of that request failed to decrypt.
     */
    public function testRetrievalReloadsACredentialRotatedByAnotherProcess(): void
    {
        [$credential] = $this->credentialFixture();
        $repository = $this->repository();
        $keys = $this->keys();
        (new EnvelopeTokenVault($repository, $keys, $this->entityManager()))->store($credential, 'old-refresh-token');

        // The other process works on its own copy of the same database row.
        $otherCopy = clone $credential;
        (new EnvelopeTokenVault($repository, $keys, $this->entityManager()))
            ->rotate($credential->getWorkspace()->getId(), $otherCopy, 'new-refresh-token');
        self::assertNotSame($otherCopy->getCredentialVersion(), $credential->getCredentialVersion());

        // Doctrine's refresh() reloads the row: here, the other process's version.
        $entityManager = $this->entityManager();
        $entityManager->method('refresh')->willReturnCallback(static function (object $entity) use ($credential, $otherCopy): void {
            if ($entity === $credential) {
                (new \ReflectionProperty(DelegatedCredentialEntity::class, 'credentialVersion'))
                    ->setValue($credential, $otherCopy->getCredentialVersion());
            }
        });

        self::assertSame(
            'new-refresh-token',
            (new EnvelopeTokenVault($repository, $keys, $entityManager))
                ->retrieveForUse($credential->getWorkspace()->getId(), $credential)
                ->use(static fn (string $token): string => $token),
        );
    }

    public function testRevocationPreventsEveryLaterRetrievalAndDestroysCiphertext(): void
    {
        [$credential] = $this->credentialFixture();
        $repository = $this->repository();
        $vault = new EnvelopeTokenVault($repository, $this->keys(), $this->entityManager());
        $vault->store($credential, 'refresh-token-value');
        $vault->revoke($credential->getWorkspace()->getId(), $credential);
        self::assertSame('[redacted]', $repository->secret?->__debugInfo()['token_material']);

        $this->expectException(DomainException::class);
        $vault->retrieveForUse($credential->getWorkspace()->getId(), $credential);
    }

    /** @return array{DelegatedCredentialEntity,MicrosoftTenantConnectionEntity} */
    private function credentialFixture(): array
    {
        $owner = new UserEntity(
            new Email('owner@example.test'),
            new FirstName('Owner'),
            new LastName('User'),
        );
        $workspace = $owner->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity(
            $workspace,
            new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'),
        );
        $delegated = new MicrosoftClientId('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
        $connection->configureGraphApplications(
            new MicrosoftClientId('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'),
            $delegated,
            new MicrosoftClientId('cccccccc-cccc-4ccc-8ccc-cccccccccccc'),
        );
        $connection->activate();
        $managed = UserEntity::microsoftManaged(new FirstName('Managed'), new LastName('User'));
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $workspace,
            $connection,
            $managed,
            new MicrosoftObjectId('dddddddd-dddd-4ddd-8ddd-dddddddddddd'),
        );
        return [new DelegatedCredentialEntity($workspace, $connection, $identity, $delegated), $connection];
    }

    private function repository(): MicrosoftTokenSecretRepositoryInterface
    {
        return new class implements MicrosoftTokenSecretRepositoryInterface {
            public ?MicrosoftTokenSecretEntity $secret = null;
            public function add(MicrosoftTokenSecretEntity $secret): void
            {
                $this->secret = $secret;
            }
            public function findForWorkspaceCredential(
                Id $workspaceId,
                DelegatedCredentialEntity $credential,
            ): ?MicrosoftTokenSecretEntity {
                if (
                    $this->secret === null
                    || !$this->secret->getWorkspace()->getId()->equals($workspaceId)
                    || !$this->secret->getCredential()->getId()->equals($credential->getId())
                ) {
                    return null;
                }
                return $this->secret;
            }
        };
    }

    private function keys(): MasterKeyProviderInterface
    {
        return new class implements MasterKeyProviderInterface {
            public string $version = 'v1';
            /** @var array<string,string> */
            private array $keys;
            public function __construct()
            {
                $this->keys = ['v1' => random_bytes(32), 'v2' => random_bytes(32)];
            }
            public function currentVersion(): string
            {
                return $this->version;
            }
            public function keyForVersion(string $version): string
            {
                return $this->keys[$version] ?? throw new \RuntimeException('missing key');
            }
        };
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $callback): mixed => $callback(),
        );
        return $entityManager;
    }
}
