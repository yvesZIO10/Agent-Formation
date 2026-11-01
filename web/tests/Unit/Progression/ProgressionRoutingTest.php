<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Dispatcher;
use Easy\Router\Mapper\AttributeMapper;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Progression\ProgressionLegacyEndpointRequestHandler;
use Presentation\RequestHandlers\App\Account\AccountView;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Shared\Infrastructure\I18n\LocaleSettings;

final class ProgressionRoutingTest extends TestCase
{
    public function testProgressionAppAndApiRoutesAreMapped(): void
    {
        $dispatcher = new Dispatcher($this->container());
        $mapper = new AttributeMapper();
        $mapper->addPath(dirname(__DIR__, 3) . '/src');
        $mapper->disableCaching();

        $dispatcher->pushMapper($mapper);

        self::assertInstanceOf(
            AccountView::class,
            $dispatcher->dispatch($this->request('/app/account/progression'))->getRequestHandler()
        );
        foreach ([
            $this->request('/api/progression/goals'),
            $this->request('/api/progression/sources'),
            $this->request('/api/progression/goals/019ea9d8-7fd6-738d-b3df-1a11a97bf111/analytics'),
            $this->request('/api/progression/activities/019ea9d8-7fd6-738d-b3df-1a11a97bf111', RequestMethod::PATCH),
            $this->request('/api/progression/activities/019ea9d8-7fd6-738d-b3df-1a11a97bf111/retry', RequestMethod::POST),
        ] as $request) {
            self::assertInstanceOf(
                ProgressionLegacyEndpointRequestHandler::class,
                $dispatcher->dispatch($request)->getRequestHandler()
            );
        }
    }

    public function testLegacyProgressionAccountViewRedirectsToCoach(): void
    {
        $response = (new AccountView($this->createMock(LocaleSettings::class)))->handle(
            $this->request('/app/account/progression')->withAttribute('name', 'progression')
        );

        // Portia 5 moved the account pages and redirects every legacy URL permanently.
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/app/coach', $response->getHeaderLine('Location'));
    }

    private function request(string $path, RequestMethod $method = RequestMethod::GET): ServerRequest
    {
        return new ServerRequest(
            [],
            [],
            'http://127.0.0.1' . $path,
            $method->value
        );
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
