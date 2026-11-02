<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\DBAL\Connection;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\Auth\BasicAuthRequestHandler;
use Presentation\Validation\Validator;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Application\Services\AuthenticationRateLimiter;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\Status;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Une instance sans trousseau d'audit doit rester utilisable.
 *
 * `AUDIT_LOG_HMAC_KEYS` vaut `{}` dans .env.example et le trousseau se
 * renseigne a la main. Le garde-fou de demarrage n'exige un trousseau valide
 * que si ENVIRONMENT vaut exactement `prod` : partout ailleurs — staging,
 * preproduction, CI, poste de dev — l'application demarre sans, et chaque
 * tentative de connexion ecrit une entree d'audit. Le journal renvoyait alors
 * une erreur serveur sur un simple mot de passe errone.
 */
final class BasicAuthAuditOutageTest extends TestCase
{
    public function testARejectedLoginStaysUnauthorizedWithoutAKeyring(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->willThrowException(
                new UserNotFoundException(new Email('user@example.test')),
            );

        $response = $this->handler($dispatcher)->handle($this->request());

        self::assertSame(
            StatusCode::UNAUTHORIZED->value,
            $response->getStatusCode(),
            'Un mot de passe errone ne doit jamais devenir une erreur serveur.'
        );
        self::assertSame('', $response->getBody()->getContents());
    }

    public function testTheThrottledPathAlsoSurvivesTheOutage(): void
    {
        $limiter = $this->createMock(AuthenticationRateLimiter::class);
        $limiter->method('consumeLogin')->willReturn(240);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $response = $this->handler($dispatcher, limiter: $limiter)
            ->handle($this->request());

        self::assertSame(
            StatusCode::TOO_MANY_REQUESTS->value,
            $response->getStatusCode(),
        );
    }

    /**
     * Le versant identifie : l'utilisateur existe, l'audit porte son
     * identifiant et son espace de travail. La reponse doit tenir malgre la
     * panne du journal. Le chemin qui emet reellement un JWT n'est pas
     * atteignable ici, il l'est par la suite E2E de release.
     */
    public function testAnIdentifiedUserIsStillAnsweredWithoutAKeyring(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getId')->willReturn(new Id());

        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id());
        $user->method('getStatus')->willReturn(Status::INACTIVE);
        $user->method('getCurrentWorkspace')->willReturn($workspace);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($user);

        $response = $this->handler($dispatcher)->handle($this->request());

        self::assertSame(
            StatusCode::UNAUTHORIZED->value,
            $response->getStatusCode(),
        );
    }

    /**
     * Sans cette trace, un trousseau absent ne se voit nulle part : la
     * connexion fonctionne, et la chaine d'audit est muette.
     */
    public function testTheOutageLeavesAnErrorInTheLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())
            ->method('error')
            ->with(
                'security_audit_write_failed',
                self::callback(static function (array $context): bool {
                    return ($context['event_type'] ?? null) === 'auth.login'
                        && ($context['outcome'] ?? null) === 'failed'
                        && str_contains(
                            (string) ($context['reason'] ?? ''),
                            'keyring',
                        );
                }),
            );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(
            new UserNotFoundException(new Email('user@example.test')),
        );

        $this->handler($dispatcher, logger: $logger)->handle($this->request());
    }

    /** Le journal ne doit pas emporter l'adresse tentee dans ses metadonnees. */
    public function testTheLoggedContextCarriesNoCredential(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function (string $message, array $context): void {
                $flat = json_encode($context);
                self::assertIsString($flat);
                self::assertStringNotContainsString('user@example.test', $flat);
                self::assertStringNotContainsString('invalid-password', $flat);
            }
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willThrowException(
            new UserNotFoundException(new Email('user@example.test')),
        );

        $this->handler($dispatcher, logger: $logger)->handle($this->request());
    }

    private function handler(
        Dispatcher $dispatcher,
        ?AuthenticationRateLimiter $limiter = null,
        ?LoggerInterface $logger = null,
    ): BasicAuthRequestHandler {
        $validator = $this->createMock(Validator::class);

        if ($limiter === null) {
            $limiter = $this->createMock(AuthenticationRateLimiter::class);
            $limiter->method('consumeLogin')->willReturn(0);
        }

        return new BasicAuthRequestHandler(
            $validator,
            $dispatcher,
            $limiter,
            new \User\Application\Services\PasswordVerificationDecoy(),
            true,
            $this->auditWithoutKeyring($logger),
        );
    }

    /**
     * Un trousseau vide avec une version courante a 1 : exactement l'etat
     * d'une instance qui n'a jamais renseigne AUDIT_LOG_HMAC_KEYS.
     */
    private function auditWithoutKeyring(
        ?LoggerInterface $logger,
    ): SecurityAuditTrail {
        return new SecurityAuditTrail(
            $this->createMock(Connection::class),
            '0123456789abcdef0123456789abcdef01234567',
            [],
            1,
            $logger,
        );
    }

    private function request(): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(ClientIpMiddleware::class, '203.0.113.9')
            ->withParsedBody([
                'email' => 'user@example.test',
                'password' => 'invalid-password',
            ]);
    }
}
