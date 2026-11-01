<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use PHPUnit\Framework\TestCase;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Tests\Support\Fixtures;

/**
 * This service decides whether someone may create another template, so a
 * mistake here either blocks a paying customer or gives the quota away.
 */
final class PromptKitPlanServiceTest extends TestCase
{
    public function testAWorkspaceWithoutASubscriptionGetsTheDefaults(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $service = new PromptKitPlanService($this->repository());

        self::assertFalse($service->isEnabled($workspace));
        self::assertFalse($service->allowsWorkspaceTemplates($workspace));

        // No plan means no ceiling to compare against, so creation is not the
        // thing that blocks — the feature flag above already did.
        self::assertNull($service->getCustomTemplatesLimit($workspace));
        self::assertTrue($service->canCreateTemplate($workspace, $user));
    }

    public function testOwnedTemplatesCountBothScopesTheUserCanCreate(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        // Private and workspace-shared templates both count against the quota:
        // sharing one with the team is not a way to get another for free.
        $service = new PromptKitPlanService($this->repository([
            Scope::USER->value => 3,
            Scope::WORKSPACE->value => 2,
        ]));

        self::assertSame(5, $service->countOwnedTemplates($workspace, $user));
    }

    /**
     * @param array<string,int> $counts Number of templates per scope.
     */
    private function repository(array $counts = []): PresetRepositoryInterface
    {
        $repo = $this->createMock(PresetRepositoryInterface::class);
        $repo->method('filterByWorkspace')->willReturnSelf();
        $repo->method('filterByUser')->willReturnSelf();

        $scope = null;
        $repo->method('filterByScope')->willReturnCallback(
            function (Scope $value) use ($repo, &$scope): PresetRepositoryInterface {
                $scope = $value;

                return $repo;
            }
        );
        // A closure, not an arrow function: the latter captures by value and
        // would freeze $scope at the null it holds right now.
        $repo->method('count')->willReturnCallback(
            static function () use ($counts, &$scope): int {
                return $counts[$scope?->value] ?? 0;
            }
        );

        return $repo;
    }
}
