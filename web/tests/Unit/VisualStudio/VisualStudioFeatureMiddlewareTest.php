<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\VisualStudioFeatureMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/** L'API Canva suit la même règle que la page : option globale et forfait. */
final class VisualStudioFeatureMiddlewareTest extends TestCase
{
    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(status: 204);
            }
        };
    }

    public function testTheGlobalOptionOffRefusesEveryCall(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $request = (new ServerRequest())->withAttribute(WorkspaceEntity::class, $workspace);

        $response = (new VisualStudioFeatureMiddleware(false))->process($request, $this->handler());

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('visual_studio_disabled', (string) $response->getBody());
    }

    public function testAWorkspaceWithoutSubscriptionPasses(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $request = (new ServerRequest())->withAttribute(WorkspaceEntity::class, $workspace);

        self::assertSame(204, (new VisualStudioFeatureMiddleware(true))->process($request, $this->handler())->getStatusCode());
    }
}
