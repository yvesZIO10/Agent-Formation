<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityEvaluator;
use Progression\Application\Services\AdaptiveRemediationService;
use Progression\Application\Services\CoachRuntimeAssistantAdapter;
use Progression\Application\Services\CoachRoleplayService;
use Progression\Application\Services\LearningSessionGenerator;
use Progression\Application\Services\MemoryCardService;
use Progression\Application\Services\PedagogicalPlanner;
use Psr\Container\ContainerInterface;
use ReflectionProperty;

final class ProgressionContainerWiringTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testApplicationContainerInjectsRuntimeAssistantIntoCoachAiServices(): void
    {
        $container = $this->applicationContainer();

        $planner = $container->get(PedagogicalPlanner::class);
        $sessionGenerator = $container->get(LearningSessionGenerator::class);
        $activityEvaluator = $container->get(ActivityEvaluator::class);
        $remediationService = $container->get(AdaptiveRemediationService::class);
        $memoryCardService = $container->get(MemoryCardService::class);
        $roleplayService = $container->get(CoachRoleplayService::class);

        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($planner, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($sessionGenerator, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($activityEvaluator, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($remediationService, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($this->property($memoryCardService, 'contentGenerator'), 'runtimeAdapter')
        );
        self::assertInstanceOf(
            CoachRuntimeAssistantAdapter::class,
            $this->property($roleplayService, 'runtimeAdapter')
        );
    }

    private function applicationContainer(): ContainerInterface
    {
        $root = dirname(__DIR__, 3);
        $fixtureRoot = sys_get_temp_dir() . '/avatawork-wiring-registry-' . bin2hex(random_bytes(6));
        mkdir($fixtureRoot . '/config/registry', 0700, true);
        copy($root . '/config/registry/base.json', $fixtureRoot . '/config/registry/base.json');

        try {
            // Exercise real production providers and bootstrappers using the shipped
            // catalog, independent of a developer's encrypted registry and BYOK keys.
            $container = require $root . '/bootstrap/container.php';
            $registry = new \Shared\Infrastructure\Services\ModelRegistry(
                $this->createStub(\Shared\Infrastructure\Helpers\AssetHelper::class),
                $fixtureRoot,
                new \Shared\Infrastructure\Security\ModelRegistrySecretCipher(
                    \Tests\Support\InMemoryKeyEncryptionKeyProvider::oneVersion(),
                ),
                'test',
            );
            $container->set(\Shared\Infrastructure\Services\ModelRegistry::class, $registry);
            $app = new \Application($container, true);
            $app->addServiceProvider(...$container->get('providers'))
                ->addBootstrapper(...$container->get('bootstrappers'))
                ->boot();

            return $container;
        } finally {
            unlink($fixtureRoot . '/config/registry/base.json');
            rmdir($fixtureRoot . '/config/registry');
            rmdir($fixtureRoot . '/config');
            rmdir($fixtureRoot);
        }
    }

    private function property(object $object, string $property): mixed
    {
        $reflection = new ReflectionProperty($object, $property);
        $reflection->setAccessible(true);

        return $reflection->getValue($object);
    }
}
