<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Services\PrivateModeContext;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\Middlewares\PrivateModeMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A screen private mode does not cover (k04) sends X-Private-Mode: off. The
 * cookie the browser still carries must then neither scope its lists nor make
 * what it creates temporary.
 */
final class PrivateModeMiddlewareTest extends TestCase
{
    private const SESSION = '01890a5d-ac96-774b-bcce-b302099a8057';

    public function testTheCookieTurnsPrivateModeOn(): void
    {
        $context = $this->run_(['cookie' => self::SESSION]);

        self::assertTrue($context->isActive());
        self::assertSame(self::SESSION, $context->getSession()?->value?->toString());
    }

    public function testAnOffHeaderWinsOverTheCookie(): void
    {
        $context = $this->run_(['cookie' => self::SESSION, 'header' => 'off']);

        self::assertFalse($context->isActive());
        self::assertNull($context->getSession());
    }

    /** @param array{cookie?:string, header?:string} $with */
    private function run_(array $with): PrivateModeContext
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $plan = new PlanEntity(new Title('Private mode'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['private_mode' => true]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));

        $request = (new ServerRequest())->withAttribute(WorkspaceEntity::class, $workspace);
        if (isset($with['cookie'])) {
            $request = $request->withCookieParams([PrivateModeMiddleware::COOKIE => $with['cookie']]);
        }
        if (isset($with['header'])) {
            $request = $request->withHeader(PrivateModeMiddleware::HEADER, $with['header']);
        }

        $context = new PrivateModeContext(1);
        (new PrivateModeMiddleware($context, true))->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        });

        return $context;
    }
}
