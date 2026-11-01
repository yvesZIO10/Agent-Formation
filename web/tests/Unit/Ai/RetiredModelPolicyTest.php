<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\Services\RetiredModelPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\AiServiceFactory;
use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final class RetiredModelPolicyTest extends TestCase
{
    public function testExactAliasesSnapshotsAndEndpointsAreBlockedWithoutBlockingSuccessors(): void
    {
        foreach (['gpt-4', 'openrouter/openai/gpt-4', 'gpt-4-0613', 'gpt-image-1', 'claude-sonnet-4-0', 'fal-ai/veo3/image-to-video'] as $key) {
            self::assertTrue(RetiredModelPolicy::isRetired($key), $key);
        }
        foreach (['gpt-4.1-mini', 'gpt-4o', 'gpt-image-2', 'claude-sonnet-4-6', 'fal-ai/veo3.1', 'command-r', null] as $key) {
            self::assertFalse(RetiredModelPolicy::isRetired($key), (string) $key);
        }
    }

    public function testPlansDropRetiredGrantsAndClearExplicitDefaultsWithoutBroadeningAccess(): void
    {
        $config = new PlanConfig(['models' => ['gpt-4' => true, 'gpt-4.1-mini' => false], 'writer' => ['model' => 'gpt-4']]);
        self::assertSame(['gpt-4.1-mini' => false], $config->models);
        // WriterConfig no longer carries a model (Portia 5); the stored
        // explicit default is still cleared before the plan config is built.
        self::assertSame('', RetiredModelPolicy::cleanConfiguration(['writer' => ['model' => 'gpt-4']])['writer']['model']);
        self::assertNull((new PlanConfig(['models' => null]))->models);
        self::assertSame([], (new PlanConfig(['models' => []]))->models);
    }

    public function testFactoryRejectsBeforeInstantiatingOrCallingAnyProvider(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('get');
        $factory = new AiServiceFactory($container);
        $factory->register(VideoServiceInterface::class);
        $this->expectException(DomainException::class);
        $factory->create(VideoServiceInterface::class, new Model('decart/lucy-14b'));
    }

    public function testGrantWithoutSubscriptionDoesNotRestoreRetiredModels(): void
    {
        $workspace = (new \ReflectionClass(WorkspaceEntity::class))->newInstanceWithoutConstructor();
        self::assertFalse($workspace->isModelGranted('sora-2'));
    }

    public function testCleanupIsIdempotentAndDoesNotRewritePromptsOrSecretFields(): void
    {
        $data = ['models' => ['sora-2' => true, 'gpt-image-2' => true], 'prompt' => 'gpt-4', 'api_key' => 'gpt-4', 'nested' => ['model' => 'gpt-4']];
        $clean = RetiredModelPolicy::cleanConfiguration($data);
        self::assertSame($clean, RetiredModelPolicy::cleanConfiguration($clean));
        self::assertSame('gpt-4', $clean['prompt']);
        self::assertSame('gpt-4', $clean['api_key']);
        self::assertSame('', $clean['nested']['model']);
    }

    public function testRenamingACardCannotHideItsRetiredRoute(): void
    {
        self::assertTrue(RetiredModelPolicy::isRetiredCard(['key' => 'custom-lucy', 'config' => ['frames' => ['endpoint' => '/decart/lucy-14b/image-to-video']]]));
        self::assertTrue(RetiredModelPolicy::isRetiredCard(['key' => 'custom-chat', 'config' => ['openrouter_model' => 'openai/gpt-4']]));
        self::assertTrue(RetiredModelPolicy::isRetiredCard(['key' => 'other', 'attributes' => ['deprecated' => true]]));
        self::assertFalse(RetiredModelPolicy::isRetiredCard(['key' => 'current', 'config' => ['prompt' => 'gpt-4']]));
    }

    public function testVersionedCataloguesContainNoRetiredCards(): void
    {
        foreach (['base.json', 'import.json'] as $file) {
            $registry = json_decode(file_get_contents(dirname(__DIR__, 3) . '/config/registry/' . $file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($registry['directory'] as $service) {
                foreach ($service['models'] as $model) {
                    self::assertFalse(RetiredModelPolicy::isRetiredCard($model), $file . ':' . $model['key']);
                }
            }
        }
    }

    public function testHistoricalModelValueObjectsRemainReadable(): void
    {
        self::assertSame('sora-2', (new Model('sora-2'))->jsonSerialize());
    }
}
