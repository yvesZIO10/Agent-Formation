<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\{AccessDecisionService, AccessResourceDescriptorFactory};
use AgentWork\Application\{ConnectionGrants, MissionAccess, MissionMedia, MissionMembership};
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\{Model, State};
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Services\{BillingService, ByokCreditEligibility, UsageWindowService};
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Une vidéo lancée par un Agent est payée une seule fois, par son travail :
 * estimée selon sa durée dans le plafond, jamais réservée ni débitée sur l'espace.
 */
final class MissionMediaTest extends TestCase
{
    public function testAnAgentVideoIsHeldInTheWorkBudgetAndNeverChargedToTheWorkspace(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 100], null, 'running');

        $em = $this->createMock(EntityManagerInterface::class);
        $take = null;
        $em->method('find')->willReturnCallback(function ($class) use ($user, $workspace, &$take) { return match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, AbstractLibraryItemEntity::class => $take, default => null }; });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'kling', 'type' => 'video', 'enabled' => true, 'multiplier' => 8, 'rates' => [['key' => 'kling', 'unit' => 'seconds']],
                'config' => ['params' => [['key' => 'duration', 'options' => [['value' => '5'], ['value' => '10']]], ['key' => 'frames']]]],
            ['key' => 'off', 'type' => 'video', 'enabled' => false, 'rates' => [['key' => 'off', 'unit' => 'seconds']]],
        ]]]);
        $byok = $this->createMock(ByokCreditEligibility::class); $byok->method('willDeductCredits')->willReturn(true);
        $billing = new BillingService($this->createMock(UsageWindowService::class), $byok, $this->createMock(EventDispatcherInterface::class));

        $dispatched = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (GenerateVideoCommand $cmd) use (&$dispatched, &$take, $billing, $workspace, $user) {
            $dispatched = $cmd;
            // Ce que ferait le service fal : réserver son estimation sur l'espace.
            $billing->reserve($workspace, new CreditCount(500), $cmd->model);
            $take = new VideoEntity($workspace, $user, $cmd->model);
            $take->setState(State::QUEUED);
            return $take;
        });

        $fal = $this->createMock(QueueItemSynchronizer::class);
        $fal->method('sync')->willReturnArgument(0);
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['kling' => 10]), $dispatcher, $billing, $em, $this->createMock(FileService::class), $store, $fal,
            $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class));
        $ask = ['model' => 'kling', 'prompt' => 'Une tasse de café fumante', 'params' => ['duration' => '10', 'frames' => 'x']];

        // Le coût demandé suit la durée : 10 s à 10 crédits la seconde.
        self::assertEqualsWithDelta(100.0, $media->estimate($mission, MissionMedia::VIDEO, $ask), 0.0001);

        $result = $media->execute($mission, MissionMedia::VIDEO, $ask);
        $output = json_decode($result['output'], true);
        self::assertSame(['queued', 100.0], [$output['status'], $result['credits']]);
        self::assertSame(['duration' => '10', 'prompt' => 'Une tasse de café fumante'], $dispatched->params, 'les entrées réservées ne passent pas par les réglages');
        // Rien n'a été réservé sur l'espace pendant l'envoi.
        self::assertEqualsWithDelta(0.0, (float) $workspace->getAllocatedCreditCount()->value, 0.0001);
        // Hors de cet envoi, la facturation de l'espace reprend comme avant.
        $billing->reserve($workspace, new CreditCount(50));
        self::assertEqualsWithDelta(50.0, (float) $workspace->getAllocatedCreditCount()->value, 0.0001);

        // La liste ne montre que les modèles actifs, sans les entrées réservées.
        $list = json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'video'])['output'], true)['models'];
        self::assertSame(['kling'], array_column($list, 'model'));
        self::assertCount(1, $list[0]['params']);
        self::assertStringStartsWith('duration', $list[0]['params'][0]);

        // Le veilleur : tant que fal n'a pas fini, rien ne bouge et le travail attend.
        $operation = $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op', ['name' => 'generate_video', 'result' => $result], $mission['id'], 'done');
        $mission = $store->get($mission['id']); $mission['payload']['tool_committed_credits'] = 100.0; $store->save($mission);
        $media->watch($mission);
        self::assertTrue($media->waiting($mission));
        self::assertSame([], $store->list('command', $mission['workspace_id'], $mission['id']));

        // fal a fini : 8 s facturées 80. La facture et l'engagé suivent le réel, et l'Agent est prévenu.
        $take->setState(State::COMPLETED); $take->addCost(new CreditCount(80));
        $operation = $store->get($operation['id']); $operation['payload']['take_checked_at'] = 0; $store->save($operation);
        $media->watch($mission);
        self::assertFalse($media->waiting($mission));
        self::assertEquals(80, $store->get($operation['id'])['payload']['result']['credits']);
        self::assertEquals(80, $store->get($mission['id'])['payload']['tool_committed_credits']);
        $message = $store->list('command', $mission['workspace_id'], $mission['id'])[0]['payload']['text'];
        self::assertStringContainsString((string) $take->getId() . ' (video) : prête, 80 crédits', $message);
        // L'Agent voit aussi ce que coûte sa propre réflexion, et ce qui reste.
        $mission = $store->get($mission['id']); $mission['payload']['current_provider_credits'] = 12.5; $store->save($mission);
        self::assertSame(['cap' => 100.0, 'reasoning' => 12.5, 'generations' => 80.0, 'left' => 7.5], $media->budget($mission));
        self::assertStringContainsString('il reste', $message);

        // La prise revenue se remet comme livrable : l'élément de la Bibliothèque, sans copie.
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class);
        $file->method('getExtension')->willReturn('mp4');
        $file->method('getUrl')->willReturn(new \File\Domain\ValueObjects\Url('https://cdn.example.test/cafe.mp4'));
        $file->method('getSize')->willReturn(new \File\Domain\ValueObjects\Size(2048));
        $output = new \ReflectionProperty(VideoEntity::class, 'outputFile'); $output->setValue($take, $file);
        // A working card kept out of the Library joins it once delivered (02/10).
        $take->addMeta(MissionMedia::WORKING_CARD, true);
        $artifact = $media->deposit($mission, (string) $take->getId(), 'Plan 1 — tasse.mov');
        self::assertNull($take->getMeta(MissionMedia::WORKING_CARD));
        self::assertSame(['Plan 1 — tasse.mp4', 'video', 'https://cdn.example.test/cafe.mp4'],
            [$artifact['payload']['path'], $artifact['payload']['kind'], $artifact['payload']['url']]);
        self::assertSame(['mp4', 1, $artifact['id']],
            [$artifact['payload']['format'], $artifact['payload']['version'], $artifact['payload']['lineage_id']]);
        // Une prise d'un autre travail ne se remet pas.
        $take->addMeta('agent_mission_id', 'another');
        try { $media->deposit($mission, (string) $take->getId(), 'x.mp4'); self::fail(); }
        catch (MissionException $error) { self::assertSame('deliverable_take_unavailable', $error->reason); }

        try { $media->execute($mission, MissionMedia::VIDEO, ['model' => 'off', 'prompt' => 'x']); self::fail(); }
        catch (MissionException $error) { self::assertSame('media_model_not_available', $error->reason); }
    }

    public function testTheAgentSeesEachTakeAsAContactSheetAndHasItsCutWatched(): void
    {
        // t14, 28/09 : l'Agent livrait des plans qu'il n'avait jamais vus.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm',
            ['credit_cap' => 100, 'configuration' => ['profile' => ['capabilities' => ['images' => true]]]], null, 'running');

        $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";
        $take = new VideoEntity($workspace, $user, new Model('kling'));
        $take->setState(State::COMPLETED); $take->addCost(new CreditCount(40)); $take->addMeta('agent_mission_id', $mission['id']);
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class); $file->method('getExtension')->willReturn('mp4');
        (new \ReflectionProperty(VideoEntity::class, 'outputFile'))->setValue($take, $file);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, AbstractLibraryItemEntity::class => $take, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => []]]);
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturn($mp4);
        $preparation = $this->createMock(\Ai\Infrastructure\Services\AudioPreparation::class);
        $preparation->method('contactSheet')->willReturn('JPEG');
        $preparation->method('videoPreview')->willReturn('SMALL');
        $sent = null;
        $viewer = $this->createMock(\Ai\Infrastructure\Services\Custom\Client::class);
        $viewer->method('sendRequest')->willReturnCallback(function ($model, $method, $path, $body) use (&$sent) {
            $sent = [$model->value, $path, $body];
            return new \Laminas\Diactoros\Response\JsonResponse(['choices' => [['message' => ['content' => '00:02 — le bouchon devient doré.']]],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]]);
        });
        $fal = $this->createMock(QueueItemSynchronizer::class); $fal->method('sync')->willReturnArgument(0);
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['viewer-input' => 0.01, 'viewer-output' => 0.05]), $this->createMock(Dispatcher::class),
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $files, $store, $fal, $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class),
            null, null, null, null, $preparation, $viewer, 'viewer');

        // The finished take comes back with its contact sheet, as an image the Agent looks at.
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op', ['name' => 'generate_video',
            'result' => ['output' => json_encode(['take_id' => (string) $take->getId(), 'kind' => 'video', 'status' => 'queued']), 'credits' => 40]], $mission['id'], 'done');
        // t08: while another take of the batch is on its way, a take back waits for it, two minutes at most.
        $job = $store->create(MissionMedia::RENDER_JOB, $mission['workspace_id'], $mission['owner_id'], 'busy-job', ['mission_id' => $mission['id'], 'name' => 'film'], $mission['id'], 'pending');
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'busy', ['name' => 'render_timeline',
            'result' => ['output' => json_encode(['take_id' => $job['id'], 'kind' => 'render', 'status' => 'queued']), 'credits' => 0]], $mission['id'], 'done');
        $media->watch($mission);
        self::assertSame([], $store->list('command', $mission['workspace_id'], $mission['id']), 'held for the rest of its batch');
        $held = $store->byKey('operation', $mission['workspace_id'], 'op');
        $held['payload']['take_ready_at'] = time() - 121; $store->save($held);
        $media->watch($mission);
        $command = $store->list('command', $mission['workspace_id'], $mission['id'])[0]['payload'];
        self::assertStringContainsString('encore en cours', $command['text'], 'two minutes on, it goes, and says the rest follows');
        self::assertStringContainsString('planche contact 1 ci-jointe', $command['text']);
        self::assertSame([['media_type' => 'image/jpeg', 'data' => base64_encode('JPEG')]], $command['images']);

        // The cut is watched, picture and sound, and its notes come back with their real cost.
        $result = $media->execute($mission, MissionMedia::REVIEW, ['take_id' => (string) $take->getId(), 'brief' => 'Parfum NKOA, bouchon en bois']);
        self::assertSame(['viewer', '/chat/completions'], [$sent[0], $sent[1]]);
        self::assertSame('data:video/mp4;base64,' . base64_encode('SMALL'), $sent[2]['messages'][0]['content'][1]['video_url']['url']);
        self::assertStringContainsString('bouchon en bois', $sent[2]['messages'][0]['content'][0]['text']);
        self::assertSame('00:02 — le bouchon devient doré.', json_decode($result['output'], true)['notes']);
        self::assertSame('to_fix', json_decode($result['output'], true)['verdict'], 'no verdict line: the film is taken as having something to fix');
        self::assertStringContainsString('VERDICT: OK', $sent[2]['messages'][0]['content'][0]['text']);
        self::assertEqualsWithDelta(1000 * 0.01 + 200 * 0.05, $result['credits'], 0.0001);
        self::assertSame(30.0, $media->estimate($mission, MissionMedia::REVIEW, []));

        // Without images at the engine, no sheet is attached.
        $mission['payload']['configuration']['profile']['capabilities']['images'] = false;
        self::assertNull((new \ReflectionMethod($media, 'sheet'))->invoke($media, $mission, $take, 'video'));
    }

    public function testAnAgentsEditWaitsInLineForTheRenderWorkerAndComesBackLikeATake(): void
    {
        // t15, 30/09 : un film d'une minute se rend en 3 min, un passage de l'Agent en dure 5 au plus.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 100], null, 'running');
        $take = new VideoEntity($workspace, $user, new Model('kling'));
        $take->setState(State::COMPLETED); $take->addMeta('agent_mission_id', $mission['id']);
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class); $file->method('getExtension')->willReturn('mp4');
        (new \ReflectionProperty(VideoEntity::class, 'outputFile'))->setValue($take, $file);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, AbstractLibraryItemEntity::class => $take, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => []]]);
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturn("\x00\x00\x00\x18ftypmp42");
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class),
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $files, $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class),
            $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class),
            null, null, null, null, $this->createMock(\Ai\Infrastructure\Services\AudioPreparation::class), null, null,
            new \Ai\Infrastructure\Services\Editing\TimelineRenderer('ffmpeg-absent-for-this-test'));
        $timeline = ['clips' => [['take' => (string) $take->getId(), 'out' => 3]]];

        // No render worker: the edit is rendered on the spot, as before.
        try { $media->execute($mission, MissionMedia::RENDER, ['name' => 'film', 'timeline' => $timeline]); self::fail('ffmpeg is absent'); }
        catch (MissionException $e) { self::assertSame('media_render_failed', $e->reason); }

        // With one, the Agent's edit waits in line and the Agent is told to end its turn.
        self::assertFalse($media->renderNext(), 'nothing to render yet, but the worker said it is there');
        $queued = json_decode($media->execute($mission, MissionMedia::RENDER, ['name' => 'film', 'timeline' => $timeline])['output'], true);
        self::assertSame(['render', 'queued'], [$queued['kind'], $queued['status']]);
        self::assertSame('pending', $store->get($queued['take_id'])['status']);
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op', ['name' => 'render_timeline',
            'result' => ['output' => json_encode($queued), 'credits' => 0]], $mission['id'], 'done');
        self::assertTrue($media->waiting($mission), 'a turn ended while the edit renders is not a finished work');
        $media->watch($mission);
        self::assertSame([], $store->list('command', $mission['workspace_id'], $mission['id']));

        // The worker renders it; a failure comes back to the Agent with its reason.
        self::assertTrue($media->renderNext());
        self::assertSame('failed', $store->get($queued['take_id'])['status']);
        $op = $store->byKey('operation', $mission['workspace_id'], 'op'); $op['payload']['take_checked_at'] = 0; $store->save($op); // past the 15 s between two checks
        $media->watch($mission);
        self::assertStringContainsString('le rendu a échoué', $store->list('command', $mission['workspace_id'], $mission['id'])[0]['payload']['text']);

        // A rendered edit comes back as a take, with its version and its loudness.
        $done = $store->create(MissionMedia::RENDER_JOB, $mission['workspace_id'], $mission['owner_id'], 'done-job', ['mission_id' => $mission['id'], 'name' => 'film',
            'result' => ['take_id' => (string) $take->getId(), 'revision' => 2, 'duration' => 3.0, 'loudness' => ['integrated' => -14.1, 'true_peak' => -1.2, 'target' => -14]]], $mission['id'], 'done');
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op2', ['name' => 'render_timeline',
            'result' => ['output' => json_encode(['take_id' => $done['id'], 'kind' => 'render', 'status' => 'queued']), 'credits' => 0]], $mission['id'], 'done');
        $media->watch($mission);
        $texts = array_column(array_column($store->list('command', $mission['workspace_id'], $mission['id']), 'payload'), 'text');
        self::assertStringContainsString('montage « film », version 2, 3 s', implode("\n", $texts));

        // t18: a version's film goes to 3840 px on its longest side, priced before, and nothing is held until launched.
        $version = ['id' => 'v1', 'payload' => ['name' => 'film', 'revision' => 2, 'take_id' => (string) $take->getId(), 'timeline' => ['format' => ['width' => 1080, 'height' => 1920]]]];
        self::assertSame([2160, 3840], $media->upscaleFilm($mission, $version, false)['size']);
        self::assertNull($media->upscaleState($mission, $version));

        // The tier chosen at the brief is kept on the work; a shot list is priced by the real calculator.
        self::assertSame(4, json_decode($media->execute($mission, MissionMedia::TIER, ['tier' => 'agence'])['output'], true)['drafts']);
        self::assertSame('agence', $store->get($mission['id'])['payload']['tier']);
        $priced = json_decode($media->execute($mission, MissionMedia::ESTIMATE, ['lines' => [['tool' => 'generate_video', 'arguments' => ['model' => 'unknown'], 'count' => 4]]])['output'], true);
        self::assertSame([0.0, 4], [(float) $priced['total_credits'], $priced['lines'][0]['count']]);
        self::assertArrayHasKey('warning', $priced['lines'][0], 'an unknown model is said, not priced at zero in silence');
        self::assertArrayHasKey('total_with_reasoning', $priced, 'the Agent\'s own thinking is in the total shown (t15: 42 % of the generations)');

        // t25: a resumed Agent finds what the work already made, its edits and what the person chose, without being handed them.
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'shot', ['name' => 'generate_video',
            'arguments' => ['title' => 'S01 - accroche', 'model' => 'Kling O1 Pro', 'duration' => '5', 'prompt' => 'Mariam déroule un tissu'],
            'take' => ['take_id' => (string) $take->getId(), 'kind' => 'video', 'status' => 'ready', 'credits' => 462]], $mission['id'], 'done');
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'lost', ['name' => 'generate_video', 'arguments' => ['title' => 'S02'],
            'take' => ['take_id' => 'gone', 'kind' => 'video', 'status' => 'failed']], $mission['id'], 'done');
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'ask', ['name' => 'ask_user', 'arguments' => ['question' => 'Quelle piste ?'],
            'result' => ['output' => json_encode(['selected' => ['A'], 'text' => '', 'more' => [['question' => 'Quel palier ?', 'selected' => [], 'text' => 'Pro dans 10 000']]])]], $mission['id'], 'done');
        $store->create('timeline', $mission['workspace_id'], $mission['owner_id'], 'film-2', ['name' => 'film', 'revision' => 2, 'take_id' => 'rendered', 'duration' => 3.0, 'timeline' => $timeline], $mission['id']);
        $work = json_decode($media->execute($mission, MissionMedia::WORK, [])['output'], true);
        self::assertSame([['take_id' => (string) $take->getId(), 'kind' => 'video', 'status' => 'ready', 'title' => 'S01 - accroche', 'model' => 'Kling O1 Pro', 'duration' => '5',
            'prompt' => 'Mariam déroule un tissu', 'in_edit' => true]], $work['takes']);
        self::assertSame([1, 'agence', 'film'], [$work['failed_takes'], $work['tier'], $work['edits'][0]['name']]);
        self::assertSame([['question' => 'Quelle piste ?', 'answer' => 'A'], ['question' => 'Quel palier ?', 'answer' => 'Pro dans 10 000']], $work['decisions']);
        // Shots made and no film handed over is not a finished work; a deposited film is.
        self::assertTrue(MissionMedia::undelivered($store, $mission));
        $store->create('artifact', $mission['workspace_id'], $mission['owner_id'], 'film', ['path' => 'film.mp4', 'kind' => 'video'], $mission['id'], 'done');
        self::assertFalse(MissionMedia::undelivered($store, $mission));
        $this->expectException(MissionException::class);
        $media->execute($mission, MissionMedia::TIER, ['tier' => 'luxe']);
    }

    public function testASettingIsOneShortLineWithItsRunsOfNumbersWrittenAsTheirEnds(): void
    {
        // t08: the catalogue is read again at each of the Agent's requests.
        self::assertSame('duration=auto|4…15 (défaut 5)', MissionMedia::paramLine(['key' => 'duration', 'default' => '5',
            'options' => array_map(fn ($v) => ['value' => $v], ['auto', ...array_map('strval', range(4, 15))])]));
        self::assertSame('duration=5|10', MissionMedia::paramLine(['key' => 'duration', 'options' => [['value' => '5'], ['value' => '10']]]));
        self::assertSame('seed (integer 0–99)', MissionMedia::paramLine(['key' => 'seed', 'type' => 'integer', 'min' => 0, 'max' => 99]));
        self::assertSame('audio=true|false (défaut true)', MissionMedia::paramLine(['key' => 'audio', 'default' => true, 'options' => [['value' => true], ['value' => false]]]));
    }

    public function testAFilmLeavesOnlyOnceWatchedAndPassedWithinTwoLooks(): void
    {
        // t14: the delivery check reads review_cut's verdicts, not a line of the recipe.
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', 'ws', 'u', 'm', [], null, 'running');
        $op = fn (string $key, array $payload) => $store->create('operation', 'ws', 'u', $key, $payload, $mission['id'], 'done');
        $deliver = fn (string $key, string $take) => $store->create('artifact', 'ws', 'u', $key, ['path' => $key . '.mp4', 'kind' => 'video', 'library_item_id' => $take], $mission['id'], 'done');

        // A shot handed over on its own was seen on its contact sheet; a film never watched waits.
        $op('shot', ['name' => MissionMedia::VIDEO, 'take' => ['take_id' => 'shot-1', 'status' => 'ready']]);
        $deliver('clip', 'shot-1');
        self::assertSame([], MissionMedia::unreviewed($store, $mission));
        $deliver('film', 'film-1');
        self::assertSame(['film-1'], MissionMedia::unreviewed($store, $mission));

        // Watched with something to fix: it still waits; the next version, passed, leaves.
        $op('look-1', ['name' => MissionMedia::REVIEW, 'arguments' => ['take_id' => 'film-1'], 'result' => ['output' => json_encode(['verdict' => 'to_fix'])]]);
        self::assertSame(['film-1'], MissionMedia::unreviewed($store, $mission));
        $op('look-2', ['name' => MissionMedia::REVIEW, 'arguments' => ['take_id' => 'film-1'], 'result' => ['output' => json_encode(['verdict' => 'ok'])]]);
        self::assertSame([], MissionMedia::unreviewed($store, $mission));

        // Two looks used: a later film leaves with its defects named, the loop is bounded.
        $deliver('film-v2', 'film-2');
        self::assertSame([], MissionMedia::unreviewed($store, $mission));

        // A film put on a page is no deliverable: the last render of the Agent's edit is what must be seen.
        $other = $store->create('mission', 'ws', 'u', 'm2', [], null, 'running');
        $render = fn (int $revision, string $take, string $author = 'agent') => $store->create('timeline', 'ws', 'u', 'cut:' . $revision . $author,
            ['name' => 'cut', 'revision' => $revision, 'take_id' => $take, 'author' => $author], $other['id'], 'done');
        $render(1, 'cut-1');
        $render(2, 'cut-2');
        self::assertSame(['cut-2'], MissionMedia::unreviewed($store, $other));
        $render(3, 'cut-3', 'person');
        self::assertSame(['cut-2'], MissionMedia::unreviewed($store, $other), 'a version the person rendered is theirs to watch');
    }

    public function testTwoRendersKeepTheirOwnVersionsAndAQueuedEditGivesWayToThePersonsRetouch(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 100], null, 'running');

        // t24: two renders ending together both claimed the same number, and the second film was lost.
        $first = MissionMedia::recordVersion($store, $mission, 'film', ['take_id' => 'a', 'author' => 'agent']);
        $store->create('timeline', $mission['workspace_id'], $mission['owner_id'], $mission['id'] . ':film:2', ['name' => 'taken-meanwhile', 'revision' => 2, 'take_id' => 'b'], $mission['id'], 'done');
        $second = MissionMedia::recordVersion($store, $mission, 'film', ['take_id' => 'c', 'author' => 'person']);
        self::assertSame([1, 3, 'c'], [$first['payload']['revision'], $second['payload']['revision'], $store->get($second['id'])['payload']['take_id']]);

        $take = new VideoEntity($workspace, $user, new Model('kling'));
        $take->setState(State::COMPLETED); $take->addMeta('agent_mission_id', $mission['id']);
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class); $file->method('getExtension')->willReturn('mp4');
        (new \ReflectionProperty(VideoEntity::class, 'outputFile'))->setValue($take, $file);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, AbstractLibraryItemEntity::class => $take, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturn("\x00\x00\x00\x18ftypmp42");
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class),
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $files, $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class),
            $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class),
            null, null, null, null, $this->createMock(\Ai\Infrastructure\Services\AudioPreparation::class), null, null,
            new \Ai\Infrastructure\Services\Editing\TimelineRenderer('ffmpeg-absent-for-this-test'), null, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mission-media-test-' . bin2hex(random_bytes(4)));
        $timeline = ['clips' => [['take' => (string) $take->getId(), 'out' => 3]]];
        self::assertFalse($media->renderNext(), 'the worker says it is there');

        // The Agent starts from the person's version 3; the person renders version 4 while the edit waits in line:
        // the Agent's film does not come after the retouch, the Agent is told to read it again.
        $queued = json_decode($media->execute($mission, MissionMedia::RENDER, ['name' => 'film', 'timeline' => $timeline, 'base_revision' => 3])['output'], true);
        self::assertSame(3, $store->get($queued['take_id'])['payload']['base_revision']);
        MissionMedia::recordVersion($store, $mission, 'film', ['take_id' => 'd', 'author' => 'person']);
        self::assertTrue($media->renderNext());
        $job = $store->get($queued['take_id']);
        self::assertSame('failed', $job['status']);
        self::assertStringContainsString('La personne a retouché ce montage (version 4)', $job['payload']['error']);
        self::assertNotNull($media->newerThan($mission, 'film', 3));
        self::assertNull($media->newerThan($mission, 'film', 4));

        // An edit that failed (here: no ffmpeg) is tried again when the Agent sends it again, not reported failed at once.
        $teaser = json_decode($media->execute($mission, MissionMedia::RENDER, ['name' => 'teaser', 'timeline' => $timeline])['output'], true);
        self::assertTrue($media->renderNext());
        self::assertSame('failed', $store->get($teaser['take_id'])['status']);
        $again = json_decode($media->execute($mission, MissionMedia::RENDER, ['name' => 'teaser', 'timeline' => $timeline])['output'], true);
        self::assertSame($teaser['take_id'], $again['take_id']);
        self::assertSame(['pending', null], [$store->get($again['take_id'])['status'], $store->get($again['take_id'])['payload']['error'] ?? null]);

        // A brand's typeface and logo given by the person are offered in the editor; a PDF is not.
        $document = new \Ai\Domain\Entities\DocumentEntity($workspace, $user, new Model('uploaded-document'), new \Ai\Domain\ValueObjects\Title('Marque.ttf'));
        $kind = function (string $extension) use ($document) { $f = $this->createMock(\File\Domain\Entities\FileEntity::class); $f->method('getExtension')->willReturn($extension); return MissionMedia::editKind($document, $f); };
        self::assertSame(['font', 'font', 'image', null, null], [$kind('ttf'), $kind('woff2'), $kind('png'), $kind('pdf'), $kind('svg')]);
        self::assertSame('video', MissionMedia::editKind($take, $file));
    }

    public function testSubtitlesComeFromAShotWhereSomeoneSpeaksPlacedWhereItPlays(): void
    {
        // t24: subtitles only came from a voice-over track; a character speaking in a shot was never written.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 100], null, 'running');
        $take = new VideoEntity($workspace, $user, new Model('kling'));
        $take->setState(State::COMPLETED); $take->addMeta('agent_mission_id', $mission['id']);
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class); $file->method('getExtension')->willReturn('mp4');
        (new \ReflectionProperty(VideoEntity::class, 'outputFile'))->setValue($take, $file);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, AbstractLibraryItemEntity::class => $take, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturn("\x00\x00\x00\x18ftypmp42");
        $preparation = $this->createMock(\Ai\Infrastructure\Services\AudioPreparation::class);
        $preparation->method('duration')->willReturn(5.0);
        // The shot uses its take from 1 s to 4 s: only that part is sent, as sound.
        $preparation->expects(self::once())->method('clip')->with(self::anything(), 'mp4', 1.0, 3.0)->willReturn('opus');
        $transcriber = $this->createMock(\Ai\Application\Services\AudioTranscriptionService::class);
        $transcriber->method('transcribe')->willReturn(new \Ai\Application\Services\StoredTranscription(
            new \Ai\Domain\ValueObjects\Transcription('Partage ma course après', 'fr', 3.5, [], [
                ['word' => 'Partage', 'start' => 0.5, 'end' => 0.9], ['word' => 'ma', 'start' => 1.0, 'end' => 1.1],
                ['word' => 'course', 'start' => 1.2, 'end' => 1.6], ['word' => 'après', 'start' => 3.2, 'end' => 3.4]]),
            new CreditCount(0.3), new \File\Domain\Entities\FileEntity(new \File\Domain\ValueObjects\Storage('cdn'), new \File\Domain\ValueObjects\ObjectKey('a.webm'), new \File\Domain\ValueObjects\Url(), new \File\Domain\ValueObjects\Size(1)),
            fn () => null));
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, []), $this->createMock(Dispatcher::class),
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $files, $store, $this->createMock(QueueItemSynchronizer::class), $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class),
            $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class),
            null, null, null, null, $preparation, null, null, null, $transcriber, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mission-media-test-' . bin2hex(random_bytes(4)));
        $id = (string) $take->getId();

        // A first shot of 2 s, silent; the second heard, joined by a 0.5 s dissolve, so it starts at 1.5 s in the film.
        $made = $media->subtitles($mission, ['clips' => [['take' => $id, 'out' => 2], ['take' => $id, 'in' => 1, 'out' => 4, 'volume' => 1, 'transition' => ['type' => 'dissolve', 'duration' => 0.5]]]], 'words');
        self::assertSame([['Partage', 2.0], ['ma', 2.5], ['course', 2.7]], array_map(fn ($cue) => [$cue['text'], round($cue['start'], 2)], $made['cues']), 'a word past the shot\'s end is not written');
        self::assertSame(0.3, $made['credits']);

        // Nothing said, nothing to write: the person is told why.
        $this->expectExceptionMessage('Rien n’est dit dans ce montage');
        $media->subtitles($mission, ['clips' => [['take' => $id, 'out' => 2]]], 'lines');
    }

    public function testAMusicWrittenToTheCutFollowsEachModelsPlan(): void
    {
        // t17, 30/09: the Agent gives sections once; each ElevenLabs model gets them in its own shape.
        $sections = [['name' => 'Intro', 'seconds' => 8, 'styles' => ['sparse pulse']], ['name' => 'Refrain', 'seconds' => 4.5, 'lyrics' => "Rentre tranquille\nPartage ta course", 'avoid' => 'drums']];
        $v1 = MissionMedia::compositionPlan('fal-ai/elevenlabs/music', 'afro-pop, 108 BPM', $sections);
        self::assertSame(['afro-pop, 108 BPM'], $v1['positive_global_styles']);
        self::assertSame(['Intro', 8000, [], ['sparse pulse']], [$v1['sections'][0]['section_name'], $v1['sections'][0]['duration_ms'], $v1['sections'][0]['lines'], $v1['sections'][0]['positive_local_styles']]);
        self::assertSame([4500, ['Rentre tranquille', 'Partage ta course'], ['drums']], [$v1['sections'][1]['duration_ms'], $v1['sections'][1]['lines'], $v1['sections'][1]['negative_local_styles']]);
        $v25 = MissionMedia::compositionPlan('fal-ai/elevenlabs/music/v2.5', 'afro-pop, 108 BPM', $sections);
        self::assertSame(['text' => '[Intro]', 'duration_ms' => 8000, 'positive_styles' => ['afro-pop, 108 BPM', 'sparse pulse'], 'negative_styles' => []], $v25['chunks'][0]);
        self::assertSame("[Refrain]\nRentre tranquille\nPartage ta course", $v25['chunks'][1]['text']);
        $this->expectException(\InvalidArgumentException::class);
        MissionMedia::compositionPlan('fal-ai/elevenlabs/music', 'x', [['seconds' => 2]]);
    }

    public function testATierSetsTheWorksTimeLimitAndWaitingForTakesIsNotWork(): void
    {
        $mission = ['created_at' => 0, 'payload' => ['session_id' => 's', 'attempt_started_at' => 1000]];
        self::assertSame(900, \AgentWork\Application\MissionRunner::maxSeconds($mission, 900));
        $mission['payload']['tier'] = 'agence';
        self::assertSame(10800, \AgentWork\Application\MissionRunner::maxSeconds($mission, 900));
        // 10 min of work, then 20 min waiting for fal: 10 min counted, then the wait closes when the takes are back.
        $mission['payload'] = \AgentWork\Application\MissionRunner::generationWait($mission['payload'], true, 1600);
        self::assertSame(600, \AgentWork\Application\MissionRunner::activeSeconds($mission, 2800));
        $mission['payload'] = \AgentWork\Application\MissionRunner::generationWait($mission['payload'], false, 2800);
        self::assertSame(660, \AgentWork\Application\MissionRunner::activeSeconds($mission, 2860));
    }

    public function testAnAgentShotUsesTheStudioStyleCinemaAndNegativePrompt(): void
    {
        // Le Studio ajoute style et Cinéma à l'invite dans le navigateur : l'Agent obtient la même.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 1000], null, 'running');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'kling', 'type' => 'video', 'enabled' => true, 'rates' => [['key' => 'kling', 'unit' => 'seconds']],
                'config' => ['negative_prompt' => true, 'params' => [['key' => 'duration', 'options' => [['value' => '5']]]], 'json_params' => [['key' => 'multi_prompt']]]],
        ]]]);
        $wax = (new \Preset\Domain\Entities\PresetEntity(\Preset\Domain\ValueObjects\Type::STYLE, new \Preset\Domain\ValueObjects\Title('wax')))
            ->setTemplate(new \Preset\Domain\ValueObjects\Template('vibrant wax print patterns'));
        $sent = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function ($cmd) use (&$sent, $wax, $workspace, $user) {
            if ($cmd instanceof \Preset\Application\Commands\ListPresetsCommand) { return $cmd->workspace === null ? [$wax] : []; }
            $sent = $cmd; $take = new VideoEntity($workspace, $user, $cmd->model); $take->setState(State::QUEUED);
            return $take;
        });
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['kling' => 10]), $dispatcher,
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class),
            $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class));

        $media->execute($mission, MissionMedia::VIDEO, ['model' => 'kling', 'prompt' => 'Un serveur pose une tasse', 'style' => '#wax',
            'cinema' => ['camera' => 'dolly', 'focal' => '35', 'light' => 'golden'], 'negative_prompt' => 'texte, logo']);
        self::assertSame('Un serveur pose une tasse. vibrant wax print patterns. Cinematic: slow dolly tracking shot, 35mm lens, golden hour light.', $sent->params['prompt']);
        self::assertSame('texte, logo', $sent->params['negative_prompt']);

        // L'Agent trouve les styles, le catalogue Cinéma et ce que chaque modèle accepte.
        self::assertSame('#wax', json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'style'])['output'], true)['styles'][0]['style']);
        self::assertContains('dolly', array_column(json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'cinema'])['output'], true)['cinema'][0]['options'], 'value'));
        $kling = json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'video'])['output'], true)['models'][0];
        self::assertTrue($kling['negative_prompt']);
        self::assertSame(['duration', 'multi_prompt'], array_map(fn ($line) => preg_split('/[=( ]/', $line)[0], $kling['params']));

        try { $media->execute($mission, MissionMedia::VIDEO, ['model' => 'kling', 'prompt' => 'x', 'style' => '#inconnu']); self::fail(); }
        catch (MissionException $error) { self::assertSame('media_style_unavailable', $error->reason); }
    }

    public function testAnAgentFeedsTheStudioInputsFromItsTakesAndFromWhatThePersonGaveIt(): void
    {
        // Retouche d'image : une prise du travail, une photo confiée par la personne, un masque.
        // Lipsync : une vidéo et un son, sans invite. Comme le Studio, et contrôlé contre le modèle.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 1000], null, 'running');

        $png = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x02\x00\x00\x00\x90wS\xde";
        $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";
        $mp3 = str_repeat("\xFF\xFB\x90\x44" . str_repeat("\x00", 413), 3);
        $bytesOf = [];
        $file = function (string $bytes, string $class = \File\Domain\Entities\FileEntity::class) use (&$bytesOf) { $f = $this->createMock($class); $bytesOf[spl_object_id($f)] = $bytes; return $f; };
        $done = function ($entity, $bytes, bool $own) use ($mission, $file) {
            $entity->setState(State::COMPLETED);
            if ($own) { $entity->addMeta('agent_mission_id', $mission['id']); }
            $class = $entity instanceof \Ai\Domain\Entities\ImageEntity ? \File\Domain\Entities\ImageFileEntity::class : \File\Domain\Entities\FileEntity::class;
            (new \ReflectionProperty($entity::class, 'outputFile'))->setValue($entity, $file($bytes, $class));
            return $entity;
        };
        $take = $done(new \Ai\Domain\Entities\ImageEntity($workspace, $user, new Model('edit')), $png, true);
        $mask = $done(new \Ai\Domain\Entities\ImageEntity($workspace, $user, new Model('edit')), $png, true);
        $clip = $done(new VideoEntity($workspace, $user, new Model('kling')), $mp4, true);
        $voice = new \Ai\Domain\Entities\SpeechEntity($workspace, $user, $file($mp3), new \Ai\Domain\ValueObjects\Title('voix'), new \Ai\Domain\ValueObjects\Content('Bonjour'), $this->createMock(\Voice\Domain\Entities\VoiceEntity::class)); $voice->setState(State::COMPLETED); $voice->addMeta('agent_mission_id', $mission['id']);
        $stranger = $done(new \Ai\Domain\Entities\ImageEntity($workspace, $user, new Model('edit')), $png, false);
        $photo = new \Ai\Domain\Entities\DocumentEntity($workspace, $user, new Model('uploaded-document'), new \Ai\Domain\ValueObjects\Title('photo.png'));
        $photo->attachFile($file($png));
        $items = [];
        foreach ([$take, $mask, $clip, $voice, $stranger, $photo] as $item) { $items[(string) $item->getId()] = $item; }
        $mission['payload']['sources'] = [['type' => 'library_item', 'id' => (string) $photo->getId()]];
        $mission = $store->save($mission);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class, $id) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => $items[(string) $id] ?? null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturnCallback(fn ($f) => $bytesOf[spl_object_id($f)]);
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'edit', 'type' => 'image', 'enabled' => true, 'rates' => [['key' => 'edit', 'unit' => 'image']], 'config' => [
                'images' => ['required' => true, 'limit' => 3, 'mime' => ['image/png', 'image/jpeg']],
                'media_inputs' => [['key' => 'mask', 'field' => 'mask_url', 'limit' => 1, 'mime' => ['image/png']]],
                'product' => ['workflows' => ['image.edit'], 'required_inputs' => ['prompt', 'image']]]],
            ['key' => 'lipsync', 'type' => 'video', 'enabled' => true, 'rates' => [['key' => 'lipsync', 'unit' => 'seconds']], 'config' => ['prompt' => false,
                'media_inputs' => [['key' => 'video', 'required' => true, 'limit' => 1, 'mime' => ['video/mp4']], ['key' => 'audio', 'required' => true, 'limit' => 1, 'mime' => ['audio/mpeg', 'audio/wav']]],
                'product' => ['workflows' => ['video.lipsync'], 'required_inputs' => ['video', 'audio']]]],
            ['key' => 'refs', 'type' => 'video', 'enabled' => true, 'rates' => [['key' => 'refs', 'unit' => 'seconds']], 'config' => [
                'media_inputs' => [['key' => 'references', 'field' => 'image_urls', 'limit' => 7, 'mime' => ['image/png', 'image/jpeg']]],
                'product' => ['workflows' => ['video.reference']]]],
        ]]]);
        $sent = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function ($cmd) use (&$sent, $workspace, $user) {
            $sent[] = $cmd;
            $out = $cmd instanceof GenerateVideoCommand ? new VideoEntity($workspace, $user, $cmd->model) : new \Ai\Domain\Entities\ImageEntity($workspace, $user, $cmd->model);
            $out->setState(State::QUEUED);
            return $out;
        });
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['edit' => 5, 'lipsync' => 10, 'refs' => 10]), $dispatcher,
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $files, $store, $this->createMock(QueueItemSynchronizer::class),
            $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class));
        $id = fn ($e) => (string) $e->getId();

        $media->execute($mission, MissionMedia::IMAGE, ['model' => 'edit', 'prompt' => 'Mets la tasse dans la main', 'images' => [$id($take), $id($photo)], 'media' => ['mask' => $id($mask)]]);
        self::assertSame(['image/png', 'image/png'], array_map(fn ($f) => $f->getClientMediaType(), $sent[0]->params['images']));
        self::assertCount(1, $sent[0]->params['media_mask']);

        $media->execute($mission, MissionMedia::VIDEO, ['model' => 'lipsync', 'media' => ['video' => $id($clip), 'audio' => $id($voice)]]);
        self::assertArrayNotHasKey('prompt', $sent[1]->params);
        self::assertSame(['video/mp4', 'audio/mpeg'], [$sent[1]->params['media_video'][0]->getClientMediaType(), $sent[1]->params['media_audio'][0]->getClientMediaType()]);

        // L'Agent voit désormais ces modèles, avec ce qu'ils attendent.
        $models = json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'video'])['output'], true)['models'];
        self::assertSame(['video', 'audio'], array_map(fn ($line) => strtok($line, ' '), $models[0]['media']));
        self::assertStringStartsWith('video (video', $models[0]['media'][0]);

        $refused = function (array $arguments, string $handler, string $reason) use ($media, $mission) {
            try { $media->execute($mission, $handler, $arguments); self::fail($reason); } catch (MissionException $error) { self::assertSame($reason, $error->reason); }
        };
        $refused(['model' => 'edit', 'prompt' => 'x'], MissionMedia::IMAGE, 'media_input_required');
        $refused(['model' => 'edit', 'prompt' => 'x', 'images' => [$id($take)], 'media' => ['glove' => $id($mask)]], MissionMedia::IMAGE, 'media_input_not_accepted');
        $refused(['model' => 'edit', 'prompt' => 'x', 'images' => [$id($stranger)]], MissionMedia::IMAGE, 'media_input_unavailable');
        $refused(['model' => 'lipsync', 'media' => ['video' => $id($voice), 'audio' => $id($voice)]], MissionMedia::VIDEO, 'media_input_wrong_type');
        $refused(['model' => 'edit', 'prompt' => 'x', 'images' => [$id($take), $id($take), $id($photo), $id($mask)]], MissionMedia::IMAGE, 'media_input_too_many');

        // A reference model's images go under media: the refusal says where (28/09).
        try { $media->execute($mission, MissionMedia::VIDEO, ['model' => 'refs', 'prompt' => 'x', 'frames' => [$id($take)]]); self::fail('frames refused'); }
        catch (MissionException $error) { self::assertSame('media_input_not_accepted', $error->reason); self::assertStringContainsString('media.references (7 au plus)', (string) $error->detail); }
    }

    public function testAClaudeAgentGetsItsTakesInItsSandboxToEditTheFilm(): void
    {
        // Le montage se fait avec ffmpeg dans le bac à sable de l'Agent Claude : on y
        // envoie les prises terminées de ce travail, en fichiers montés.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm',
            ['credit_cap' => 100, 'session_id' => 'sesn_1', 'configuration' => ['profile' => ['provider' => 'anthropic_managed_agents']]], null, 'running');

        $take = new VideoEntity($workspace, $user, new Model('kling'));
        $take->setState(State::COMPLETED); $take->addMeta('agent_mission_id', $mission['id']);
        $file = $this->createMock(\File\Domain\Entities\FileEntity::class); $file->method('getExtension')->willReturn('mp4');
        (new \ReflectionProperty(VideoEntity::class, 'outputFile'))->setValue($take, $file);
        // Une voix confiée par la personne (ses sources) se monte aussi : 23/09, un clip ou un son
        // de la Bibliothèque joint au chat arrivait à l'Agent sans qu'il puisse le monter.
        $voiceFile = $this->createMock(\File\Domain\Entities\FileEntity::class); $voiceFile->method('getExtension')->willReturn('mp3');
        $voice = new \Ai\Domain\Entities\SpeechEntity($workspace, $user, $voiceFile, new \Ai\Domain\ValueObjects\Title('voix off'), new \Ai\Domain\ValueObjects\Content('Bonjour'), $this->createMock(\Voice\Domain\Entities\VoiceEntity::class));
        $voice->setState(State::COMPLETED);
        $mission['payload']['sources'] = [['type' => 'library_item', 'id' => (string) $voice->getId()]];
        $mission = $store->save($mission);
        $items = [(string) $take->getId() => $take, (string) $voice->getId() => $voice];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class, $id) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => $items[(string) $id] ?? null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $mp4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";
        $mp3 = str_repeat("\xFF\xFB\x90\x44" . str_repeat("\x00", 413), 3);
        $files = $this->createMock(FileService::class); $files->method('getFileContents')->willReturnCallback(fn ($f) => $f === $voiceFile ? $mp3 : $mp4);

        $mounted = []; $uploads = 0;
        $claude = new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient(new \Symfony\Component\HttpClient\MockHttpClient(function ($method, $url, $options) use (&$mounted, &$uploads) {
            if (str_ends_with($url, '/v1/files')) { return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['id' => 'file_' . ++$uploads])); }
            if ($method === 'GET') { return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['data' => array_map(fn ($m) => ['file_id' => 'file_copy_' . $m[2]['file_id'], 'mount_path' => '/mnt/session/uploads' . $m[2]['mount_path']], $mounted)])); }
            $mounted[] = [$method, parse_url($url, PHP_URL_PATH), json_decode($options['body'], true)];
            return new \Symfony\Component\HttpClient\Response\MockResponse('{"id":"sesrsc_1"}');
        }), 'test');
        $media = new MissionMedia($access, $this->createMock(ModelRegistry::class), $this->createMock(CostCalculator::class), $this->createMock(Dispatcher::class),
            $this->createMock(BillingService::class), $em, $files, $store, $this->createMock(QueueItemSynchronizer::class),
            $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class),
            new \AgentWork\Infrastructure\Anthropic\Resources($store, $claude), $claude);

        $result = $media->execute($mission, MissionMedia::MOUNT, ['take_ids' => [(string) $take->getId()]]);
        $name = 'video-' . substr((string) $take->getId(), -8) . '.mp4';
        self::assertSame(0.0, $result['credits']);
        self::assertSame('/mnt/session/uploads/' . $name, json_decode($result['output'], true)['files'][0]['path']);
        self::assertSame([['POST', '/v1/sessions/sesn_1/resources', ['type' => 'file', 'file_id' => 'file_1', 'mount_path' => '/' . $name]]], $mounted);
        // L'Agent qui réessaie ne remonte pas un fichier déjà en place (Anthropic répond 400).
        $media->execute($mission, MissionMedia::MOUNT, ['take_ids' => [(string) $take->getId()]]);
        self::assertCount(1, $mounted);

        $voiced = json_decode($media->execute($mission, MissionMedia::MOUNT, ['take_ids' => [(string) $voice->getId()]])['output'], true)['files'][0];
        self::assertSame(['audio', '/mnt/session/uploads/audio-' . substr((string) $voice->getId(), -8) . '.mp3'], [$voiced['kind'], $voiced['path']]);

        // Un Agent OpenAI n'a pas ce bac à sable : il l'apprend au lieu de réessayer.
        $openai = $mission; $openai['payload']['configuration']['profile']['provider'] = 'openai_agents';
        try { $media->execute($openai, MissionMedia::MOUNT, ['take_ids' => [(string) $take->getId()]]); self::fail(); }
        catch (MissionException $error) { self::assertSame('media_mount_unavailable', $error->reason); }
    }

    public function testAnAgentUsesTheStudioPresetsAndKeepsToTheSettingsChosenInTheChat(): void
    {
        // 23/09 : les préréglages du Studio (verrouillés ou non) et le brief du mode Studio du chat.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 1000], null, 'running');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(fn ($class) => match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, default => null });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'kling', 'type' => 'video', 'enabled' => true, 'rates' => [['key' => 'kling', 'unit' => 'seconds']], 'config' => ['params' => [['key' => 'duration']]]],
            ['key' => 'veo', 'type' => 'video', 'enabled' => true, 'rates' => [['key' => 'veo', 'unit' => 'seconds']], 'config' => ['params' => [['key' => 'duration']]]],
        ]]]);
        $preset = fn (string $title, string $template, bool $locked, ?string $model, array $settings) => (new \Preset\Domain\Entities\PresetEntity(\Preset\Domain\ValueObjects\Type::VIDEO_GENERATION, new \Preset\Domain\ValueObjects\Title($title)))
            ->setTemplate(new \Preset\Domain\ValueObjects\Template($template))->setModel(new Model($model))->setSettings(new \Preset\Domain\ValueObjects\Settings($settings))->setLocked($locked);
        $pub = $preset('Pub produit', 'secret admin template', true, 'veo', ['params' => ['duration' => '8'], 'allow_extra_prompt' => true]);
        $orbit = $preset('Orbite', 'slow orbit around the subject', false, null, ['params' => ['duration' => '5']]);
        $sent = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function ($cmd) use (&$sent, $pub, $orbit, $workspace, $user) {
            if ($cmd instanceof \Preset\Application\Commands\ListPresetsCommand) {
                return $cmd->workspace === null && $cmd->type === \Preset\Domain\ValueObjects\Type::VIDEO_GENERATION ? [$pub, $orbit] : [];
            }
            $sent = $cmd; $take = new VideoEntity($workspace, $user, $cmd->model); $take->setState(State::QUEUED);
            return $take;
        });
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['kling' => 10, 'veo' => 30]), $dispatcher,
            new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class)),
            $em, $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class),
            $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class));

        // La liste : l'invite d'un préréglage verrouillé reste cachée, comme dans le Studio.
        $listed = array_column(json_decode($media->execute($mission, MissionMedia::MODELS, ['kind' => 'preset'])['output'], true)['presets'], null, 'preset');
        self::assertSame(['veo', true, true], [$listed['Pub produit']['model'], $listed['Pub produit']['locked'], $listed['Pub produit']['extra_prompt']]);
        self::assertArrayNotHasKey('adds', $listed['Pub produit']);
        self::assertSame('slow orbit around the subject', $listed['Orbite']['adds']);

        // Verrouillé : son modèle, ses réglages et son invite s'imposent ; celle de l'Agent s'y ajoute.
        self::assertEqualsWithDelta(240.0, $media->estimate($mission, MissionMedia::VIDEO, ['preset' => 'pub produit', 'model' => 'kling', 'prompt' => 'x']), 0.0001);
        $media->execute($mission, MissionMedia::VIDEO, ['preset' => 'Pub produit', 'model' => 'kling', 'prompt' => 'Une tasse Café Aurore', 'params' => ['duration' => '5']]);
        self::assertSame(['veo', '8', "secret admin template\n\nUne tasse Café Aurore", $pub], [$sent->model->value, $sent->params['duration'], $sent->params['prompt'], $sent->preset]);
        // Ce qui est gardé sur la prise : la note de l'Agent, jamais l'invite de l'admin.
        self::assertSame('Une tasse Café Aurore', $sent->recordedParams['prompt']);
        // Ouvert : son invite précède celle de l'Agent, ses réglages restent modifiables.
        $media->execute($mission, MissionMedia::VIDEO, ['preset' => 'Orbite', 'model' => 'kling', 'prompt' => 'Une tasse', 'params' => ['duration' => '10']]);
        self::assertSame(['kling', '10', "slow orbit around the subject\n\nUne tasse"], [$sent->model->value, $sent->params['duration'], $sent->params['prompt']]);

        // Le brief du chat : modèle, réglages et prompt négatif de la personne s'imposent.
        $mission['payload']['studio_brief'] = ['kind' => 'video', 'model' => 'kling', 'params' => ['duration' => '10']];
        $mission = $store->save($mission);
        $media->execute($mission, MissionMedia::VIDEO, ['prompt' => 'Une tasse', 'params' => ['duration' => '5']]);
        self::assertSame(['kling', '10'], [$sent->model->value, $sent->params['duration']]);
        try { $media->execute($mission, MissionMedia::VIDEO, ['model' => 'veo', 'prompt' => 'Une tasse']); self::fail(); }
        catch (MissionException $error) { self::assertSame('media_brief_model', $error->reason); }
        // Il s'en écarte en disant pourquoi.
        $media->execute($mission, MissionMedia::VIDEO, ['model' => 'veo', 'prompt' => 'Une tasse', 'brief_override' => 'plan en 4K demandé']);
        self::assertSame('veo', $sent->model->value);
        // Un brief image ne touche pas aux vidéos.
        $mission['payload']['studio_brief'] = ['kind' => 'image', 'model' => 'flux'];
        $media->execute($store->save($mission), MissionMedia::VIDEO, ['model' => 'veo', 'prompt' => 'Une tasse']);
        self::assertSame('veo', $sent->model->value);

        try { $media->execute($mission, MissionMedia::VIDEO, ['preset' => 'Inconnu', 'prompt' => 'x']); self::fail(); }
        catch (MissionException $error) { self::assertSame('media_preset_unavailable', $error->reason); }
    }

    public function testAClaudeAgentKeepsAFileFromItsSandboxAsATakeForTheNextShot(): void
    {
        // La dernière image d'un plan, extraite avec ffmpeg, repart en image de début du suivant.
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm',
            ['credit_cap' => 100, 'session_id' => 'sesn_1', 'configuration' => ['model' => 'claude-sonnet-5', 'profile' => ['provider' => 'anthropic_managed_agents']]], null, 'running');
        $persisted = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function ($entity) use (&$persisted) { $persisted[] = $entity; });
        $em->method('find')->willReturnCallback(function ($class, $id) use ($user, $workspace, &$persisted) {
            if ($class === UserEntity::class) { return $user; }
            if ($class === WorkspaceEntity::class) { return $workspace; }
            foreach ($persisted as $entity) { if ($entity instanceof AbstractLibraryItemEntity && (string) $entity->getId() === (string) $id) { return $entity; } }
            return null;
        });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $image = imagecreatetruecolor(4, 6); ob_start(); imagepng($image); $png = (string) ob_get_clean();

        $published = [];
        $claude = new \AgentWork\Infrastructure\Anthropic\ManagedAgentsClient(new \Symfony\Component\HttpClient\MockHttpClient(function ($method, $url) use (&$published, $png) {
            if (str_contains($url, '/content')) { return new \Symfony\Component\HttpClient\Response\MockResponse($png); }
            return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode(['data' => $published, 'has_more' => false]));
        }), 'test');
        $cdn = $this->createMock(\Shared\Infrastructure\FileSystem\CdnInterface::class);
        $cdn->method('generatePath')->willReturn('ws/plan1-fin.png'); $cdn->method('getUrl')->willReturn('https://cdn.example.test/ws/plan1-fin.png'); $cdn->method('getAdapterLookupKey')->willReturn('cdn');
        $artifacts = new \AgentWork\Application\MissionArtifacts($store, $access, $em, $this->createMock(\Shared\Infrastructure\FileSystem\PrivateStorageInterface::class),
            new \AgentWork\Infrastructure\OpenAi\AgentsClient(new \Symfony\Component\HttpClient\MockHttpClient(), 'test'), null, $cdn);
        $media = new MissionMedia($access, $this->createMock(ModelRegistry::class), $this->createMock(CostCalculator::class), $this->createMock(Dispatcher::class),
            $this->createMock(BillingService::class), $em, $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class),
            $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class), $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class),
            new \AgentWork\Infrastructure\Anthropic\Resources($store, $claude), $claude, null, $artifacts);

        // Pas encore publié par Anthropic : le veilleur le reprendra.
        $result = $media->execute($mission, MissionMedia::KEEP, ['path' => '/mnt/session/outputs/plan1-fin.png']);
        self::assertSame(['queued', 0.0], [json_decode($result['output'], true)['status'], $result['credits']]);
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op', ['name' => 'keep_output', 'result' => $result], $mission['id'], 'done');
        $media->watch($mission);
        self::assertTrue($media->waiting($mission));

        // Publié : il devient une image de la Bibliothèque, prise de ce travail, et l'Agent a son take_id.
        $published = [['id' => 'file_9', 'filename' => 'plan1-fin.png', 'downloadable' => true]];
        foreach ($store->list('operation', $mission['workspace_id'], $mission['id']) as $op) { $op['payload']['take_checked_at'] = 0; $store->save($op); }
        $media->watch($mission);
        self::assertFalse($media->waiting($mission));
        $take = array_values(array_filter($persisted, fn ($e) => $e instanceof \Ai\Domain\Entities\ImageEntity))[0];
        self::assertSame([$mission['id'], 4, 6], [$take->getMeta('agent_mission_id'), $take->getOutputFile()->getWidth()->value, $take->getOutputFile()->getHeight()->value]);
        self::assertStringContainsString((string) $take->getId() . ' (image) : prête', $store->list('command', $mission['workspace_id'], $mission['id'])[0]['payload']['text']);
        // Gardé deux fois, c'est la même prise ; et elle n'est pas relivrée à la fin.
        self::assertSame((string) $take->getId(), json_decode($media->execute($mission, MissionMedia::KEEP, ['path' => 'plan1-fin.png'])['output'], true)['take_id']);
        self::assertCount(1, array_filter($persisted, fn ($e) => $e instanceof \Ai\Domain\Entities\ImageEntity));
        self::assertSame([], $artifacts->capture($mission, ['id' => 'file_9', 'path' => 'plan1-fin.png', 'size_bytes' => strlen($png)]));

        try { $media->execute($mission, MissionMedia::KEEP, ['path' => '../etc/passwd']); self::fail(); }
        catch (MissionException $error) { self::assertSame('media_keep_path', $error->reason); }
    }

    public function testAMusicIsSentAtOnceCollectedByTheWatcherAndPaidOnceByTheWork(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $mission = $store->create('mission', (string) $workspace->getId(), (string) $user->getId(), 'm', ['credit_cap' => 100, 'tool_committed_credits' => 30.0], null, 'running');

        $track = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('find')->willReturnCallback(function ($class) use ($user, $workspace, &$track) { return match ($class) { UserEntity::class => $user, WorkspaceEntity::class => $workspace, AbstractLibraryItemEntity::class => $track, default => null }; });
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $grants = $this->createMock(ResourceAccessGrantRepositoryInterface::class); $grants->method('ofResource')->willReturn([]);
        $access = new MissionAccess($em, new AccessDecisionService($grants, new AccessResourceDescriptorFactory()), $membership, new ConnectionGrants($store, $em, $membership));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'cassette', 'type' => 'composition', 'enabled' => true, 'rates' => [['key' => 'cassette', 'unit' => 'second']], 'config' => ['params' => [['key' => 'duration']]]],
        ]]]);
        $billing = new BillingService($this->createMock(UsageWindowService::class), $this->createMock(ByokCreditEligibility::class), $this->createMock(EventDispatcherInterface::class));

        $music = $this->createMock(\Ai\Infrastructure\Services\FalAi\CompositionService::class);
        $music->method('units')->willReturn(15.0);
        $music->expects(self::once())->method('submit')->willReturn(['payload' => ['status_url' => 'https://queue.fal.run/x/status'], 'units' => null]);
        $response = new \Ai\Domain\Composition\CompositionResponse((new \Laminas\Diactoros\StreamFactory())->createStream('mp3'), new CreditCount(28.0), null, null, null);
        $music->method('collect')->willReturnOnConsecutiveCalls(null, $response);
        $compositions = $this->createMock(\Ai\Application\CommandHandlers\GenerateCompositionCommandHandler::class);
        $compositions->expects(self::once())->method('store')->willReturnCallback(function () use ($workspace, $user, &$track) {
            $file = $this->createMock(\File\Domain\Entities\FileEntity::class);
            $file->method('getExtension')->willReturn('mp3');
            $file->method('getUrl')->willReturn(new \File\Domain\ValueObjects\Url('https://cdn.example.test/musique.mp3'));
            $file->method('getSize')->willReturn(new \File\Domain\ValueObjects\Size(4096));
            return $track = new \Ai\Domain\Entities\CompositionEntity($workspace, $user, new Model('cassette'), new \Ai\Domain\ValueObjects\Title('Matin'),
                new \Ai\Domain\ValueObjects\CompositionDetails(), $file, null, null, new CreditCount(28.0));
        });
        $media = new MissionMedia($access, $registry, new CostCalculator($registry, ['cassette' => 2]), $this->createMock(Dispatcher::class), $billing, $em,
            $this->createMock(FileService::class), $store, $this->createMock(QueueItemSynchronizer::class), $music, $compositions);

        // 15 s à 2 crédits la seconde : 30 réservés, et l'Agent reprend la main aussitôt.
        $ask = ['model' => 'cassette', 'prompt' => 'Guitare douce du matin', 'params' => ['duration' => 15]];
        self::assertEqualsWithDelta(30.0, $media->estimate($mission, MissionMedia::MUSIC, $ask), 0.0001);
        $result = $media->execute($mission, MissionMedia::MUSIC, $ask, 'op-1');
        $sent = json_decode($result['output'], true);
        self::assertSame(['queued', 'audio'], [$sent['status'], $sent['kind']]);
        $store->create('operation', $mission['workspace_id'], $mission['owner_id'], 'op', ['name' => 'generate_music', 'result' => $result], $mission['id'], 'done');

        // fal compose encore : rien ne bouge.
        $media->watch($mission);
        self::assertTrue($media->waiting($mission));
        foreach ($store->all('operation', $mission['workspace_id'], $mission['id']) as $op) { $op['payload']['take_checked_at'] = 0; $store->save($op); }

        // La piste est prête : rangée, facturée 28 au travail, jamais à l'espace, et l'Agent reçoit son identifiant.
        $media->watch($mission);
        self::assertFalse($media->waiting($mission));
        self::assertTrue($track->hasMeta('paid_by_mission'));
        self::assertEquals(28, $store->get($mission['id'])['payload']['tool_committed_credits']);
        self::assertStringContainsString((string) $track->getId() . ' (audio) : prête, 28 crédits', $store->list('command', $mission['workspace_id'], $mission['id'])[0]['payload']['text']);

        // Déposée par l'identifiant de l'envoi comme par celui de la piste.
        $artifact = $media->deposit($mission, $sent['take_id'], 'musique.mp3');
        self::assertSame(['musique.mp3', 'audio', (string) $track->getId()], [$artifact['payload']['path'], $artifact['payload']['kind'], $artifact['payload']['library_item_id']]);
    }

    public function testAKeptFileReadsByItsNameInTheThread(): void
    {
        self::assertSame('Ranger « kpakpato_20s.mp4 » dans la Bibliothèque',
            \AgentWork\Application\ClaudeMissionRunner::toolLabel([], 'keep_output', ['path' => '/mnt/session/outputs/kpakpato_20s.mp4']));
        // The page tools come from the page, not the profile: they read by their label too (02/10).
        self::assertSame(['Lire la page', 'Écrire dans la page'], [
            \AgentWork\Application\ClaudeMissionRunner::toolLabel([], 'read_page'),
            \AgentWork\Application\ClaudeMissionRunner::toolLabel([], 'write_page'),
        ]);
    }
}
