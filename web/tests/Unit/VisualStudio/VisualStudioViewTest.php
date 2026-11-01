<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title as PlanTitle;
use Laminas\Diactoros\ServerRequest;
use Option\Infrastructure\OptionResolver;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\App\VisualStudioView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/** La page Canva suit l'option globale puis le forfait. */
final class VisualStudioViewTest extends TestCase
{
    private function view(bool $visualStudioEnabled = true, bool $imagineEnabled = false): VisualStudioView
    {
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->method('canResolve')->willReturn(false);

        return new VisualStudioView(
            $this->createMock(ModelRegistry::class),
            $resolver,
            $this->createMock(CostCalculator::class),
            $visualStudioEnabled,
            $imagineEnabled,
        );
    }

    private function request(WorkspaceEntity $workspace): ServerRequestInterface
    {
        return (new ServerRequest())->withAttribute(WorkspaceEntity::class, $workspace);
    }

    private function subscribe(WorkspaceEntity $workspace, bool $visualStudioEnabled): void
    {
        $plan = new PlanEntity(new PlanTitle('Canva test'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['visual_studio' => ['is_enabled' => $visualStudioEnabled]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
    }

    public function testTheGlobalOptionOffRedirectsToTheApp(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        $response = $this->view(false)->handle($this->request($workspace));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app', $response->getHeaderLine('Location'));
    }

    public function testAPlanWithoutCanvaRedirects(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $this->subscribe($workspace, false);

        $response = $this->view()->handle($this->request($workspace));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app', $response->getHeaderLine('Location'));
    }

    public function testAWorkspaceWithoutSubscriptionSeesThePage(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        $response = $this->view()->handle($this->request($workspace));

        self::assertInstanceOf(ViewResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->getData()['capabilities']['visual_studio']['enabled']);
    }

    public function testImageServicesAreEmptyWhenImagineIsOff(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $this->subscribe($workspace, true);

        $response = $this->view(true, false)->handle($this->request($workspace));

        self::assertInstanceOf(ViewResponse::class, $response);
        self::assertSame([], $response->getData()['image_services']);
        self::assertFalse($response->getData()['capabilities']['imagine']['enabled']);
    }
}
