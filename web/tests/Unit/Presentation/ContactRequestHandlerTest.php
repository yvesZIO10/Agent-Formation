<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\Api\ContactRequestHandler;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Security\PersistentRateLimiter;

/** The contact form of the public site: robots dropped, the message by e-mail, 5 an hour from one connection. */
final class ContactRequestHandlerTest extends TestCase
{
    private PersistentRateLimiter $limiter;

    protected function setUp(): void
    {
        $connection = \Tests\Support\ScratchDatabase::connection();
        $connection->executeStatement(
            'CREATE TABLE security_rate_limit ('
            . 'key_hash VARCHAR(64) PRIMARY KEY, '
            . 'attempts INTEGER NOT NULL, '
            . 'window_expires_at BIGINT NOT NULL)'
        );
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $this->limiter = new PersistentRateLimiter($entityManager, 'test-contact-hmac-key');
    }

    public function testARobotFillingTheHiddenFieldIsAnsweredButNothingIsSent(): void
    {
        $email = $this->createMock(EmailService::class);
        $email->expects(self::never())->method('sendTextOrFail');

        $response = $this->handler($email)->handle($this->request(['name' => 'Bot', 'email' => 'bot@example.test', 'website' => 'http://spam.test']));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testTheMessageGoesToTheContactAddressWithTheVisitorToAnswer(): void
    {
        $email = $this->createMock(EmailService::class);
        $email->expects(self::once())->method('sendTextOrFail')->with(
            ['contact@demobox.test'],
            self::stringContains('Le programme pilote'),
            self::stringContains('Logiciel à former : Sage 100'),
            'awa@example.test',
        );

        $response = $this->handler($email)->handle($this->request([
            'name' => 'Awa', 'email' => 'awa@example.test', 'company' => 'Essai', 'topic' => 'pilot', 'software' => 'Sage 100',
        ]));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testANameAndAValidAddressAreNeeded(): void
    {
        $email = $this->createMock(EmailService::class);
        $email->expects(self::never())->method('sendTextOrFail');

        $this->expectException(HttpException::class);
        $this->handler($email)->handle($this->request(['name' => 'Awa', 'email' => 'not-an-address']));
    }

    public function testTheSixthMessageOfTheHourFromOneConnectionIsRefused(): void
    {
        $email = $this->createMock(EmailService::class);
        $email->expects(self::exactly(ContactRequestHandler::PER_HOUR))->method('sendTextOrFail');
        $handler = $this->handler($email);
        $body = ['name' => 'Awa', 'email' => 'awa@example.test'];

        for ($i = 0; $i < ContactRequestHandler::PER_HOUR; $i++) {
            $handler->handle($this->request($body));
        }

        $this->expectException(HttpException::class);
        $handler->handle($this->request($body));
    }

    private function handler(EmailService $email): ContactRequestHandler
    {
        return new ContactRequestHandler($email, $this->limiter, 'contact@demobox.test');
    }

    /** @param array<string, string> $body */
    private function request(array $body): ServerRequest
    {
        return (new ServerRequest(method: 'POST', uri: 'https://demobox.test/api/contact'))
            ->withParsedBody($body)
            ->withAttribute(ClientIpMiddleware::class, '203.0.113.9');
    }
}
