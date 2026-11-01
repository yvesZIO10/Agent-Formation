<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Presentation\Validation\ValidationException;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\EventStream\Streamer;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Ai\MessageApi;
use Presentation\Services\BrainstormFeatureGate;
use Presentation\Services\ChatFeatureGate;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

final class MessageApiContractTest extends TestCase
{
    public function testPrivateConversationReturnsNotFoundBeforeGenerationDispatch(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $colleague = new UserEntity(
            new Email('message-api-colleague@example.test'),
            new FirstName('Message'),
            new LastName('Colleague')
        );
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        $conversation = Fixtures::conversation($workspace, $owner);
        $conversation->setVisibility(Visibility::PRIVATE);

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        try {
            $this->api($validator, $dispatcher, $conversation)->handle(
                $this->request(
                    $workspace,
                    $colleague,
                    (string) $conversation->getId()
                )->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Read private data',
                ])
            );
            self::fail('A private conversation must not reach generation.');
        } catch (NotFoundException $error) {
            self::assertSame('cid', $error->param);
            self::assertSame('resource_not_found', $error->errorCode);
        }
    }

    public function testAdminOutsideWorkspaceCannotDispatchKnownConversation(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $admin = new UserEntity(
            new Email('message-api-admin@example.test'),
            new FirstName('Message'),
            new LastName('Admin'),
        );
        $admin->setRole(Role::ADMIN);
        $conversation = Fixtures::conversation($workspace, $owner);
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(NotFoundException::class);
        $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request(
                $workspace,
                $admin,
                (string) $conversation->getId(),
            )->withParsedBody((object) [
                'model' => 'test-chat-model',
                'content' => 'Known cross-tenant UUID',
            ]),
        );
    }

    public function testExistingBrainstormCannotBypassDisabledFeatureGate(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableBrainstorm($workspace);
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->addMeta('brainstorm_module', 'imagine');
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $this->expectException(NotFoundException::class);
        $this->api(
            $validator,
            $dispatcher,
            $conversation,
            brainstormPlatformEnabled: false,
        )->handle(
            $this->request(
                $workspace,
                $user,
                (string) $conversation->getId(),
            )->withParsedBody((object) [
                'model' => 'test-chat-model',
                'content' => 'Continue the disabled brainstorm',
            ]),
        );
    }

    public function testExistingBrainstormWorksWithEveryExplicitGrant(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->enableBrainstorm($workspace);
        $conversation = Fixtures::conversation($workspace, $user);
        $conversation->addMeta('brainstorm_module', 'imagine');
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->dispatcher(
            static function (GenerateMessageCommand $command): void {
                self::assertSame(
                    'Continue',
                    $command->prompt?->value,
                );
            },
        );

        $response = $this->api(
            $validator,
            $dispatcher,
            $conversation,
        )->handle(
            $this->request(
                $workspace,
                $user,
                (string) $conversation->getId(),
            )->withParsedBody((object) [
                'model' => 'test-chat-model',
                'content' => 'Continue',
            ]),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testMessageApiPayloadDoesNotExposeRemovedRuntimeFields(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);

        $validator = $this->createMock(Validator::class);
        $validator
            ->expects(self::once())
            ->method('validateRequest')
            ->with(
                self::anything(),
                self::callback(function (array $rules): bool {
                    self::assertArrayHasKey('work_folder_id', $rules);
                    self::assertArrayNotHasKey('assistant' . '_skill_ids', $rules);
                    self::assertArrayNotHasKey('assistant' . '_runtime', $rules);

                    return true;
                })
            );

        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd) use ($conversation): void {
            self::assertFalse(property_exists($cmd, 'assistantSkillIds'));
            self::assertFalse(property_exists($cmd, 'assistantRuntime'));
            $conversationId = $cmd->conversation instanceof \Ai\Domain\Entities\ConversationEntity
                ? (string) $cmd->conversation->getId()
                : (string) $cmd->conversation;
            self::assertSame((string) $conversation->getId(), $conversationId);
            self::assertSame('Hello', $cmd->prompt?->value);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
            ->withParsedBody((object) [
                'model' => 'test-chat-model',
                'content' => 'Hello',
                'assistant' . '_skill_ids' => ['019e83d8-bd16-7058-9b6b-127134288b4e'],
            ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
    }

    public function testALibraryImageChosenInTheChatArrivesAsAnAttachedFile(): void
    {
        // Une image de la Bibliothèque jointe au chat suit le chemin d'une pièce jointe :
        // le modèle la voit, un Agent lancé la reçoit. Même accès que les Studios.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $image = new \Ai\Domain\Entities\ImageEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('flux'));
        $image->setTitle(new \Ai\Domain\ValueObjects\Title('Robe wax'));
        (new \ReflectionProperty(\Ai\Domain\Entities\ImageEntity::class, 'outputFile'))->setValue($image, $this->createMock(\File\Domain\Entities\ImageFileEntity::class));
        [, $elsewhere] = Fixtures::userAndWorkspace();
        $foreign = new \Ai\Domain\Entities\ImageEntity($elsewhere, $user, new \Ai\Domain\ValueObjects\Model('flux'));
        (new \ReflectionProperty(\Ai\Domain\Entities\ImageEntity::class, 'outputFile'))->setValue($foreign, $this->createMock(\File\Domain\Entities\ImageFileEntity::class));
        $repository = new InMemoryLibraryItemRepository();
        foreach ([$conversation, $image, $foreign] as $item) { $repository->add($item); }
        $files = $this->createMock(\File\Infrastructure\FileService::class);
        $files->method('getFileContents')->willReturn("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x02\x00\x00\x00\x90wS\xde");
        $api = fn (Dispatcher $dispatcher) => new MessageApi($this->createMock(AssistantAccessControl::class), $this->createMock(Validator::class), $dispatcher,
            $this->createMock(Streamer::class), $repository, new BrainstormFeatureGate(new ChatFeatureGate(true), true), null,
            $this->createMock(\Presentation\AccessControls\LibraryItemAccessControl::class), null, null, null, $files);
        $body = fn (string $id) => $this->request($workspace, $user, (string) $conversation->getId())
            ->withParsedBody((object) ['model' => 'test-chat-model', 'content' => 'Mets cette robe au mannequin', 'library_item_ids' => [$id]]);

        $api($this->dispatcher(function (GenerateMessageCommand $cmd): void {
            self::assertCount(1, $cmd->files);
            self::assertSame(['Robe wax.png', 'image/png'], [$cmd->files[0]->getClientFilename(), $cmd->files[0]->getClientMediaType()]);
        }))->handle($body((string) $image->getId()));

        try { $api($this->createMock(Dispatcher::class))->handle($body((string) $foreign->getId())); self::fail(); }
        catch (\Presentation\Validation\ValidationException) { self::assertTrue(true); }
    }

    public function testALibraryVideoGoesToTheAgentByIdAndNotToTheChatFiles(): void
    {
        // Le chat n'accepte pas de vidéo en pièce jointe, et son modèle ne la lirait pas :
        // elle part, par identifiant, vers les sources d'un Agent.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $clip = new \Ai\Domain\Entities\VideoEntity($workspace, $user, new \Ai\Domain\ValueObjects\Model('kling'));
        (new \ReflectionProperty(\Ai\Domain\Entities\VideoEntity::class, 'outputFile'))->setValue($clip, $this->createMock(\File\Domain\Entities\FileEntity::class));
        $repository = new InMemoryLibraryItemRepository();
        foreach ([$conversation, $clip] as $item) { $repository->add($item); }
        $api = new MessageApi($this->createMock(AssistantAccessControl::class), $this->createMock(Validator::class),
            $this->dispatcher(function (GenerateMessageCommand $cmd) use ($clip): void {
                self::assertSame([], $cmd->files);
                self::assertSame([(string) $clip->getId()], $cmd->librarySources);
            }),
            $this->createMock(Streamer::class), $repository, new BrainstormFeatureGate(new ChatFeatureGate(true), true), null,
            $this->createMock(\Presentation\AccessControls\LibraryItemAccessControl::class), null, null, null, $this->createMock(\File\Infrastructure\FileService::class));
        $api->handle($this->request($workspace, $user, (string) $conversation->getId())
            ->withParsedBody((object) ['model' => 'test-chat-model', 'content' => 'Ajoute ce plan au film', 'library_item_ids' => [(string) $clip->getId()]]));
    }

    public function testTheStudioModeOfTheChatRidesOnTheMessageAsACleanBrief(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd): void {
            self::assertSame(['kind' => 'image', 'model' => 'fal-ai/nano-banana-pro', 'params' => ['aspect_ratio' => '9:16'], 'style' => '#wax'], $cmd->studio);
        });
        $this->api($this->createMock(Validator::class), $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())->withParsedBody((object) ['model' => 'test-chat-model', 'content' => 'Une robe wax',
                'studio' => json_encode(['kind' => 'image', 'model' => 'fal-ai/nano-banana-pro', 'params' => ['aspect_ratio' => '9:16', 'images' => ['x']], 'style' => '#wax'])]));
    }

    public function testMessageApiKeepsWorkFolderIdInCommand(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $folderId = '019e83d8-bd16-7058-9b6b-127134288b4e';

        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd) use ($folderId): void {
            self::assertSame($folderId, (string) $cmd->workFolderId);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Hello',
                    'work_folder_id' => $folderId,
                ])
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testReasoningFalseRemainsDisabled(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd): void {
            self::assertFalse($cmd->reasoning);
            self::assertNotEmpty($cmd->idempotencyKey);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Hello',
                    'reasoning' => false,
                ])
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(\Ramsey\Uuid\Uuid::isValid(
            $response->getHeaderLine('Idempotency-Key')
        ));
    }

    public function testReasoningTrueFromMultipartFormDataIsNormalized(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->dispatcher(function (GenerateMessageCommand $cmd): void {
            self::assertTrue($cmd->reasoning);
        });

        $response = $this->api($validator, $dispatcher, $conversation)->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) [
                    'model' => 'test-chat-model',
                    'content' => 'Hello',
                    'reasoning' => 'true',
                ])
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testARejectedUploadIsRefusedBeforeTheStreamOpens(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $executable = new UploadedFile(
            (new StreamFactory())->createStream("MZ\0\0\0"),
            5,
            UPLOAD_ERR_OK,
            'payload.exe',
            'application/octet-stream',
        );

        try {
            $this->api($validator, $dispatcher, $conversation, uploadPolicy: new UploadPolicy())->handle(
                $this->request($workspace, $user, (string) $conversation->getId())
                    ->withParsedBody((object) ['model' => 'test-chat-model', 'content' => 'What is this?'])
                    ->withUploadedFiles(['files' => [$executable]])
            );
            self::fail('A disallowed upload must be refused before generation starts.');
        } catch (ValidationException $error) {
            // A field-level 400 the composer can show; before, this surfaced
            // inside the event stream as "generation failed, retry".
            self::assertSame('files', $error->getParam());
        }
    }

    public function testADisabledChatFeatureRefusesTheApiBeforeGeneration(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $validator = $this->createMock(Validator::class);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        // The chat view redirected when the feature was off; the API kept
        // generating and billing.
        $this->expectException(NotFoundException::class);
        $this->api($validator, $dispatcher, $conversation, chat: new ChatFeatureGate(false))->handle(
            $this->request($workspace, $user, (string) $conversation->getId())
                ->withParsedBody((object) ['model' => 'test-chat-model', 'content' => 'Hello'])
        );
    }

    private function api(
        Validator $validator,
        Dispatcher $dispatcher,
        \Ai\Domain\Entities\ConversationEntity $conversation,
        bool $brainstormPlatformEnabled = true,
        ?UploadPolicy $uploadPolicy = null,
        ?ChatFeatureGate $chat = null,
    ): MessageApi {
        $repository = new InMemoryLibraryItemRepository();
        $repository->add($conversation);

        return new MessageApi(
            $this->createMock(AssistantAccessControl::class),
            $validator,
            $dispatcher,
            $this->createMock(Streamer::class),
            $repository,
            new BrainstormFeatureGate(
                new ChatFeatureGate(true),
                $brainstormPlatformEnabled,
            ),
            null,
            null,
            $uploadPolicy,
            $chat,
        );
    }

    private function enableBrainstorm(WorkspaceEntity $workspace): void
    {
        $plan = new PlanEntity(
            new Title('Message API Brainstorm'),
            new Price(0),
            BillingCycle::MONTHLY,
        );
        $plan->setConfig(new PlanConfig([
            'chat' => ['is_enabled' => true],
            'tools' => ['brainstorm' => true],
        ]));
        $workspace->subscribe(new SubscriptionEntity(
            $workspace,
            $plan->getSnapshot(),
        ));
    }

    private function request($workspace, $user, string $conversationId): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(\Workspace\Domain\Entities\WorkspaceEntity::class, $workspace)
            ->withAttribute(\User\Domain\Entities\UserEntity::class, $user)
            ->withAttribute('cid', $conversationId);
    }

    private function dispatcher(callable $assertCommand): Dispatcher
    {
        $dispatcher = $this
            ->getMockBuilder(Dispatcher::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['dispatch'])
            ->getMock();

        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(function (GenerateMessageCommand $cmd) use ($assertCommand): bool {
                $assertCommand($cmd);

                return true;
            }))
            ->willReturn($this->emptyGenerator());

        return $dispatcher;
    }

    private function emptyGenerator(): \Generator
    {
        if (false) {
            yield null;
        }
    }
}
