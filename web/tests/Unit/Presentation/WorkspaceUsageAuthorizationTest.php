<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Workspaces\DatasetApi;
use Presentation\RequestHandlers\Api\Workspaces\ListUsageLogs;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class WorkspaceUsageAuthorizationTest extends TestCase
{
    /** @dataProvider handlerProvider */
    public function testForeignWorkspaceIsHiddenBeforeStatsAreDispatched(string $handlerClass): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $outsider = new UserEntity(
            new Email('usage-outsider@example.test'),
            new FirstName('Usage'),
            new LastName('Outsider')
        );

        $workspaceDispatcher = $this->createMock(Dispatcher::class);
        $workspaceDispatcher->expects(self::once())
            ->method('dispatch')
            ->willReturn($workspace);
        $statsDispatcher = $this->createMock(Dispatcher::class);
        $statsDispatcher->expects(self::never())->method('dispatch');
        $accessControl = new WorkspaceAccessControl($workspaceDispatcher);

        $handler = $handlerClass === DatasetApi::class
            ? new DatasetApi($statsDispatcher, $accessControl)
            : new ListUsageLogs($statsDispatcher, $accessControl, 'unpaced');
        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $outsider)
            ->withAttribute('wid', (string) $workspace->getId());

        try {
            $handler->handle($request);
            self::fail('A foreign workspace usage endpoint was accessible.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::NOT_FOUND, $exception->statusCode);
        }
    }

    public static function handlerProvider(): array
    {
        return [
            'dataset' => [DatasetApi::class],
            'usage log' => [ListUsageLogs::class],
        ];
    }
}
