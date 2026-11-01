<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\MeetingReportComposer;
use Ai\Application\Services\MeetingReportService;
use Ai\Application\Services\MeetingReportWriter;
use Ai\Application\Services\TranscriptionActionDocumentLookup;
use Ai\Application\Services\TranscriptionActionDocumentService;
use Ai\Application\Services\TranscriptionActionDocumentFactory;
use Ai\Application\Services\TranscriptionActionDocumentIdentity;
use Ai\Application\Services\TranscriptionActionDocumentWriter;
use Ai\Application\Services\TranscriptionActionPromptBuilder;
use Ai\Application\Services\TranscriptionAiGenerator;
use Ai\Application\Services\TranscriptionContentContextBuilder;
use Ai\Application\Services\TranscriptionGenerationPolicy;
use Ai\Application\Services\WorkspaceCreditRecorder;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Transcription;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Generator;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\RequestHandlers\Api\Library\ListMeetingTasksRequestHandler;
use Presentation\RequestHandlers\Api\Library\MeetingReportRequestHandler;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;
use Tests\Support\InMemoryWorkFolderTaskRepository;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The meeting's one shared report (lot 2, 29/10). */
final class MeetingReportTest extends TestCase
{
    private const REPORT = "## Budget\n\n* Speaker A présente le budget, Koffi valide. [00:04]\n    * Deux mille euros pour la musique.\n\n"
        . "<!-- speakers: {\"A\": {\"name\": \"Awa\", \"at\": \"00:04\"}, \"B\": {\"name\": \"Kofi\", \"at\": \"00:09\"}} -->\n"
        . "<!-- actions: {\"heading\": \"Actions à faire\", \"unassigned\": \"Non attribué\", \"items\": ["
        . "{\"title\": \"Envoyer le devis\", \"who\": \"Koffi\", \"due\": \"2026-11-07\", \"at\": \"00:09\", \"details\": [\"Avant vendredi\", \"\"]}, "
        . "{\"title\": \"Relire\", \"who\": null, \"due\": \"vendredi\", \"at\": \"\"}, "
        . "{\"title\": \"Appeler Maria\", \"who\": \"Ismaël\", \"due\": null, \"at\": \"00:11\", \"portia\": false}, {\"who\": \"Koffi\"}]} -->";

    public function testWrittenOnceThenRenamedWithoutBeingWrittenAgain(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $meeting = $this->meeting($workspace, $user);
        $handler = $this->handler($meeting, new InMemoryLibraryItemRepository(), completions: 1);

        $created = $handler->handle($this->request($workspace, $user, $meeting, 'POST'));
        $payload = json_decode((string) $created->getBody(), true);

        self::assertSame(200, $created->getStatusCode());
        self::assertStringNotContainsString('speakers:', $payload['markdown']);
        self::assertStringNotContainsString('actions:', $payload['markdown']);
        // The voice behind the name, a due date only when it is one, no action without a title.
        self::assertCount(3, $payload['actions']);
        // What Portia cannot do says so; an older report offers everything to her.
        self::assertTrue($payload['actions'][0]['portia']);
        self::assertFalse($payload['actions'][2]['portia']);
        self::assertSame('Actions à faire', $payload['actions_heading']);
        // Written at the end of the report, by person, those left to no one last.
        self::assertStringContainsString(
            "## Actions à faire\n### Koffi\n**Envoyer le devis** [00:09]\n- Avant vendredi\n### Ismaël\n**Appeler Maria** [00:11]\n### Non attribué\n**Relire**",
            preg_replace('/\n\s*/', "\n", str_replace(['\\[', '\\]'], ['[', ']'], (string) $payload['markdown']))
        );
        self::assertSame(['Envoyer le devis', 'B', '2026-11-07', '00:09'], [
            $payload['actions'][0]['title'],
            $payload['actions'][0]['voice'],
            $payload['actions'][0]['due'],
            $payload['actions'][0]['at'],
        ]);
        self::assertNull($payload['actions'][1]['voice']);
        self::assertNull($payload['actions'][1]['due']);
        self::assertNull($payload['actions'][2]['voice']);
        self::assertSame('Ismaël', $payload['actions'][2]['who']);
        self::assertStringContainsString('Speaker A présente', $payload['markdown']);
        // A point and its facts keep their two levels through the editor's format.
        self::assertStringContainsString("**Speaker A présente le budget, Koffi valide** [00:04]", (string) preg_replace('/\\\\([\[\]])/', '$1', $payload['markdown']));
        self::assertStringContainsString('- Deux mille euros pour la musique.', $payload['markdown']);
        // Only the voice nobody named gets a suggestion.
        self::assertSame(['A' => ['name' => 'Awa', 'at' => '00:04']], $meeting->getMeta('speaker_suggestions'));

        $meeting->addMeta('speakers', ['A' => 'Awa Diop', 'B' => 'Koffi Yao']);
        $read = $handler->handle($this->request($workspace, $user, $meeting, 'GET'));
        $payload = json_decode((string) $read->getBody(), true);

        self::assertSame(200, $read->getStatusCode());
        self::assertStringContainsString('Awa Diop présente le budget, Koffi Yao valide', $payload['markdown']);
        self::assertStringContainsString('### Koffi Yao', $payload['markdown']);
    }

