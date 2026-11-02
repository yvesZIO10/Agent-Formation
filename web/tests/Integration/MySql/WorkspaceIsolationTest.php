<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Application;
use Doctrine\DBAL\ParameterType;
use Easy\Router\Mapper\AttributeMapper;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Criterion 10 of the brief, route by route, on MySQL. The owner of company A,
 * the highest right a customer has, goes after company B.
 *
 * Every route of the router must be in one of the lists below, or under /admin
 * where the rule is automatic: a new route fails
 * testEveryRouteIsClassified until someone says what it is.
 */
final class WorkspaceIsolationTest extends HttpTestCase
{
    /** A resource of B is named in the path. */
    private const IN_PATH = [
        'GET /api/workspaces/[uuid:id]',
        'PATCH /api/workspaces/[uuid:id]',
        'POST /api/workspaces/[uuid:id]',
        'DELETE /api/workspaces/[uuid:id]',
        'POST /api/workspaces/[uuid:id]/invitations',
        'DELETE /api/workspaces/[uuid:wid]/invitations/[uuid:id]',
        'PATCH /api/workspaces/[uuid:id]/users/[uuid:uid]',
        'DELETE /api/workspaces/[uuid:id]/users/[uuid:uid]',
        'GET /api/workspaces/[uuid:id]/teams',
        'POST /api/workspaces/[uuid:id]/teams',
        'PATCH /api/workspaces/[uuid:id]/teams/[uuid:tid]',
        'DELETE /api/workspaces/[uuid:id]/teams/[uuid:tid]',
        'POST /api/workspaces/[uuid:id]/teams/[uuid:tid]/members',
        'DELETE /api/workspaces/[uuid:id]/teams/[uuid:tid]/members/[uuid:uid]',
    ];

    /** B is named by the X-Workspace-Id header. */
    private const IN_HEADER = [
        'GET /api/billing/orders',
        'GET /api/billing/orders/count',
        'POST /api/billing/checkout',
        'DELETE /api/billing/subscription',
    ];

    /** B is named in the body. */
    private const IN_BODY = [
        'POST /api/account/workspace',
        'PUT /api/account/workspace',
        'POST /api/workspaces/invitations/accept',
    ];

    /** About the caller alone: they run with the B header and show nothing of B. */
    private const OWN = [
        'GET /api/account',
        'POST /api/account',
        'PUT /api/account',
        'DELETE /api/account',
        'GET /api/account/erasure',
        'GET /api/account/export',
        'POST /api/account/email',
        'PUT /api/account/email',
        'POST /api/account/password',
        'PUT /api/account/password',
        'POST /api/account/rest-api-keys',
        'DELETE /api/account/rest-api-keys',
        'POST /api/account/verification',
        'POST /api/workspaces',
        'GET /app',
        'GET /app/account',
        'GET /app/account/verification',
        'GET /app/billing/[overview]?',
        'GET /app/billing/orders',
        'GET /app/billing/plans',
        'GET /app/settings/[general|account|security|api-keys:name]?',
        'GET /app/settings/security/[email|password:name]',
        'GET /app/workspace',
        'GET /app/workspace/invitations/[a:token]',
    ];

    /** Pages that name a B order: they send the visitor away. */
    private const VIEWS_OF_AN_ORDER = [
        'GET /app/billing/orders/[uuid:id]',
        'GET /app/billing/orders/[uuid:id]/receipt',
    ];

    /** Nothing of a company behind them: catalog, health, login, callbacks. */
    private const OUTSIDE = [
        'GET /*',
        'GET /[locale:locale]?',
        'GET /[locale:locale]?/login',
        'GET /[locale:locale]?/recovery',
        'GET /[locale:locale]?/recovery/[uuid:id]',
        'GET /[locale:locale]?/recovery/[uuid:id]/[*:token]',
        'GET /[locale:locale]?/signup',
        'GET /api/billing/plans',
        'GET /api/billing/plans/[uuid:id]',
        'GET /api/billing/plans/[uuid:id]/tax-estimate',
        'GET /api/billing/plans/count',
        'GET /app/billing/checkout/[uuid:id]',
        'GET /auth/[*:provider]',
        'GET /health',
        'GET /health/live',
        'GET /health/ready',
        'GET /health/version',
        'GET /healthz',
        'GET /oauth/start/[*:provider]',
        'GET /payment-callback/[uuid:oid]/[:gateway]',
        'GET /policies/[privacy|refund|terms:policy]',
        'GET /verification/email/[uuid:id]/[*:token]',
        'POST /api/auth/basic',
        'POST /api/auth/recovery',
        'POST /api/auth/recovery/[uuid:id]',
        'POST /api/auth/signup',
        'POST /logout',
        'POST /payment-callback/[uuid:oid]/[:gateway]',
        'POST /security/csp-report',
        'POST /webhooks/[:gateway]',
    ];

