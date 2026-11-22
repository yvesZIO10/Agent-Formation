<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\ValueObjects\Role;

/**
 * Where the companies get the agent (mise en service pilote, PR 5): the page of the Microsoft Store and the fallback
 * installer, set by the super-admin, read by every screen through the boot data.
 */
final class AgentLinksTest extends HttpTestCase
{
    public function testOnlyHttpsAddressesAreKeptThenEveryScreenHasThem(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();

        foreach (['http' => 'http://example.test/agent.exe', 'a script' => 'javascript:alert(1)', 'not an address' => 'magasin'] as $case => $url) {
            self::assertSame(422, $this->request('POST', '/admin/api/options', $root, ['agent' => ['store_url' => $url]])->getStatusCode(), $case);
        }
        $store = 'https://apps.microsoft.com/detail/9NTEST000000';
        self::assertSame(204, $this->request('POST', '/admin/api/options', $root, ['agent' => ['store_url' => " {$store} ", 'installer_url' => '']])->getStatusCode());

        $saved = $this->connection()->fetchOne('SELECT value FROM `option` WHERE `key` = ?', ['agent']);
        self::assertSame(['store_url' => $store, 'installer_url' => ''], json_decode((string) $saved, true));

        // The options of a process are read once at its start: the screens of this one show the empty setting.
        $html = (string) $this->request('GET', '/app', $this->company('alpha')->creator)->getBody();
        preg_match('#<script id="boot" type="application/json">(.*?)</script>#s', $html, $boot);
        self::assertArrayHasKey('agent', json_decode($boot[1] ?? '{}', true));
    }

    public function testACustomerCannotSetThem(): void
    {
        $owner = $this->company('alpha')->owner;

        self::assertSame(401, $this->request('POST', '/admin/api/options', $owner, ['agent' => ['store_url' => 'https://evil.example/agent.exe']])->getStatusCode());
    }
}
