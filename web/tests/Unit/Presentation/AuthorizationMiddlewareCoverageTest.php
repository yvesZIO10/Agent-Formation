<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\UnauthorizedException;
use Presentation\Middlewares\AuthorizationMiddleware;
use Presentation\RequestHandlers\Admin\AbstractAdminRequestHandler;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\App\AppView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

/**
 * US-105: who reaches what. The administration is closed to anyone but an
 * active administrator, the application to anyone but an active account.
 */
final class AuthorizationMiddlewareCoverageTest extends TestCase
{
    private int $handled = 0;

    /** @dataProvider protectedPaths */
    public function testAnonymousVisitorIsRefused(string $path): void
    {
        $this->assertRefused($path, null);
    }

    /** @dataProvider protectedPaths */
    public function testInactiveAccountIsRefusedWhateverItsRole(string $path): void
    {
        $this->assertRefused($path, $this->user(Role::USER, Status::INACTIVE));
        $this->assertRefused($path, $this->user(Role::ADMIN, Status::INACTIVE));
    }

    /** @return iterable<string, array{string}> */
    public static function protectedPaths(): iterable
    {
        yield 'application api' => ['/api/library/images'];
        yield 'application page' => ['/app/billing'];
        yield 'administration page' => ['/admin/users'];
        yield 'administration api' => ['/admin/api/users'];
    }

    /** @dataProvider administrationPaths */
    public function testOrdinaryUserNeverReachesTheAdministration(string $path): void
    {
        $this->assertRefused($path, $this->user(Role::USER, Status::ACTIVE));
    }

    /** @dataProvider administrationPaths */
    public function testAdministratorReachesTheAdministration(string $path): void
    {
        $this->process($path, $this->user(Role::ADMIN, Status::ACTIVE));

        self::assertSame(1, $this->handled);
    }

    /** @return iterable<string, array{string}> */
    public static function administrationPaths(): iterable
    {
        yield 'dashboard' => ['/admin'];
        yield 'users page' => ['/admin/users'];
        yield 'users api' => ['/admin/api/users'];
        yield 'settings api' => ['/admin/api/options'];
        yield 'update' => ['/admin/api/update'];
    }

    public function testActiveUserReachesTheApplication(): void
    {
        $this->process('/api/library/images', $this->user(Role::USER, Status::ACTIVE));
        $this->process('/app/billing', $this->user(Role::USER, Status::ACTIVE));

        self::assertSame(2, $this->handled);
    }

    public function testAuthenticationEndpointsAreOpenToAnonymousVisitors(): void
    {
        $this->process('/api/auth/basic', null);
        $this->process('/api/auth/recovery', null);

        self::assertSame(2, $this->handled);
    }

    /**
     * C2-35: the guard recognises exact prefixes, not substrings. Before
     * this correction "/auth/" anywhere in the path opened the route to
     * anonymous visitors, and "/admin" anywhere closed it to users.
     *
     * @dataProvider pathsThatOnlyLookLikeTheAuthenticationApi
     */
    public function testAPathThatOnlyContainsAuthIsNotOpenToAnonymousVisitors(string $path): void
    {
        $this->assertRefused($path, null);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsThatOnlyLookLikeTheAuthenticationApi(): iterable
    {
        yield 'auth in the middle of an api path' => ['/api/library/auth/items'];
        yield 'auth in the middle of an app path' => ['/app/auth/settings'];
        yield 'auth as a query-like segment' => ['/api/users/auth/'];
        yield 'auth in the administration' => ['/admin/auth/users'];
        yield 'prefix of a longer segment' => ['/api/authors'];
    }

    /** @dataProvider pathsThatOnlyLookLikeTheAdministration */
    public function testAPathThatOnlyContainsAdminIsNotReservedToAdministrators(string $path): void
    {
        $this->process($path, $this->user(Role::USER, Status::ACTIVE));

        self::assertSame(1, $this->handled);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsThatOnlyLookLikeTheAdministration(): iterable
    {
        yield 'admin in the middle of an app path' => ['/app/workspaces/admin/members'];
        yield 'admin in the middle of an api path' => ['/api/presets/admin'];
        yield 'prefix of a longer segment' => ['/app/administration'];
    }

    public function testTheAdministrationGuardCoversTheExactPrefixOnly(): void
    {
        $this->assertRefused('/admin', $this->user(Role::USER, Status::ACTIVE));
        $this->assertRefused('/admin/', $this->user(Role::USER, Status::ACTIVE));
        $this->process('/administrators', $this->user(Role::USER, Status::ACTIVE));

        self::assertSame(1, $this->handled);
    }

    public function testRoleIsAUserByDefault(): void
    {
        $user = new UserEntity(new Email('new@example.test'), new FirstName('New'), new LastName('User'));

        self::assertSame(Role::USER, $user->getRole());
    }

    public function testEveryAreaThatNeedsAnAccountCarriesTheMiddleware(): void
    {
        foreach ([AbstractAdminRequestHandler::class, Api::class, AppView::class] as $area) {
            self::assertContains(AuthorizationMiddleware::class, $this->middlewares($area), $area);
        }
    }

    public function testEveryAdministrationHandlerIsBehindTheAdministrationGuard(): void
    {
        $directory = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Admin';
        $checked = 0;

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($directory) + 1, -4);
            $class = 'Presentation\\RequestHandlers\\Admin\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || !$reflection->implementsInterface(RequestHandlerInterface::class)) {
                continue;
            }

            self::assertTrue(
                $reflection->isSubclassOf(AbstractAdminRequestHandler::class),
                $class . ' handles an administration route without the administration guard',
            );
            $checked++;
        }

        self::assertGreaterThan(40, $checked);
    }

    private function assertRefused(string $path, ?UserEntity $user): void
    {
        try {
            $this->process($path, $user);
            // A member opening an admin page is sent back to /app instead of an
            // error, so the session survives (V5.1, 24/09): refused all the same.
            self::assertSame(0, $this->handled, $path . ' was reached.');
        } catch (UnauthorizedException) {
            self::assertSame(0, $this->handled);
        }
    }

    private function process(string $path, ?UserEntity $user): void
    {
        $request = (new ServerRequest())->withUri(new Uri('https://app.example.test' . $path));
        if ($user !== null) {
            $request = $request->withAttribute(UserEntity::class, $user);
        }

        (new AuthorizationMiddleware())->process($request, new class (function (): void {
            $this->handled++;
        }) implements RequestHandlerInterface {
            public function __construct(private \Closure $reached)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->reached)();

                return new EmptyResponse();
            }
        });
    }

    private function user(Role $role, Status $status): UserEntity
    {
        $user = new UserEntity(new Email('account@example.test'), new FirstName('Some'), new LastName('Account'));
        $user->setRole($role);
        $user->setStatus($status);

        return $user;
    }

    /**
     * @param class-string $class
     * @return list<mixed>
     */
    private function middlewares(string $class): array
    {
        $middlewares = [];
        foreach ((new ReflectionClass($class))->getAttributes() as $attribute) {
            $middlewares = [...$middlewares, ...array_values($attribute->getArguments())];
        }

        return $middlewares;
    }
}
