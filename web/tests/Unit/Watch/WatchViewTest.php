<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use AgentWork\Infrastructure\RuntimeProfile;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\App\WatchView;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Presentation\Services\ChatFeatureGate;
use Presentation\Services\ChatModelDirectory;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use Watch\Application\Services\WatchFeatureGate;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchViewTest extends TestCase
{
    public function testDisabledFeatureRedirectsWithoutExposingTheApplication(): void
    {
        $response = (new WatchView(
            new WatchFeatureGate(false),
            $this->models(),
            new ChatFeatureGate(false),
            new RuntimeProfile([]),
        ))->handle(new ServerRequest());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app', $response->getHeaderLine('Location'));
    }

    public function testTheFormerVeilleAddressLeadsToRoutinesWithItsLink(): void
    {
        $response = (new WatchView(
            new WatchFeatureGate(true),
            $this->models(),
            new ChatFeatureGate(false),
            new RuntimeProfile([]),
        ))->handle((new ServerRequest())->withUri(new Uri('https://app.example.test/app/veille?watch_id=watch-1')));

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/app/routines?watch_id=watch-1', $response->getHeaderLine('Location'));
    }

    public function testEnabledFeaturePreservesFolderAndWatchDeepLinks(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $this->enableWatch($workspace);
        $request = (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withQueryParams([
                'folder_id' => ' folder-1 ',
                'watch_id' => ' watch-1 ',
            ]);

        $response = (new WatchView(
            new WatchFeatureGate(true),
            $this->models(),
            new ChatFeatureGate(false),
            new RuntimeProfile([]),
        ))->handle($request);

        self::assertInstanceOf(ViewResponse::class, $response);
        self::assertSame('/templates/app/veille.twig', $response->getTemplate());
        $data = $response->getData();
        self::assertSame('folder-1', $data['initial_folder_id']);
        self::assertSame('watch-1', $data['initial_watch_id']);
        self::assertTrue($data['watch_enabled']);
        self::assertFalse($data['agents_enabled']);
        // The briefing hosts the real Chat composer: with Chat disabled it
        // offers no model and accepts no upload.
        self::assertSame([], $data['chat_services']);
        self::assertSame([], $data['chat_file_types']);
    }

    private function models(): ChatModelDirectory
    {
        return new ChatModelDirectory($this->createMock(ModelRegistry::class));
    }

    private function enableWatch(WorkspaceEntity $workspace): void
    {
        $plan = new PlanEntity(
            new Title('Watch view test'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'watch' => ['is_enabled' => true],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot(),
        ));
    }
}