    private Company $a;
    private Company $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->company('alpha');
        $this->b = $this->company('beta');
    }

    public function testEveryRouteIsClassified(): void
    {
        $routes = self::routes();
        $listed = [
            ...self::IN_PATH,
            ...self::IN_HEADER,
            ...self::IN_BODY,
            ...self::OWN,
            ...self::VIEWS_OF_AN_ORDER,
            ...self::OUTSIDE,
        ];
        $open = array_filter($routes, static fn(string $route): bool => !self::isAdmin($route));

        self::assertSame([], array_values(array_diff($open, $listed)), 'New route: say what it is in this test.');
        self::assertSame([], array_values(array_diff($listed, $open)), 'Route gone: remove it from this test.');
        self::assertSame(count($listed), count(array_unique($listed)));
    }

    /** @dataProvider inPathRoutes */
    public function testAResourceOfAnotherCompanyInThePathIsRefused(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $this->assertRefusedAndUntouched($this->request(
            $method,
            $this->targetB($path),
            $this->a->owner,
            ['name' => 'Pris', 'email' => 'pirate@alpha.test', 'role' => 'learner', 'user_id' => (string) $this->b->learner->getId()],
        ), $route);
    }

    /** @dataProvider inHeaderRoutes */
    public function testAnotherCompanyInTheHeaderIsRefused(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $this->assertRefusedAndUntouched(
            $this->request($method, $path, $this->a->owner, ['id' => Uuid::uuid4()->toString()], ['X-Workspace-Id' => $this->b->id()]),
            $route,
        );
    }

    /** @dataProvider inBodyRoutes */
    public function testAnotherCompanyInTheBodyIsRefused(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $this->assertRefusedAndUntouched(
            $this->request($method, $path, $this->a->owner, ['id' => $this->b->id(), 'token' => $this->b->invitationToken]),
            $route,
        );
    }

    /** @dataProvider ownRoutes */
    public function testARouteAboutTheCallerShowsNothingOfAnotherCompany(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request(
            $method,
            self::fill($path, Uuid::uuid4()->toString()),
            $this->a->owner,
            $method === 'GET' ? [] : ['name' => 'Autre', 'email' => 'nouvelle@alpha.test'],
            ['X-Workspace-Id' => $this->b->id()],
        );

        self::assertLessThan(500, $response->getStatusCode(), $route . ': ' . $response->getBody());
        $this->assertNothingOfB($response, $route);
        $this->assertBIsUntouched($route);
    }

    /** @dataProvider orderViewRoutes */
    public function testAPageOfAnOrderOfAnotherCompanySendsTheVisitorAway(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request($method, self::fill($path, (string) $this->b->order->getId()), $this->a->owner);

        self::assertSame(302, $response->getStatusCode(), $route);
        $this->assertNothingOfB($response, $route);
    }

    /** @dataProvider adminRoutes */
    public function testTheAdministrationIsClosedToACustomer(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request($method, self::fill($path, $this->b->id()), $this->a->owner);

        self::assertContains($response->getStatusCode(), [302, 401, 403, 404], $route);
        if ($response->getStatusCode() === 302) {
            self::assertSame('/app', $response->getHeaderLine('Location'), $route);
        }
        $this->assertNothingOfB($response, $route);
        $this->assertBIsUntouched($route);
    }

    /**
     * The path is the attacker's own company, the object inside it is B's.
     *
     * @dataProvider crossedResources
     * @param callable(Company,Company):array{0:string,1:string,2:array<string,string>} $request
     */
    public function testAResourceOfAnotherCompanyInsideOnesOwnPathIsRefused(callable $request): void
    {
        [$method, $path, $body] = $request($this->a, $this->b);

        $this->assertRefusedAndUntouched($this->request($method, $path, $this->a->owner, $body), $path);
    }

    /** @return iterable<string,array{callable}> */
    public static function crossedResources(): iterable
    {
        yield 'invitation of B' => [static fn(Company $a, Company $b): array => [
            'DELETE', "/api/workspaces/{$a->id()}/invitations/{$b->invitation->getId()}", [],
        ]];
        yield 'renaming a team of B' => [static fn(Company $a, Company $b): array => [
            'PATCH', "/api/workspaces/{$a->id()}/teams/{$b->team->getId()}", ['name' => 'Prise'],
        ]];
        yield 'deleting a team of B' => [static fn(Company $a, Company $b): array => [
            'DELETE', "/api/workspaces/{$a->id()}/teams/{$b->team->getId()}", [],
        ]];
        yield 'adding to a team of B' => [static fn(Company $a, Company $b): array => [
            'POST', "/api/workspaces/{$a->id()}/teams/{$b->team->getId()}/members", ['user_id' => (string) $a->owner->getId()],
        ]];
        yield 'a member of B in a team of A' => [static fn(Company $a, Company $b): array => [
            'POST', "/api/workspaces/{$a->id()}/teams/{$a->team->getId()}/members", ['user_id' => (string) $b->learner->getId()],
        ]];
        yield 'removing a member of B' => [static fn(Company $a, Company $b): array => [
            'DELETE', "/api/workspaces/{$a->id()}/users/{$b->learner->getId()}", [],
        ]];
        yield 'changing the role of a member of B' => [static fn(Company $a, Company $b): array => [
            'PATCH', "/api/workspaces/{$a->id()}/users/{$b->learner->getId()}", ['role' => 'admin'],
        ]];
        yield 'giving A to a member of B' => [static fn(Company $a, Company $b): array => [
            'PATCH', "/api/workspaces/{$a->id()}", ['owner_id' => (string) $b->owner->getId()],
        ]];
    }

    public function testBelongingToTwoCompaniesGivesTheRightsOfEachInEach(): void
    {
        $this->b->workspace->addUser($this->a->owner, WorkspaceMembershipRole::LEARNER);
        $this->em()->flush();
        $inB = ['X-Workspace-Id' => $this->b->id()];

        self::assertSame(200, $this->request('GET', '/api/workspaces/' . $this->b->id(), $this->a->owner)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/billing/orders', $this->a->owner, headers: $inB)->getStatusCode());
        self::assertSame(403, $this->request('DELETE', '/api/workspaces/' . $this->b->id(), $this->a->owner)->getStatusCode());

        $orders = $this->json($this->request('GET', '/api/billing/orders', $this->a->owner))['data'];
        self::assertSame([(string) $this->a->order->getId()], array_column($orders, 'id'));
    }

    public function testADepartureClosesTheCompanyAtOnce(): void
    {
        $inB = ['X-Workspace-Id' => $this->b->id()];
        $learner = $this->b->learner;
        self::assertSame(200, $this->request('GET', '/api/workspaces/' . $this->b->id(), $learner)->getStatusCode());
        self::assertSame(200, $this->request('DELETE', "/api/workspaces/{$this->b->id()}/users/{$learner->getId()}", $this->b->owner)->getStatusCode());

        self::assertSame(404, $this->request('GET', '/api/workspaces/' . $this->b->id(), $learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', '/api/billing/orders', $learner, headers: $inB)->getStatusCode());

        $status = $this->connection()->fetchOne(
            'SELECT status FROM workspace_membership WHERE workspace_id = ? AND user_id = ?',
            [$this->b->workspace->getId()->getValue()->getBytes(), $learner->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        self::assertSame('revoked', $status, 'A departure keeps its history (C2).');
    }

    /** @return iterable<string,array{string}> */
    public static function inPathRoutes(): iterable
    {
        return self::cases(self::IN_PATH);
    }

    /** @return iterable<string,array{string}> */
    public static function inHeaderRoutes(): iterable
    {
        return self::cases(self::IN_HEADER);
    }

    /** @return iterable<string,array{string}> */
    public static function inBodyRoutes(): iterable
    {
        return self::cases(self::IN_BODY);
    }

    /** @return iterable<string,array{string}> */
    public static function ownRoutes(): iterable
    {
        return self::cases(self::OWN);
    }

    /** @return iterable<string,array{string}> */
    public static function orderViewRoutes(): iterable
    {
        return self::cases(self::VIEWS_OF_AN_ORDER);
    }

    /** @return iterable<string,array{string}> */
    public static function adminRoutes(): iterable
    {
        return self::cases(array_filter(self::routes(), self::isAdmin(...)));
    }

    /**
     * @param array<string> $routes
     * @return iterable<string,array{string}>
     */
    private static function cases(array $routes): iterable
    {
        foreach ($routes as $route) {
            yield $route => [$route];
        }
    }

    /** @return list<string> */
    private static function routes(): array
    {
        $routes = [];
        foreach (Application::make(AttributeMapper::class) as $map) {
            $routes[] = $map->method->value . ' ' . $map->path;
        }

        return $routes;
    }

    private static function isAdmin(string $route): bool
    {
        return preg_match('~\A[A-Z]+ /admin(/|\z)~', $route) === 1;
    }

    /** The first alternative of each parameter, any uuid for the uuids. */
    private static function fill(string $path, string $uuid): string
    {
        $path = str_replace('[uuid:id]', $uuid, $path);
        $path = (string) preg_replace('~\[uuid:\w+\]~', $uuid, $path);
        $path = (string) preg_replace('~/\[[^\]]*\]\?~', '', $path);
        $path = (string) preg_replace('~\[reject:\w+\]~', 'reject', $path);
        $path = (string) preg_replace('~\[a:\w+\]~', 'abc', $path);
        $path = (string) preg_replace_callback(
            '~\[([a-z-]+)(\|[^:\]]*)?(:\w+)?\]~',
            static fn(array $match): string => $match[1],
            $path,
        );

        return $path;
    }

    private function targetB(string $path): string
    {
        return strtr($path, [
            '[uuid:wid]/invitations/[uuid:id]' => $this->b->id() . '/invitations/' . $this->b->invitation->getId(),
            '[uuid:id]' => $this->b->id(),
            '[uuid:tid]' => (string) $this->b->team->getId(),
            '[uuid:uid]' => (string) $this->b->learner->getId(),
        ]);
    }

    private function assertRefusedAndUntouched(ResponseInterface $response, string $route): void
    {
        self::assertContains($response->getStatusCode(), [403, 404], $route . ': ' . $response->getBody());
        $this->assertNothingOfB($response, $route);
        $this->assertBIsUntouched($route);
    }

    private function assertNothingOfB(ResponseInterface $response, string $route): void
    {
        $body = (string) $response->getBody();
        foreach (
            [
                $this->b->workspace->getName()->value,
                $this->b->team->getName()->value,
                $this->b->owner->getEmail()->value,
                $this->b->invitation->getEmail()->value,
                $this->b->id(),
                (string) $this->b->team->getId(),
                (string) $this->b->order->getId(),
                (string) $this->b->subscription->getId(),
                (string) $this->b->invitation->getId(),
            ] as $secret
        ) {
            self::assertStringNotContainsString($secret, $body, $route);
        }
    }

    private function assertBIsUntouched(string $route): void
    {
        self::assertSame($this->digestOfB ??= $this->digest(), $this->digest(), $route);
    }

    private ?string $digestOfB = null;

    /** Every row of B, as MySQL holds it. */
    private function digest(): string
    {
        $id = $this->b->workspace->getId()->getValue()->getBytes();
        $rows = [];
        foreach (['workspace_membership', 'workspace_invitation', 'team', 'team_membership', 'subscription', '`order`', 'workspace_usage', 'file'] as $table) {
            $rows[$table] = $this->connection()->fetchAllAssociative(
                "SELECT * FROM $table WHERE workspace_id = ?" . ($table === 'workspace_usage' ? '' : ' ORDER BY id'),
                [$id],
                [ParameterType::BINARY],
            );
        }
        $rows['workspace'] = $this->connection()->fetchAllAssociative(
            'SELECT * FROM workspace WHERE id = ?',
            [$id],
            [ParameterType::BINARY],
        );

        return md5(serialize($rows));
    }
}
