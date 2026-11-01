<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\GenerateImage;
use Ai\Infrastructure\Services\Tools\ImageToolModelCatalog;
use Ai\Infrastructure\Services\Tools\Media\ConversationMediaCatalogue;
use ArrayIterator;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class GenerateImageToolTest extends TestCase
{
    public function testGeneratedImageOutputFileIsAttachedToToolResponse(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('isModelGranted')->willReturn(true);
        $user = $this->createMock(UserEntity::class);
        $conversation = $this->createMock(ConversationEntity::class);
        $file = $this->createImageFile();
        $image = new ImageEntity($workspace, $user, new Model('openai/gpt-image-2'));
        $image->setOutputFile($file);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(
                static fn($cmd): bool => $cmd instanceof GenerateImageCommand
                    && $cmd->model->value === 'openai/gpt-image-2'
                    && ($cmd->params['prompt'] ?? null) === 'A generated test image'
            ))
            ->willReturn($image);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->method('list')
            ->with(ImageServiceInterface::class)
            ->willReturn(new ArrayIterator([
                new class implements ImageServiceInterface {
                    public function supportsModel(Model $model): bool
                    {
                        return $model->value === 'openai/gpt-image-2';
                    }

                    public function getSupportedModels(): \Traversable
                    {
                        yield new Model('openai/gpt-image-2');
                    }

                    public function generateImage(
                        WorkspaceEntity $workspace,
                        UserEntity $user,
                        Model $model,
                        ?array $params = null
                    ): ImageEntity {
                        throw new \LogicException('This fake service is only used for model discovery.');
                    }
                },
            ]));

        $tool = new GenerateImage(
            $dispatcher,
            new ImageToolModelCatalog($factory),
            new ConversationMediaCatalogue(),
            $this->createStub(FileService::class),
            new StreamFactory(),
            $this->createStub(ModelRegistry::class),
            true,
        );

        $response = $tool->call(
            $conversation,
            $workspace,
            $user,
            params: [
                'prompt' => 'A generated test image',
                'model' => 'openai/gpt-image-2',
            ]
        );

        self::assertSame($image, $response->item);
        self::assertSame($file, $response->file);
        self::assertStringContainsString('shown in the conversation', $response->content);
    }

    public function testItFallsBackToAnAccessibleImageModel(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('isModelGranted')->willReturn(true);
        $user = $this->createMock(UserEntity::class);
        $conversation = $this->createMock(ConversationEntity::class);
        $image = new ImageEntity($workspace, $user, new Model('provider/allowed'));
        $image->setOutputFile($this->createImageFile());

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(
                static fn($cmd): bool => $cmd instanceof GenerateImageCommand
                    && $cmd->model->value === 'provider/allowed'
            ))
            ->willReturn($image);

        $factory = $this->imageFactory(['provider/blocked', 'provider/allowed']);
        $access = $this->createMock(WorkspaceModelAccessService::class);
        $access->method('isAccessible')
            ->willReturnCallback(
                static fn($currentWorkspace, $model, $type): bool => $currentWorkspace === $workspace
                    && $model === 'provider/allowed'
                    && $type === 'image'
            );

        $tool = new GenerateImage(
            $dispatcher,
            new ImageToolModelCatalog($factory, $access),
            new ConversationMediaCatalogue(),
            $this->createStub(FileService::class),
            new StreamFactory(),
            $this->createStub(ModelRegistry::class),
            true,
        );
        $response = $tool->call(
            $conversation,
            $workspace,
            $user,
            params: [
                'prompt' => 'Use an accessible model',
                'model' => 'provider/blocked',
            ],
        );

        // The swap is not silent: the model is told, so the user can be told
        // what they were billed for.
        $result = json_decode($response->content, true);
        self::assertTrue($result['model_substituted'] ?? false);
        self::assertStringContainsString('provider/allowed', $result['message']);
    }

    private function imageFactory(array $models): AiServiceFactoryInterface
    {
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('list')
            ->with(ImageServiceInterface::class)
            ->willReturn(new ArrayIterator([
                new class ($models) implements ImageServiceInterface {
                    public function __construct(private array $models)
                    {
                    }

                    public function supportsModel(Model $model): bool
                    {
                        return in_array($model->value, $this->models, true);
                    }

                    public function getSupportedModels(): \Traversable
                    {
                        foreach ($this->models as $model) {
                            yield new Model($model);
                        }
                    }

                    public function generateImage(
                        WorkspaceEntity $workspace,
                        UserEntity $user,
                        Model $model,
                        ?array $params = null
                    ): ImageEntity {
                        throw new \LogicException('Only used for model discovery.');
                    }
                },
            ]));

        return $factory;
    }

    private function createImageFile(): ImageFileEntity
    {
        return new ImageFileEntity(
            new Storage('external'),
            new ObjectKey('images/test.png'),
            new Url('https://example.com/images/test.png'),
            new Size(1024),
            new Width(1024),
            new Height(768),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj')
        );
    }
}
