<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Application\CommandHandlers\GenerateImageCommandHandler;
use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Application\Services\Titler;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Image\ImageServiceInterface;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Tests\Support\Fixtures;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * The image is generated and billed at the provider before it is named. When
 * the titler was unreachable the exception escaped past the line that saves
 * the entity, so the user was charged for an image that was never persisted
 * and got a 500 instead.
 */
final class ImageSurvivesTitleFailureTest extends TestCase
{
    public function testAnUnreachableTitlerDoesNotCostTheImage(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = new ImageEntity($workspace, $user, new Model('test-image-model'));

        $saved = [];
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('add')->willReturnCallback(
            function (object $entity) use (&$saved, &$repository) {
                $saved[] = $entity;

                // add() is fluent on this repository.
                return $repository;
            },
        );

        $cmd = new GenerateImageCommand($workspace, $user, 'test-image-model');
        $cmd->param('prompt', 'a red bicycle');

        $returned = $this->handler($image, $repository)->handle($cmd);

        // The image reaches the library despite the failure.
        self::assertSame([$image], $saved);
        self::assertSame($image, $returned);

        // Untitled rather than lost; nothing was charged for the missing title.
        self::assertNull($returned->getTitle()->value);
        self::assertSame(0.0, (float) $returned->getCost()->value);
    }

    public function testAnExplicitTitleStillNeverCallsTheTitler(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $image = new ImageEntity($workspace, $user, new Model('test-image-model'));

        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::once())->method('add');

        $cmd = new GenerateImageCommand($workspace, $user, 'test-image-model');
        $cmd->param('prompt', 'a red bicycle');
        $cmd->title = new Title('Chosen by the user');

        $returned = $this->handler($image, $repository)->handle($cmd);

        self::assertSame('Chosen by the user', (string) $returned->getTitle()->value);
    }

    private function handler(
        ImageEntity $image,
        LibraryItemRepositoryInterface $repository,
    ): GenerateImageCommandHandler {
        $images = $this->createMock(ImageServiceInterface::class);
        $images->method('generateImage')->willReturn($image);

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($images);

        $titler = $this->unreachableTitler();

        return new GenerateImageCommandHandler(
            $titler,
            $factory,
            $this->createMock(WorkspaceRepositoryInterface::class),
            $this->createMock(UserRepositoryInterface::class),
            $repository,
            $this->createMock(BillingService::class),
            new InputMediaStore($this->createMock(CdnInterface::class), new ImageUploadHelper()),
            new LibraryItemReadPolicy(),
            new OptionalTitleGenerator($titler),
        );
    }

    /** Reproduces what the developer's machine returned: no route to the host. */
    private function unreachableTitler(): Titler
    {
        $titler = $this->createMock(TextCompletionServiceInterface::class);
        $titler->method('complete')->willThrowException(
            new RuntimeException(
                'Failed to connect to openrouter.ai port 443 after 212 ms',
            ),
        );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($titler);

        return new Titler($factory);
    }
}
