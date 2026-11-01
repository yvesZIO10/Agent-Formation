<?php

declare(strict_types=1);

namespace Tests\Unit\Stat;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\ProductEventsApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Stat\Application\Commands\TrackProductEventsCommand;
use Stat\Domain\ValueObjects\ProductEventName;

final class ProductEventsApiTest extends TestCase
{
    public function testTheEndpointEnforcesTheDocumentedSchema(): void
    {
        $captured = null;

        $handler = new ProductEventsApi(
            $this->validatorAcceptingAnything(),
            $this->dispatcherCapturing($captured),
        );

        $response = $handler->handle($this->requestWithEvents([
            // Legitimate: kept as is.
            ['name' => 'generation_started', 'module' => 'imagine', 'attribute' => 'flux-pro'],
            // Unknown name: dropped entirely.
            ['name' => 'prompt_typed', 'module' => 'imagine', 'attribute' => 'x'],
            // Prompt in the attribute: the step counts, the text does not.
            ['name' => 'generation_failed', 'module' => 'video', 'attribute' => 'un chat sur mars'],
            // Unknown module: normalized to empty.
            ['name' => 'advanced_opened', 'module' => 'writer', 'attribute' => ''],
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertInstanceOf(TrackProductEventsCommand::class, $captured);
        self::assertSame([
            ['name' => ProductEventName::GENERATION_STARTED, 'module' => 'imagine', 'attribute' => 'flux-pro'],
            ['name' => ProductEventName::GENERATION_FAILED, 'module' => 'video', 'attribute' => ''],
            ['name' => ProductEventName::ADVANCED_OPENED, 'module' => '', 'attribute' => ''],
        ], $captured->events);

        $body = json_decode((string) $response->getBody(), true);
        self::assertTrue($body['ok']);
        self::assertSame(3, $body['accepted']);
    }

    public function testABatchIsCappedAtTwentyFiveEvents(): void
    {
        $captured = null;

        $handler = new ProductEventsApi(
            $this->validatorAcceptingAnything(),
            $this->dispatcherCapturing($captured),
        );

        $handler->handle($this->requestWithEvents(array_fill(
            0,
            40,
            ['name' => 'module_opened', 'module' => 'imagine', 'attribute' => ''],
        )));

        self::assertCount(25, $captured->events);
    }

    public function testNothingIsDispatchedWhenEveryEventIsRejected(): void
    {
        $dispatcher = $this
            ->getMockBuilder(Dispatcher::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['dispatch'])
            ->getMock();
        $dispatcher->expects(self::never())->method('dispatch');

        $handler = new ProductEventsApi($this->validatorAcceptingAnything(), $dispatcher);

        $response = $handler->handle($this->requestWithEvents([
            ['name' => 'not_in_the_schema', 'module' => 'imagine', 'attribute' => ''],
        ]));

        $body = json_decode((string) $response->getBody(), true);
        self::assertTrue($body['ok']);
        self::assertSame(0, $body['accepted']);
    }

    private function requestWithEvents(array $events): ServerRequest
    {
        return (new ServerRequest())->withParsedBody(['events' => $events]);
    }

    private function validatorAcceptingAnything(): Validator
    {
        return $this->createMock(Validator::class);
    }

    private function dispatcherCapturing(?TrackProductEventsCommand &$captured): Dispatcher
    {
        $dispatcher = $this
            ->getMockBuilder(Dispatcher::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['dispatch'])
            ->getMock();

        $dispatcher->method('dispatch')->willReturnCallback(
            function (TrackProductEventsCommand $cmd) use (&$captured): int {
                $captured = $cmd;

                return array_sum(array_map(static fn (): int => 1, $cmd->events));
            }
        );

        return $dispatcher;
    }
}
