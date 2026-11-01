<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateImageCommandHandler;
use Ai\Application\CommandHandlers\GenerateVideoCommandHandler;
use Ai\Application\Commands\GenerateImageCommand;
use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\Titler;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentFromMessageRequestHandler;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class LibrarySourceAuthorizationTest extends TestCase
{
    public function testImageHandlerRejectsColleaguePrivateSourceBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $repo = $this->repositoryReturning($source);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getAdapterLookupKey');
        $cdn->expects(self::never())->method('getUrl');

        $handler = new ImagesApi(
            $this->validator(),
            $dispatcher,
            $repo,
            $cdn,
            $this->accessControl(),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            $this->createStub(PresetRequestComposer::class),
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $colleague, [
                'model' => 'target-image',
                'source_image_id' => (string) $source->getId(),
            ])
        ));

        self::assertSame('source_image_id', $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    public function testImageHandlerRejectsColleaguePrivateListedReferenceBeforeFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $files = $this->createMock(FileService::class);
        $files->expects(self::never())->method('getFileContents');

        $handler = new ImagesApi(
            $this->validator(),
            $dispatcher,
            $this->repositoryReturning($source),
            $this->createStub(CdnInterface::class),
            $this->accessControl(),
            $files,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            $this->createStub(PresetRequestComposer::class),
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $colleague, [
                'model' => 'target-image',
                'source_image_ids' => [(string) $source->getId()],
                'source_image_targets' => ['media:model_image'],
            ])
        ));

        self::assertSame('source_image_ids', $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    public function testVideoHandlerRejectsColleaguePrivateVideoBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new VideoEntity(
            $workspace,
            $owner,
            new Model('source-video'),
            visibility: Visibility::PRIVATE,
        );

        $this->assertVideoBoundaryRejects(
            $source,
            'source_video_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoHandlerRejectsColleaguePrivateAudioBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = $this->composition($workspace, $owner);

        $this->assertVideoBoundaryRejects(
            $source,
            'source_audio_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoHandlerRejectsColleaguePrivateFrameBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-frame'),
            visibility: Visibility::PRIVATE,
        );

        $this->assertVideoBoundaryRejects(
            $source,
            'frame_library_item_ids',
            $workspace,
            $colleague
        );
    }

    public function testImageCommandRejectsPrivateSourceBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $repo = $this->repositoryReturning($source, expectNoAdd: true);
        $factory = $this->providerFactoryWithNoCalls();
        $billing = $this->billingWithNoCalls();

        $handler = new GenerateImageCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $repo,
            $billing,
            $this->inputsWithNoWrites(),
            new LibraryItemReadPolicy(),
        );

        $command = new GenerateImageCommand($workspace, $colleague, 'target-image');
        $command->param('source_image_id', (string) $source->getId());

        $this->expectException(LibraryItemNotFoundException::class);
        $handler->handle($command);
    }

    public function testImageCommandRejectsPrivateListedSourceBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $factory = $this->providerFactoryWithNoCalls();
        $handler = new GenerateImageCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $this->repositoryReturning($source, expectNoAdd: true),
            $this->billingWithNoCalls(),
            $this->inputsWithNoWrites(),
            new LibraryItemReadPolicy(),
        );

        $command = new GenerateImageCommand($workspace, $colleague, 'target-image');
        $command->param('source_image_ids', [(string) $source->getId()]);

        $this->expectException(LibraryItemNotFoundException::class);
        $handler->handle($command);
    }

    public function testVideoCommandRejectsPrivateVideoBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new VideoEntity(
            $workspace,
            $owner,
            new Model('source-video'),
            visibility: Visibility::PRIVATE,
        );

        $this->assertVideoCommandRejects(
            $source,
            'source_video_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoCommandRejectsPrivateAudioBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();

        $this->assertVideoCommandRejects(
            $this->composition($workspace, $owner),
            'source_audio_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoCommandRejectsPrivateFrameBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();

        $this->assertVideoCommandRejects(
            new ImageEntity(
                $workspace,
                $owner,
                new Model('source-frame'),
                visibility: Visibility::PRIVATE,
            ),
            'frame_library_item_ids',
            $workspace,
            $colleague
        );
    }

    public function testMessageTransformationRejectsColleaguePrivateConversationBeforeSideEffects(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $conversation = new ConversationEntity($workspace, $owner);
        $conversation->setVisibility(Visibility::PRIVATE);
        $parent = MessageEntity::userMessage(
            $conversation,
            new Content('Question'),
            $owner,
            new Model('chat-model'),
            new CreditCount(0)
        );
        $message = MessageEntity::assistantMessage(
            $conversation,
            new Content('Private answer'),
            $parent,
            new CreditCount(0),
            new Model('chat-model')
        );

        $documents = $this->createMock(LibraryItemRepositoryInterface::class);
        $documents->expects(self::never())->method('ofExternalId');
        $documents->expects(self::never())->method('add');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('find')->willReturn($message);
        $em->expects(self::never())->method('flush');

        $handler = new CreateEditorDocumentFromMessageRequestHandler(
            $this->validator(),
            $documents,
            $em,
            $this->accessControl(),
            new LibraryItemReadPolicy(),
            new EditorDocumentFormatter()
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $colleague, [
                'message_id' => (string) $message->getId(),
            ])
        ));

        self::assertSame('message_id', $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    public function testSelectedOutputIsResolvedOnlyInsideTheAuthorizedGeneration(): void
    {
        [$owner, , $workspace] = $this->sharedActors();
        $source = new ImageEntity($workspace, $owner, new Model('source-image'));
        for ($i = 0; $i < 2; $i++) {
            $file = new \File\Domain\Entities\ImageFileEntity(
                new Storage('external'), new ObjectKey("$i.png"), new Url("https://cdn.test/$i.png"),
                new Size(100), new \File\Domain\ValueObjects\Width(1), new \File\Domain\ValueObjects\Height(1),
                new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
            );
            $source->addOutputFile($file);
        }
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturn($source);
        $handler = new ImagesApi(
            $this->createStub(Validator::class), $this->createMock(Dispatcher::class), $repo,
            $cdn, $this->accessControl(), $this->createStub(FileService::class), new StreamFactory(),
            new UploadedFileFactory(), $this->createStub(PresetAccessControl::class), $this->createStub(PresetRequestComposer::class),
        );
        $method = new \ReflectionMethod($handler, 'resolveSourceImage');
        $method->setAccessible(true);
        $cmd = new GenerateImageCommand($workspace, $owner, 'test');
        $payload = (object) ['source_image_id' => (string) $source->getId(), 'source_image_file_id' => (string) $file->getId()];
        $method->invoke($handler, $cmd, $payload, $workspace, $owner);
        self::assertSame('https://cdn.test/1.png', $cmd->params['source_image_url']);
        $payload->source_image_file_id = (string) new \Shared\Domain\ValueObjects\Id();
        $this->expectException(NotFoundException::class);
        $method->invoke($handler, $cmd, $payload, $workspace, $owner);
    }

    private function assertVideoBoundaryRejects(
        AbstractLibraryItemEntity $source,
        string $field,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getAdapterLookupKey');
        $cdn->expects(self::never())->method('getUrl');

        $handler = new VideoApi(
            $this->validator(),
            $dispatcher,
            $this->repositoryReturning($source),
            $cdn,
            $this->accessControl(),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            $this->createStub(PresetRequestComposer::class),
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $user, [
                'model' => 'target-video',
                $field => (string) $source->getId(),
            ])
        ));

        self::assertSame($field, $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    private function assertVideoCommandRejects(
        AbstractLibraryItemEntity $source,
        string $field,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $factory = $this->providerFactoryWithNoCalls();
        $handler = new GenerateVideoCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $this->repositoryReturning($source, expectNoAdd: true),
            $this->billingWithNoCalls(),
            $this->inputsWithNoWrites(),
            new LibraryItemReadPolicy(),
        );

        $command = new GenerateVideoCommand($workspace, $user, 'target-video');
        $command->param($field, (string) $source->getId());

        try {
            $handler->handle($command);
            self::fail('A private source must be rejected by the command layer.');
        } catch (LibraryItemNotFoundException) {
            self::assertTrue(true);
        }
    }

    private function repositoryReturning(
        AbstractLibraryItemEntity $source,
        bool $expectNoAdd = false,
    ): LibraryItemRepositoryInterface&MockObject {
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(
                fn($id): bool => (string) $id === (string) $source->getId()
            ))
            ->willReturn($source);

        if ($expectNoAdd) {
            $repo->expects(self::never())->method('add');
        }

        return $repo;
    }

    private function providerFactoryWithNoCalls(): AiServiceFactoryInterface&MockObject
    {
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');

        return $factory;
    }

    /** Input media must not be stored for a request that is refused. */
    private function inputsWithNoWrites(): InputMediaStore
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        return new InputMediaStore($cdn, new ImageUploadHelper());
    }

    private function billingWithNoCalls(): BillingService&MockObject
    {
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('assertCanConsume');
        $billing->expects(self::never())->method('consume');

        return $billing;
    }

    private function validator(): Validator&MockObject
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return $validator;
    }

    private function accessControl(): LibraryItemAccessControl
    {
        return new LibraryItemAccessControl(
            $this->createStub(Dispatcher::class),
            new LibraryItemReadPolicy()
        );
    }

    private function request(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
    ): ServerRequest {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($payload);
    }

    /** @return array{UserEntity,UserEntity,WorkspaceEntity} */
    private function sharedActors(): array
    {
        $owner = $this->user('source-owner@example.test');
        $workspace = $owner->getCurrentWorkspace();
        $colleague = $this->user('source-colleague@example.test');
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        return [$owner, $colleague, $workspace];
    }

    private function composition(
        WorkspaceEntity $workspace,
        UserEntity $owner,
    ): CompositionEntity {
        return new CompositionEntity(
            $workspace,
            $owner,
            new Model('source-audio'),
            new Title('Private audio'),
            new CompositionDetails(),
            new FileEntity(
                new Storage('test'),
                new ObjectKey('private/source.mp3'),
                new Url('https://cdn.example.test/private/source.mp3'),
                new Size(10)
            ),
            visibility: Visibility::PRIVATE,
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Source'),
            new LastName('Tester')
        );
    }

    private function captureNotFound(callable $callback): NotFoundException
    {
        try {
            $callback();
            self::fail('A not-found response was expected.');
        } catch (NotFoundException $error) {
            return $error;
        }
    }
}
