<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Easy\Router\Dispatcher;
use Easy\Router\Exceptions\MethodNotAllowedException;
use Easy\Router\Exceptions\RouteNotFoundException;
use Easy\Router\Mapper\AttributeMapper;
use Easy\Router\Route as MatchedRoute;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * C2-38: the Publication module is not registered, so its blog routes are
 * not declared any more. Before this correction 22 routes under /blog and
 * /admin/blog were exposed and answered 500.
 */
final class BlogRoutesRemovedTest extends TestCase
{
    /**
     * A former blog address either matches no route or falls to a generic
     * handler (catch-all page), never to a blog handler.
     *
     * @dataProvider formerBlogRoutes
     */
    public function testAFormerBlogRouteIsNotDeclared(string $path, RequestMethod $method): void
    {
        $dispatcher = new Dispatcher($this->container());
        $mapper = new AttributeMapper();
        $mapper->addPath(dirname(__DIR__, 3) . '/src');
        $mapper->disableCaching();
        $dispatcher->pushMapper($mapper);

        try {
            $route = $dispatcher->dispatch(new ServerRequest([], [], 'http://127.0.0.1' . $path, $method->value));
        } catch (RouteNotFoundException | MethodNotAllowedException) {
            self::assertTrue(true, 'no route for this address and method');

            return;
        }

        self::assertInstanceOf(MatchedRoute::class, $route);
        $handler = $route->getRequestHandler();
        $class = is_object($handler) ? $handler::class : (string) $handler;
        self::assertStringNotContainsStringIgnoringCase('blog', $class, $path . ' is served by ' . $class);
    }

    /** @return iterable<string, array{string, RequestMethod}> */
    public static function formerBlogRoutes(): iterable
    {
        yield 'blog index' => ['/blog', RequestMethod::GET];
        yield 'blog archive' => ['/blog/archive', RequestMethod::GET];
        yield 'blog post' => ['/blog/some-post', RequestMethod::GET];
        yield 'blog feed' => ['/blog/rss.xml', RequestMethod::GET];
        yield 'blog subscription' => ['/blog/subscribe', RequestMethod::POST];
        yield 'blog confirmation' => ['/blog/confirm/some-token', RequestMethod::GET];
        yield 'blog unsubscription' => ['/blog/unsubscribe/some-token', RequestMethod::GET];
        yield 'admin dashboard' => ['/admin/blog', RequestMethod::GET];
        yield 'admin posts' => ['/admin/blog/posts', RequestMethod::GET];
        yield 'admin post save' => ['/admin/blog/posts', RequestMethod::POST];
        yield 'admin settings' => ['/admin/blog/settings', RequestMethod::POST];
        yield 'admin subscribers export' => ['/admin/blog/subscribers/export', RequestMethod::GET];
    }

    public function testNoRequestHandlerDeclaresABlogPath(): void
    {
        $directory = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers';
        $checked = 0;

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($directory) + 1, -4);
            $class = 'Presentation\\RequestHandlers\\' . str_replace('/', '\\', $relative);
            if (!class_exists($class)) {
                continue;
            }

            foreach ((new ReflectionClass($class))->getAttributes() as $attribute) {
                if (!in_array($attribute->getName(), [Route::class, Path::class], true)) {
                    continue;
                }
                $declared = (string) ($attribute->getArguments()['path'] ?? $attribute->getArguments()[0] ?? '');
                self::assertStringNotContainsString('blog', strtolower($declared), $class);
                $checked++;
            }
        }

        self::assertGreaterThan(100, $checked);
    }

    private function container(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): object
            {
                return (new ReflectionClass($id))->newInstanceWithoutConstructor();
            }

            public function has(string $id): bool
            {
                return class_exists($id);
            }
        };
    }
}
