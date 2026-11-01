<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Security\ClientPresentationPasswordGuard;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

/** Audit Infosoluces C2-33 : le mot de passe d'une présentation se tentait à l'infini. */
final class ClientPresentationPasswordGuardTest extends TestCase
{
    /** @var array<string,int> compteurs de la table security_rate_limit */
    private array $counts = [];

    public function testTenFailuresLockTheLinkForThatAddressEvenWithTheRightPassword(): void
    {
        $guard = new ClientPresentationPasswordGuard(new PersistentRateLimiter($this->entityManager(), 'test-key'));
        $presentation = $this->presentation('right');

        self::assertNull($guard->refusal($presentation, 'right', $this->request('203.0.113.7')));

        for ($i = 0; $i < 10; $i++) {
            self::assertSame(403, $guard->refusal($presentation, 'wrong', $this->request('203.0.113.7'))?->getStatusCode());
        }
        self::assertSame(429, $guard->refusal($presentation, 'right', $this->request('203.0.113.7'))?->getStatusCode());

        // Une autre adresse, le vrai destinataire, n'est pas bloquée.
        self::assertNull($guard->refusal($presentation, 'right', $this->request('198.51.100.2')));
    }

    public function testFiftyFailuresSpreadOverManyAddressesLockTheLink(): void
    {
        $guard = new ClientPresentationPasswordGuard(new PersistentRateLimiter($this->entityManager(), 'test-key'));
        $presentation = $this->presentation('right');

        // Une adresse par essai : la limite par adresse n'est jamais atteinte.
        for ($i = 1; $i <= 49; $i++) {
            self::assertSame(403, $guard->refusal($presentation, 'wrong', $this->request('203.0.113.' . $i))?->getStatusCode());
        }
        self::assertNull($guard->refusal($presentation, 'right', $this->request('198.51.100.2')));

        self::assertSame(403, $guard->refusal($presentation, 'wrong', $this->request('203.0.113.50'))?->getStatusCode());
        // Le lien est bloqué pour tous, même avec le bon mot de passe.
        self::assertSame(429, $guard->refusal($presentation, 'right', $this->request('198.51.100.2'))?->getStatusCode());
        self::assertSame(429, $guard->refusal($presentation, 'wrong', $this->request('203.0.113.51'))?->getStatusCode());
    }

    /**
     * The guard counts per client address; behind a proxy that address is set
     * by ClientIpMiddleware only. Without it every visitor shares the proxy's
     * address and ten wrong guesses lock the real recipients out.
     */
    public function testEveryRouteThatChecksThePasswordReadsTheClientAddress(): void
    {
        foreach (['Unlock', 'Review', 'Comment', 'Event'] as $name) {
            $class = 'Presentation\\RequestHandlers\\Api\\PublicClientPresentation' . $name . 'RequestHandler';
            $middlewares = array_map(
                static fn (\ReflectionAttribute $attribute): mixed => $attribute->getArguments()[0] ?? null,
                (new \ReflectionClass($class))->getAttributes(\Easy\Router\Attributes\Middleware::class),
            );

            self::assertContains(\Presentation\Middlewares\ClientIpMiddleware::class, $middlewares, $class);
        }
    }

    private function presentation(string $password): ClientPresentationEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $presentation = new ClientPresentationEntity(
            $workspace,
            $user,
            new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Projet', $user),
            'Deck'
        );
        $presentation->setMetadata(['share' => ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]]);
        $presentation->publish();

        return $presentation;
    }

    private function request(string $ip): ServerRequest
    {
        return new ServerRequest(['REMOTE_ADDR' => $ip], [], '/api/public/presentations/x/unlock', 'POST');
    }

    private function entityManager(): EntityManagerInterface
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            $this->counts[$params['key_hash']] = ($this->counts[$params['key_hash']] ?? 0) + 1;
            return 1;
        });
        $connection->method('fetchOne')->willReturnCallback(
            fn (string $sql, array $params): int => $this->counts[$params['key_hash']] ?? 0
        );
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return $entityManager;
    }
}
