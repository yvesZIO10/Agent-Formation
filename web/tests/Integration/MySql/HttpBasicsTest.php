<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\ValueObjects\Password;

final class HttpBasicsTest extends HttpTestCase
{
    /** The token of a login is the value of the "user" cookie: the JSON body holds none. */
    public function testTheTokenOfALoginOpensTheAccount(): void
    {
        $user = $this->user('login@epsilon.test');
        $user->setPassword(new Password('Une-phrase-longue-9'));
        $this->em()->flush();

        $login = $this->request('POST', '/api/auth/basic', null, [
            'email' => 'login@epsilon.test',
            'password' => 'Une-phrase-longue-9',
        ]);
        self::assertSame(200, $login->getStatusCode());
        self::assertSame(['authenticated' => true, 'is_admin' => false], $this->json($login));

        preg_match('/\buser=([^;]+)/', implode("\n", $login->getHeader('Set-Cookie')), $cookie);
        self::assertNotEmpty($cookie);

        $account = $this->request('GET', '/api/account', null, headers: ['Authorization' => 'Bearer ' . $cookie[1]]);
        self::assertSame(200, $account->getStatusCode(), (string) $account->getBody());
        self::assertSame('login@epsilon.test', $this->json($account)['email']);
    }

    /** A clock a few seconds behind the one that signed (a VM resyncing) refused the token: 401 at random. */
    public function testATokenSignedByAClockSlightlyAheadOpensTheAccount(): void
    {
        $user = $this->user('horloge@epsilon.test');
        $this->em()->flush();
        $ahead = new \Presentation\Jwt\UserJwt($user, issuedAt: time() + 5);

        $account = $this->request('GET', '/api/account', null, headers: ['Authorization' => 'Bearer ' . $ahead->getJwtString()]);
        self::assertSame(200, $account->getStatusCode(), (string) $account->getBody());

        $farAhead = new \Presentation\Jwt\UserJwt($user, issuedAt: time() + 120);
        self::assertSame(401, $this->request('GET', '/api/account', null, headers: ['Authorization' => 'Bearer ' . $farAhead->getJwtString()])->getStatusCode());
    }

    public function testAccountWithoutTokenIsRefused(): void
    {
        self::assertSame(401, $this->request('GET', '/api/account', null)->getStatusCode());
    }

    public function testAnUnknownRouteAnswers404WhateverTheMethod(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            self::assertSame(404, $this->request($method, '/api/inconnue', null)->getStatusCode(), $method);
            self::assertSame(404, $this->request($method, '/inconnue', null)->getStatusCode(), $method);
        }
    }

    public function testAKnownRouteWithTheWrongMethodAnswers405(): void
    {
        self::assertSame(405, $this->request('DELETE', '/api/account/export', null)->getStatusCode());
    }
}