    public function testALongMeetingIsNotedSliceBySliceThenAssembled(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $meeting = new TranscriptionEntity(
            $workspace,
            $user,
            new FileEntity(
                new Storage('local'),
                new ObjectKey('tests/audio.wav'),
                new Url('https://example.test/audio.wav'),
                new Size(128)
            ),
            new Title('Longue'),
            new Transcription('Bonjour. Merci.', 'fr', 900.0, [
                ['text' => 'DEBUT', 'start' => 0.0, 'end' => 6.0, 'speaker' => 'A'],
                ['text' => 'SUITE', 'start' => 700.0, 'end' => 706.0, 'speaker' => 'B'],
            ]),
            new Model('whisper-1')
        );
        $prompts = [];
        $models = [];
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion->expects(self::exactly(3))->method('generateCompletion')
            ->willReturnCallback(function (Model $model, array $params) use (&$prompts, &$models): Generator {
                $prompts[] = (string) ($params['prompt'] ?? '');
                $models[] = $model->value;

                return $this->completion(self::REPORT);
            });
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);
        $context = new TranscriptionContentContextBuilder();

        $result = (new MeetingReportComposer(
            new TranscriptionAiGenerator($factory),
            new TranscriptionActionPromptBuilder($context),
            $context,
            'strong-model',
        ))->compose($meeting, $workspace);

