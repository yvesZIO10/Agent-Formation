<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\LoginViewRequestHandler;
use Presentation\RequestHandlers\SignupViewRequestHandler;
use Presentation\Response\ViewResponse;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;

/**
 * C2-18: the demonstration account never reaches the public pages outside
 * ENVIRONMENT=demo. Before this correction the login and sign-up handlers
 * always handed DEMO_ACCOUNT_PASSWORD to the template.
 */
final class DemoAccountDisclosureTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (['ENVIRONMENT', 'DEMO_ACCOUNT_EMAIL', 'DEMO_ACCOUNT_PASSWORD'] as $name) {
            $this->previous[$name] = $_ENV[$name] ?? null;
        }
        $_ENV['DEMO_ACCOUNT_EMAIL'] = 'demo@example.test';
        $_ENV['DEMO_ACCOUNT_PASSWORD'] = 'demo-password-not-for-prod';
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }
    }

    /** @dataProvider environmentsWithoutDemonstration */
    public function testThePasswordNeverReachesTheLoginPageOutsideDemo(string $environment): void
    {
        $_ENV['ENVIRONMENT'] = $environment;

        $data = $this->viewData((new LoginViewRequestHandler($this->providers()))->handle(new ServerRequest()));

        self::assertNull($data['demo_account_password']);
        self::assertNull($data['demo_account_email']);
        self::assertStringNotContainsString('demo-password-not-for-prod', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @dataProvider environmentsWithoutDemonstration */
    public function testThePasswordNeverReachesTheSignupPageOutsideDemo(string $environment): void
    {
        $_ENV['ENVIRONMENT'] = $environment;

        $data = $this->viewData((new SignupViewRequestHandler($this->providers()))->handle(new ServerRequest()));

        self::assertNull($data['demo_account_password']);
        self::assertStringNotContainsString('demo-password-not-for-prod', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string}> */
    public static function environmentsWithoutDemonstration(): iterable
    {
        yield 'production' => ['prod'];
        yield 'production in capitals' => ['PROD'];
        yield 'development' => ['dev'];
        yield 'installation' => ['install'];
        yield 'unset' => [''];
    }

    public function testTheDemonstrationEnvironmentStillShowsTheAccount(): void
    {
        $_ENV['ENVIRONMENT'] = 'demo';

        $data = $this->viewData((new LoginViewRequestHandler($this->providers()))->handle(new ServerRequest()));

        self::assertSame('demo@example.test', $data['demo_account_email']);
        self::assertSame('demo-password-not-for-prod', $data['demo_account_password']);
    }

    private function providers(): IdentityProviderFactoryInterface
    {
        $factory = $this->createMock(IdentityProviderFactoryInterface::class);
        $factory->method('listAll')->willReturn([]);

        return $factory;
    }

    /** @return array<string, mixed> */
    private function viewData(object $response): array
    {
        self::assertInstanceOf(ViewResponse::class, $response);

        return $response->getData();
    }
}
