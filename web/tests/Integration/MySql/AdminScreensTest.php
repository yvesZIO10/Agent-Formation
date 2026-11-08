<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/** The screens of the administration drawn by React, and what they read. */
final class AdminScreensTest extends HttpTestCase
{
    private UserEntity $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('root@platform.test');
        $this->admin->setRole(Role::ADMIN);
        $this->em()->flush();
    }

    /** @return iterable<string,array{string}> */
    public static function screens(): iterable
    {
        $paths = ['', '/dashboard', '/users', '/workspaces', '/plans', '/subscriptions', '/orders', '/coupons', '/models'];
        foreach ($paths as $path) {
            yield "/admin{$path}" => ["/admin{$path}"];
        }
    }

    /** @dataProvider screens */
    public function testTheScreenIsTheReactApplication(string $path): void
    {
        $response = $this->request('GET', $path, $this->admin);

        self::assertSame(200, $response->getStatusCode(), $path);
        $html = (string) $response->getBody();
        self::assertStringContainsString('<div id="root"></div>', $html);
        self::assertStringContainsString('<script id="boot"', $html);
        self::assertStringNotContainsString('x-data', $html, 'the Alpine of the old admin is not loaded');
    }

    /** @dataProvider screens */
    public function testACustomerIsSentBackToTheApplication(string $path): void
    {
        $customer = $this->company('alpha')->owner;

        $response = $this->request('GET', $path, $customer);

        self::assertSame(302, $response->getStatusCode(), $path);
        self::assertSame('/app', $response->getHeaderLine('Location'));
    }

    public function testTheDashboardSaysWhatIsMissingWithYesOrNoOnly(): void
    {
        $setup = $this->json($this->request('GET', '/admin/api/dashboard', $this->admin))['setup'];

        self::assertSame(['plans', 'payments', 'company', 'claude'], array_keys($setup));
        foreach ($setup as $step => $done) {
            self::assertIsBool($done, "{$step} is a yes or a no, never a value of the settings");
        }
    }

    public function testTheDashboardIsClosedToACustomer(): void
    {
        $customer = $this->company('alpha')->owner;

        self::assertSame(401, $this->request('GET', '/admin/api/dashboard', $customer)->getStatusCode());
    }
}
