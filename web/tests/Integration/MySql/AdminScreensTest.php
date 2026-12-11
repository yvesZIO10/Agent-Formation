<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Option\Infrastructure\OptionResolver;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/** The screens of the administration drawn by React, and what they read. */
final class AdminScreensTest extends HttpTestCase
{
    private const SOME_ID = '11111111-1111-4111-8111-111111111111';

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
        $paths = ['', '/dashboard', '/users', '/workspaces', '/plans', '/subscriptions', '/orders', '/coupons', '/models', '/workstations'];
        $paths = [...$paths, '/users/new', '/plans/new', '/coupons/new', '/plans/duplicate/' . self::SOME_ID];
        $paths = [...$paths, '/settings', '/settings/general', '/settings/identity-providers/google', '/status'];
        foreach (['users', 'workspaces', 'plans', 'subscriptions', 'orders', 'coupons', 'plan-snapshots'] as $record) {
            $paths[] = "/{$record}/" . self::SOME_ID;
        }
        foreach ($paths as $path) {
            yield "/admin{$path}" => ["/admin{$path}"];
        }
    }

    /** @dataProvider screens */
    public function testTheScreenIsTheReactApplication(string $path): void
    {
        $response = $this->request('GET', $path, $this->admin);

        self::assertSame(200, $response->getStatusCode(), $path . ' → ' . $response->getHeaderLine('Location'));
        $html = (string) $response->getBody();
        self::assertStringContainsString('<div id="root"><div id="boot-loader"', $html, 'the React root, with the loader of #343 until it mounts');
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

        self::assertSame(['plans', 'payments', 'company', 'claude', 'openai', 'openrouter', 'composio', 'films'], array_keys($setup));
        foreach ($setup as $step => $done) {
            self::assertIsBool($done, "{$step} is a yes or a no, never a value of the settings");
        }
    }

    public function testEachRecordIsReadByItsId(): void
    {
        $alpha = $this->company('alpha');
        $records = [
            'workspaces' => $alpha->id(),
            'subscriptions' => (string) $alpha->subscription->getId(),
            'orders' => (string) $alpha->order->getId(),
            'plan-snapshots' => (string) $alpha->subscription->getPlan()->getId(),
            'users' => (string) $alpha->owner->getId(),
        ];

        foreach ($records as $record => $id) {
            $response = $this->request('GET', "/admin/api/{$record}/{$id}", $this->admin);
            self::assertSame(200, $response->getStatusCode(), $record);
            self::assertSame($id, $this->json($response)['id'], $record);
        }

        $company = $this->json($this->request('GET', "/admin/api/workspaces/{$alpha->id()}", $this->admin));
        self::assertSame((string) $alpha->owner->getId(), $company['owner']['id'], 'the screen names the owner');
        self::assertCount(3, $company['users']);
        $owner = $this->json($this->request('GET', "/admin/api/users/{$alpha->owner->getId()}", $this->admin));
        $owned = array_column($owner['owned_workspaces'], 'id');
        self::assertContains($alpha->id(), $owned, 'the screen lists the companies of the user');
    }

    public function testAnUnknownRecordIsNotFound(): void
    {
        foreach (['workspaces', 'subscriptions', 'orders', 'plan-snapshots'] as $record) {
            $response = $this->request('GET', "/admin/api/{$record}/" . self::SOME_ID, $this->admin);
            self::assertSame(404, $response->getStatusCode(), $record);
        }
    }

    public function testACustomerReadsNoRecordOfTheAdministration(): void
    {
        $alpha = $this->company('alpha');
        $beta = $this->company('beta');
        $records = [
            'workspaces' => $beta->id(),
            'subscriptions' => (string) $beta->subscription->getId(),
            'orders' => (string) $beta->order->getId(),
            'plan-snapshots' => (string) $beta->subscription->getPlan()->getId(),
        ];

        foreach ([$alpha->owner, $beta->owner] as $customer) {
            foreach ($records as $record => $id) {
                $response = $this->request('GET', "/admin/api/{$record}/{$id}", $customer);
                self::assertSame(401, $response->getStatusCode(), $record);
            }
        }
    }

    public function testAnOrderCannotBeApprovedByHandAnyMore(): void
    {
        $order = (string) $this->company('alpha')->order->getId();

        $response = $this->request('DELETE', "/admin/api/orders/{$order}/approve", $this->admin);

        self::assertContains($response->getStatusCode(), [404, 405], 'only « reject » is left');
    }

    public function testTheSettingsNeverCarryASecretInClear(): void
    {
        $secrets = [
            'paystack' => ['secret_key' => 'sk_test_never-shown-1'],
            'anthropic' => ['api_key' => 'sk-ant-never-shown-2'],
            'openrouter' => ['api_key' => 'sk-or-never-shown-3'],
            'recaptcha' => ['secret_key' => 'never-shown-4'],
        ];
        $saved = $this->request('POST', '/admin/api/options', $this->admin, $secrets);
        self::assertSame(204, $saved->getStatusCode());
        $this->readTheOptionsAgain();

        $response = $this->request('GET', '/admin/api/settings', $this->admin);
        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        foreach (['sk_test_never-shown-1', 'sk-ant-never-shown-2', 'sk-or-never-shown-3', 'never-shown-4'] as $secret) {
            self::assertStringNotContainsString($secret, $body);
        }
        $options = $this->json($response)['options'];
        self::assertSame('__SECRET_CONFIGURED__', $options['paystack']['secret_key']);
        self::assertSame('__SECRET_CONFIGURED__', $options['anthropic']['api_key']);
        self::assertNotEmpty($this->json($response)['currencies'], 'the selects have their lists');
    }

    public function testTheServerSettingsAreNotChangedFromTheAdministration(): void
    {
        $response = $this->request('POST', '/admin/api/options', $this->admin, ['env' => ['DEBUG' => '1', 'CACHE' => '0']]);

        self::assertSame(422, $response->getStatusCode());
        $this->readTheOptionsAgain();
        $options = $this->json($this->request('GET', '/admin/api/settings', $this->admin))['options'];
        self::assertArrayNotHasKey('env', $options, 'nothing of it is stored either');
    }

    public function testLanguagesAndThePwaAreNotSavedAroundTheirRules(): void
    {
        $nothingEnabled = ['locale' => ['enabled' => [], 'default' => 'fr-FR']];
        $manifest = ['pwa' => ['name' => 'Autre nom', 'is_enabled' => '1']];

        foreach ([$nothingEnabled, $manifest] as $body) {
            $response = $this->request('POST', '/admin/api/options', $this->admin, $body);
            self::assertSame(422, $response->getStatusCode(), (string) array_key_first($body));
        }
        $this->readTheOptionsAgain();
        $options = $this->json($this->request('GET', '/admin/api/settings', $this->admin))['options'];
        self::assertNotSame([], $options['locale']['enabled'] ?? null, 'the languages are untouched');
        self::assertNotSame('Autre nom', $options['pwa']['name'] ?? null);
    }

    public function testTheStatusIsOnlyRead(): void
    {
        $status = $this->json($this->request('GET', '/admin/api/status', $this->admin));

        foreach (['debug', 'cache', 'environment', 'database', 'cron', 'version'] as $fact) {
            self::assertArrayHasKey($fact, $status);
        }
        // The film studio: whether it answers, has a key, and how many films wait. Never the key.
        self::assertSame(['studio', 'seen_at', 'key', 'waiting'], array_keys($status['films']));
        self::assertIsBool($status['films']['key']);
        self::assertContains($this->request('POST', '/admin/api/status', $this->admin)->getStatusCode(), [404, 405]);
    }

    public function testTheSettingsAndTheStatusAreClosedToACustomer(): void
    {
        $customer = $this->company('alpha')->owner;

        foreach (['/admin/api/settings', '/admin/api/status'] as $path) {
            self::assertSame(401, $this->request('GET', $path, $customer)->getStatusCode(), $path);
        }
        self::assertSame(401, $this->request('POST', '/admin/api/options', $customer, ['site' => ['name' => 'x']])->getStatusCode());
    }

    /** A new request is a new process in production: the options are read again. */
    private function readTheOptionsAgain(): void
    {
        $resolver = $this->service(OptionResolver::class);
        (fn() => $this->isRetrieved = false)->call($resolver);
    }

    public function testTheDashboardIsClosedToACustomer(): void
    {
        $customer = $this->company('alpha')->owner;

        self::assertSame(401, $this->request('GET', '/admin/api/dashboard', $customer)->getStatusCode());
    }
}
