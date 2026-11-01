<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use AgentWork\Application\MissionTriggers;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\RoutineFireRequestHandler;

/**
 * 24/09 : curl sous Windows envoyait « Café » hors UTF-8 ; le corps illisible
 * était ignoré et l'exécution partait sans le texte, sans que l'appelant le sache.
 */
final class RoutineFireRequestHandlerTest extends TestCase
{
    public function testAnUnreadableBodyIsRefusedBeforeAnythingRuns(): void
    {
        // Refusé avant tout appel à la routine : une instance vide suffit.
        $handler = new RoutineFireRequestHandler((new \ReflectionClass(MissionTriggers::class))->newInstanceWithoutConstructor());

        foreach (["{\"text\":\"Caf\xE9\"}", '{"text":', '{"text":42}'] as $body) {
            $response = $handler->handle((new ServerRequest([], [], '/api/routines/x/fire', 'POST'))
                ->withHeader('Authorization', 'Bearer awr_test')
                ->withBody((new StreamFactory())->createStream($body)));

            self::assertSame(422, $response->getStatusCode(), $body);
            self::assertSame('{"code":"invalid_json_body"}', (string) $response->getBody());
        }
    }
}
