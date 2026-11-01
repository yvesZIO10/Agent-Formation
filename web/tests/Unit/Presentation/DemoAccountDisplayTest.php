<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\LoginViewRequestHandler;
use Presentation\Response\ViewResponse;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;

/** Audit Infosoluces C2-18 : le compte de démo s'affichait dès que DEMO_ACCOUNT_* était défini. */
final class DemoAccountDisplayTest extends TestCase
{
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['ENVIRONMENT', 'DEMO_ACCOUNT_EMAIL', 'DEMO_ACCOUNT_PASSWORD'] as $name) {
            $this->saved[$name] = $_ENV[$name] ?? null;
        }
        $_ENV['DEMO_ACCOUNT_EMAIL'] = 'demo@example.test';
        $_ENV['DEMO_ACCOUNT_PASSWORD'] = 'demo-password';
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
    }

    public function testTheLoginPageHidesTheDemoAccountOutsideADemoServer(): void
    {
        $_ENV['ENVIRONMENT'] = 'prod';

        $data = $this->loginData();

        self::assertNull($data['demo_account_email']);
        self::assertNull($data['demo_account_password']);
    }

    public function testADemoServerStillShowsIt(): void
    {
        $_ENV['ENVIRONMENT'] = 'demo';

        self::assertSame('demo-password', $this->loginData()['demo_account_password']);
    }

    private function loginData(): array
    {
        $factory = $this->createStub(IdentityProviderFactoryInterface::class);
        $factory->method('listAll')->willReturn([]);

        $response = (new LoginViewRequestHandler($factory))->handle(new ServerRequest([], [], '/login', 'GET'));
        self::assertInstanceOf(ViewResponse::class, $response);

        return $response->getData();
    }
}