        self::assertStringContainsString('DEBUT', $prompts[0]);
        self::assertStringNotContainsString('SUITE', $prompts[0]);
        self::assertStringContainsString('SUITE', $prompts[1]);
        self::assertStringContainsString('Assemble them into one document', $prompts[2]);
        self::assertStringContainsString('Envoyer le devis', $prompts[2]);
        self::assertSame(self::REPORT, $result->text);
        // The notes keep the usual model, the assembly the one set for reports.
        self::assertNotSame('strong-model', $models[0]);
        self::assertSame('strong-model', $models[2]);
        // The three calls are paid together.
        self::assertSame(3.75, (float) $result->cost->value);
    }

    public function testAModelNotGrantedGivesWayToTheUsualOne(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getTotalCreditCount')->willReturn(new CreditCount(10));
        $workspace->method('isModelGranted')->willReturnCallback(
            static fn (Model $model): bool => $model->value === 'usual-model'
        );

        $model = (new TranscriptionGenerationPolicy('usual-model'))->modelFor($workspace, 'strong-model');

        self::assertSame('usual-model', $model->value);
    }

    public function testTheReportReadsALongMeetingWhole(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $words = str_repeat('mot ', 11000) . 'FINDELAREUNION';
        $meeting = new TranscriptionEntity(
            $workspace,
            $user,
            new FileEntity(
                new Storage('local'),
                new ObjectKey('tests/audio.wav'),
                new Url('https://example.test/audio.wav'),
                new Size(128)
            ),
            new Title('Longue'),
            new Transcription($words, 'fr', 12.0, [
                ['text' => str_repeat('mot ', 5500) . 'MILIEUDELAREUNION', 'start' => 0.0, 'end' => 6.0],
                ['text' => str_repeat('mot ', 5500), 'start' => 6.0, 'end' => 12.0],
                ['text' => 'FINDELAREUNION', 'start' => 12.0, 'end' => 13.0],
            ]),
            new Model('whisper-1')
        );
        $prompts = new TranscriptionActionPromptBuilder(new TranscriptionContentContextBuilder());

        $report = $prompts->build($meeting, TranscriptionWorkspaceAction::MEETING_REPORT);
        self::assertStringContainsString('MILIEUDELAREUNION', $report);
        self::assertStringContainsString('FINDELAREUNION', $report);

        // The other actions keep their limit.
        self::assertStringNotContainsString(
            'MILIEUDELAREUNION',
            $prompts->build($meeting, TranscriptionWorkspaceAction::SUMMARY)
        );
    }

    public function testWrittenAgainInTheLanguageOfTheMeeting(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $meeting = $this->meeting($workspace, $user);
        $prompt = '';
        $handler = $this->handler($meeting, new InMemoryLibraryItemRepository(), 2, $prompt);

        $handler->handle($this->request($workspace, $user, $meeting, 'POST'));
        self::assertStringEndsWith('never in the language of these instructions.', $prompt);
        self::assertStringContainsString('« Bonjour. Merci Koffi. »', $prompt);
        self::assertStringContainsString('Read the whole transcription', $prompt);

        $again = $handler->handle(
            $this->request($workspace, $user, $meeting, 'POST')->withParsedBody(['rewrite' => true])
        );
        self::assertSame(200, $again->getStatusCode());
    }

    public function testATaskInAFolderTheReaderCannotSeeOnlySaysItExists(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $meeting = $this->meeting($workspace, $user);
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Hidden', $user);
        $task = new WorkFolderTaskEntity($folder, 'Secret title', Fixtures::document($workspace, $user, 'Page'), $user);
        $task->setMetadata(['meeting_id' => (string) $meeting->getId(), 'meeting_action' => 'k1']);
        $other = new WorkFolderTaskEntity($folder, 'Elsewhere', Fixtures::document($workspace, $user, 'Page'), $user);
        $tasks = new InMemoryWorkFolderTaskRepository();
        $tasks->add($task)->add($other);

        $repo = new InMemoryLibraryItemRepository();
        $repo->add($meeting);
        $hidden = new class extends WorkFolderAccessControl {
            public function isGranted(Permission $permission, UserEntity $user, WorkspaceEntity|WorkFolderEntity $subject): bool
            {
                return false;
            }
        };
        $handler = new ListMeetingTasksRequestHandler(
            new LibraryItemAccessControl($this->createMock(Dispatcher::class)),
            new MeetingReportService(
                $repo,
                new EditorDocumentFormatter(),
                $this->createMock(EntityManagerInterface::class)
            ),
            $tasks,
            $hidden,
        );

        $body = (string) $handler->handle($this->request($workspace, $user, $meeting, 'GET'))->getBody();
        $payload = json_decode($body, true);

        self::assertStringNotContainsString('Secret title', $body);
        self::assertCount(1, $payload['data']);
        self::assertSame('k1', $payload['data'][0]['action']);
        self::assertFalse($payload['data'][0]['readable']);
        self::assertNull($payload['data'][0]['document_id']);
        self::assertSame([(string) $user->getId()], $payload['seeing']);
    }

    public function testTheFollowUpEmailStartsFromTheReport(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $meeting = $this->meeting($workspace, $user);
        $repo = new InMemoryLibraryItemRepository();
        $prompt = '';
        $this->handler($meeting, $repo, 1, $prompt)->handle($this->request($workspace, $user, $meeting, 'POST'));

        $formatter = new EditorDocumentFormatter();
        $prompts = new TranscriptionActionPromptBuilder(new TranscriptionContentContextBuilder());
        $em = $this->createMock(EntityManagerInterface::class);
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion->method('generateCompletion')
            ->willReturnCallback(function (Model $model, array $params) use (&$prompt): Generator {
                $prompt = (string) ($params['prompt'] ?? '');

                return $this->completion('Objet : suivi');
            });
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);
        $identity = new TranscriptionActionDocumentIdentity();
        $writer = new TranscriptionActionDocumentWriter(
            $repo,
            $em,
            new WorkspaceCreditRecorder($this->createMock(EventDispatcherInterface::class))
        );
        $service = new TranscriptionActionDocumentService(
            new LibraryItemReadPolicy(),
            new TranscriptionActionDocumentLookup($repo, $em, $formatter, $identity),
            new TranscriptionAiGenerator($factory),
            $prompts,
            new TranscriptionActionDocumentFactory($formatter, $identity, $prompts),
            $writer,
            new MeetingReportService($repo, $formatter, $em),
        );

        $service->createOrFind($meeting, TranscriptionWorkspaceAction::FOLLOW_UP_EMAIL, $workspace, $user);
        self::assertStringContainsString('Envoyer le devis', $prompt);
        self::assertStringContainsString('in the language of the meeting', $prompt);
        self::assertStringNotContainsString('Réponds en français', $prompt);

        $service->createOrFind($meeting, TranscriptionWorkspaceAction::ACTION_ITEMS, $workspace, $user);
        self::assertStringContainsString('[00:06] Koffi: Merci Koffi.', $prompt);
    }

    public function testEveryAccessDecisionOnTheReportIsTheMeetingsOne(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $writer = new UserEntity(new Email('writer@example.test'), new FirstName('Wri'), new LastName('Ter'));
        $workspace->addUser($writer);
        $meeting = $this->meeting($workspace, $owner);
        $report = Fixtures::document($workspace, $writer, 'Report');

        $items = $this->createMock(LibraryItemRepositoryInterface::class);
        $items->method('ofId')->willReturn($meeting);
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class);
        $grants->method('ofResource')->willReturn([]);
        $grants->method('ofWorkspace')->willReturn([]);
        $access = new AccessDecisionService($grants, new AccessResourceDescriptorFactory(), items: $items);

        self::assertFalse($access->isGranted(AccessCapability::EDIT, $owner, $report));

        $report->addMeta(MeetingReportService::META, (string) $meeting->getId());
        self::assertSame(AccessRole::OWNER, $access->decide($owner, $report)->role);
    }

    private function handler(
        TranscriptionEntity $meeting,
        InMemoryLibraryItemRepository $repo,
        int $completions,
        string &$prompt = '',
    ): MeetingReportRequestHandler {
        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion->expects(self::exactly($completions))->method('generateCompletion')
            ->willReturnCallback(function (Model $model, array $params) use (&$prompt): Generator {
                $prompt = (string) ($params['prompt'] ?? '');

                return $this->completion(self::REPORT);
            });
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $formatter = new EditorDocumentFormatter();
        $identity = new TranscriptionActionDocumentIdentity();
        $prompts = new TranscriptionActionPromptBuilder(new TranscriptionContentContextBuilder());
        $em = $this->createMock(EntityManagerInterface::class);

        $repo->add($meeting);
        $reports = new MeetingReportService($repo, $formatter, $em);

        return new MeetingReportRequestHandler(
            new LibraryItemAccessControl($this->createMock(Dispatcher::class)),
            $reports,
            new MeetingReportWriter(
                $reports,
                new MeetingReportComposer(
                    new TranscriptionAiGenerator($factory),
                    $prompts,
                    new TranscriptionContentContextBuilder()
                ),
                new TranscriptionActionDocumentFactory($formatter, $identity, $prompts),
                new TranscriptionActionDocumentWriter(
                    $repo,
                    $em,
                    new WorkspaceCreditRecorder($this->createMock(EventDispatcherInterface::class))
                ),
            ),
        );
    }

    private function meeting(WorkspaceEntity $workspace, UserEntity $user): TranscriptionEntity
    {
        $meeting = new TranscriptionEntity(
            $workspace,
            $user,
            new FileEntity(
                new Storage('local'),
                new ObjectKey('tests/audio.wav'),
                new Url('https://example.test/audio.wav'),
                new Size(128)
            ),
            new Title('Budget'),
            new Transcription('Bonjour. Merci Koffi.', 'fr', 12.0, [
                ['text' => 'Bonjour.', 'start' => 0.0, 'end' => 6.0, 'speaker' => 'A'],
                ['text' => 'Merci Koffi.', 'start' => 6.0, 'end' => 12.0, 'speaker' => 'B'],
            ]),
            new Model('whisper-1')
        );
        $meeting->addMeta('speakers', ['B' => 'Koffi']);

        return $meeting;
    }

    private function request(WorkspaceEntity $workspace, UserEntity $user, TranscriptionEntity $meeting, string $method): ServerRequest
    {
        return (new ServerRequest(method: $method))
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $meeting->getId());
    }

    /** @return Generator<int,TextDeltaPart,null,CreditCount> */
    private function completion(string $text): Generator
    {
        yield new TextDeltaPart($text);

        return new CreditCount(1.25);
    }
}
