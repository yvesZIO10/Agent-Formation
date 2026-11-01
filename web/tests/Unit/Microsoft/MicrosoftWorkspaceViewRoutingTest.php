<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Dispatcher;
use Easy\Router\Mapper\AttributeMapper;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Microsoft\EnableMicrosoftDelegatedWriteRequestHandler;
use Presentation\RequestHandlers\App\Workspace\MicrosoftWorkspaceView;
use Psr\Container\ContainerInterface;
use ReflectionClass;

final class MicrosoftWorkspaceViewRoutingTest extends TestCase
{
    public function testMicrosoftWorkspaceRoutesAreMappedAtTheirCanonicalPaths(): void
    {
        $dispatcher = new Dispatcher($this->container());
        $mapper = new AttributeMapper();
        $sourceDirectory = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers';
        $mapper->addPath($sourceDirectory . '/App/Workspace');
        $mapper->addPath($sourceDirectory . '/Api/Microsoft');
        $mapper->disableCaching();
        $dispatcher->pushMapper($mapper);

        $request = new ServerRequest(
            [],
            [],
            'http://127.0.0.1/app/workspace/microsoft',
            'GET',
        );

        self::assertInstanceOf(
            MicrosoftWorkspaceView::class,
            $dispatcher->dispatch($request)->getRequestHandler(),
        );

        $request = new ServerRequest(
            [],
            [],
            'https://avatawork.localhost/api/workspaces/'
                . '019f50c7-4ab7-713a-8f0f-5938eed88492/microsoft/connections/'
                . '01a03834-0404-737c-89a9-6678bbdc1eb2/grants/'
                . '019f50c7-4ab7-713a-8f0f-5938eed88493/enable-write',
            RequestMethod::POST->value,
        );

        self::assertInstanceOf(
            EnableMicrosoftDelegatedWriteRequestHandler::class,
            $dispatcher->dispatch($request)->getRequestHandler(),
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
