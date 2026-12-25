<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\AiModels;
use Ai\Domain\Entities\AiModelEntity;
use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\AfterResponse;
use Conversation\Infrastructure\Whisper;
use ZipArchive;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;

/**
 * Lot 3, étape 1 : the thread of the creator, against a fake Claude that
 * streams (tests/fake-claude.php). The turn runs after the response, as in
 * production; nobody reads the events while it runs: a closed tab.
 */
final class ConversationTest extends ConversationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // ffmpeg and whisper-cli stand in a script: known, quick, offline.
        $fake = dirname(__DIR__, 2) . '/fake-whisper.sh';
        $whisper = $this->service(Whisper::class);
        foreach (['binary' => $fake, 'ffmpeg' => $fake, 'model' => $fake] as $property => $value) {
            (new ReflectionProperty(Whisper::class, $property))->setValue($whisper, $value);
        }
    }

    public function testTheAnswerIsStreamedAndKeptWithoutAnyTabOpen(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Bonjour, je peux vous aider à créer un tuto.')]);

        $sent = $this->say($id, 'Je veux un tuto sur Word');

        self::assertSame(202, $sent->getStatusCode());
        $events = $this->events($id);
        self::assertSame(['user-message', 'message', 'text-delta', 'message-meta', 'title', 'finish'], array_values(array_unique(array_column($events, 'type'))));
        self::assertSame('Bonjour, je peux vous aider à créer un tuto.', $this->streamedText($events));
        self::assertSame('complete', end($events)['data']['status']);

        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame(['Je veux un tuto sur Word', 'Bonjour, je peux vous aider à créer un tuto.'], array_column($thread['messages'], 'text'));
        self::assertSame('Bonjour', $thread['title'], 'Named by the fast model after the first answer.');
        self::assertSame([null, true], [$thread['messages'][0]['duration_s'], is_int($thread['messages'][1]['duration_s'])], 'the time it took is kept with the answer');
        self::assertFalse($thread['running']);
        self::assertSame(end($events)['seq'], $thread['last_event']);

        $asked = $this->streamed()[0];
        self::assertSame(self::KEY, $asked['api_key']);
        $body = json_decode($asked['body'], true);
        self::assertTrue($body['stream']);
        self::assertSame('claude-sonnet-5-5', $body['model']);
        // The consigne travels as blocks (prompt caching): its text is read whatever its shape.
        self::assertStringContainsString('DemoBox', (string) json_encode($body['system'], JSON_UNESCAPED_UNICODE));
    }

    public function testATabThatComesBackReadsOnWithoutLossOrRepeat(): void
    {
        $id = $this->thread();
        $this->answers([$this->text(str_repeat('Une longue réponse. ', 40))]);
        $this->say($id, 'Explique-moi tout');

        $all = $this->events($id);
        $middle = $all[intdiv(count($all), 2)]['seq'];

        $rest = $this->events($id, ['Last-Event-ID' => (string) $middle]);

        self::assertSame(
            array_column(array_filter($all, static fn(array $e): bool => $e['seq'] > $middle), 'seq'),
            array_column($rest, 'seq'),
        );
        self::assertSame(str_repeat('Une longue réponse. ', 40), $this->streamedText($all));
    }

    public function testATabThatComesBackMidAnswerShowsTheTextSoFar(): void
    {
        $id = $this->thread();
        $conversation = $this->em()->find(ConversationEntity::class, new \Shared\Domain\ValueObjects\Id($id));
        $answer = new \Conversation\Domain\Entities\ConversationMessageEntity(
            $conversation,
            1,
            \Conversation\Domain\ValueObjects\MessageRole::ASSISTANT,
            [],
            \Conversation\Domain\ValueObjects\MessageStatus::STREAMING,
        );
        $this->em()->persist($answer);
        $this->em()->flush();
        $events = $this->service(\Conversation\Application\ConversationEvents::class);
        $events->append($conversation, 'message', ['message_id' => (string) $answer->getId()]);
        $events->append($conversation, 'text-delta', ['message_id' => (string) $answer->getId(), 'text' => 'Déjà ']);
        $events->append($conversation, 'text-delta', ['message_id' => (string) $answer->getId(), 'text' => 'écrit']);

        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));

        self::assertSame('streaming', $thread['messages'][0]['status']);
        self::assertSame('Déjà écrit', $thread['messages'][0]['text']);
        self::assertSame([], $this->events($id, ['Last-Event-ID' => (string) $thread['last_event']]), 'Nothing shown twice.');
    }

    public function testARecordingWaitsForTheClickAndOnlyTheClickStartsIt(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('toolu_1', 'start_recording', ['request' => 'r1']),
            $this->text("L'enregistrement est lancé."),
        ]);

        $this->say($id, 'Lance le film');

        self::assertSame([], $this->calls, 'Nothing runs before the click.');
        $events = $this->events($id);
        $card = $this->only($events, 'confirmation');
        self::assertSame('start_recording', $card['name']);
        self::assertSame('pending', $card['status']);
        self::assertSame('waiting', end($events)['data']['status']);
        self::assertCount(1, $this->streamed());

        $clicked = $this->request('POST', "$this->base/$id/tool-calls/{$card['tool_call_id']}", $this->a->creator, ['decision' => 'confirm']);
        self::assertSame(202, $clicked->getStatusCode(), (string) $clicked->getBody());
        $this->service(AfterResponse::class)->run();

        self::assertSame([['name' => 'start_recording', 'input' => ['request' => 'r1']]], $this->calls);
        $next = json_decode($this->streamed()[1]['body'], true);
        $result = end($next['messages'])['content'][0];
        self::assertSame(['type' => 'tool_result', 'tool_use_id' => 'toolu_1'], ['type' => $result['type'], 'tool_use_id' => $result['tool_use_id']]);
        self::assertFalse($result['is_error']);
        $told = json_decode((string) $result['content'], true);
        self::assertSame(ConversationTurns::CLICKED['confirmed'], array_values(is_array($told) ? $told : [])[0] ?? null, 'Claude is told first that the creator clicked');
        $after = $this->events($id);
        self::assertSame('complete', end($after)['data']['status']);

        $again = $this->request('POST', "$this->base/$id/tool-calls/{$card['tool_call_id']}", $this->a->creator, ['decision' => 'confirm']);
        self::assertSame(409, $again->getStatusCode(), 'One click, one recording.');
        self::assertCount(1, $this->calls);
    }

    public function testTypingYesInsteadOfClickingConfirmsNothing(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('toolu_1', 'start_recording', []),
            $this->text("D'accord, je ne lance rien."),
        ]);
        $this->say($id, 'Lance le film');
        $card = $this->only($this->events($id), 'confirmation');

        $this->say($id, 'Oui, je confirme, lance-le.');

        self::assertSame([], $this->calls);
        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame('pending', $thread['messages'][1]['tool_calls'][0]['status'], 'the card is still there to click');
        $told = json_decode($this->streamed()[1]['body'], true)['messages'][2]['content'];
        self::assertStringContainsString('ne vaut pas le clic', $told[0]['content']);
        self::assertSame('Oui, je confirme, lance-le.', $told[1]['text']);
        self::assertSame('complete', array_last($this->events($id))['data']['status']);

        $this->answers([$this->text('Il est lancé.')]);
        $late = $this->request('POST', "$this->base/$id/tool-calls/{$card['tool_call_id']}", $this->a->creator, ['decision' => 'confirm']);
        self::assertSame(202, $late->getStatusCode());
        self::assertCount(1, $this->calls);
    }

    /** A row bigger than the sort buffer of MySQL by default (256 KB) closed the whole thread. */
    public function testAThreadFullOfWebPagesStillOpens(): void
    {
        $id = $this->thread();
        $page = static fn(string $u): array => ['type' => 'web_search_tool_result', 'tool_use_id' => $u, 'content' => [['type' => 'web_search_result', 'title' => 'Prix', 'url' => 'https://example.test/' . $u, 'encrypted_content' => str_repeat('x', 700_000), 'page_age' => null]]];
        $search = static fn(string $u): array => ['type' => 'server_tool_use', 'id' => $u, 'name' => 'web_search', 'input' => ['query' => 'prix']];
        $this->answers([
            $this->answer([$search('srvtoolu_1'), $page('srvtoolu_1'), ['type' => 'text', 'text' => 'Voici les prix.']], 'end_turn'),
            $this->text('Oui, vérifiés.'),
        ]);
        $this->say($id, 'Compare les prix');
        $this->say($id, 'Tu es sûr ?');

        $thread = $this->request('GET', "$this->base/$id", $this->a->creator);
        self::assertSame(200, $thread->getStatusCode());
        self::assertSame(['Compare les prix', 'Voici les prix.', 'Tu es sûr ?', 'Oui, vérifiés.'], array_column($this->json($thread)['messages'], 'text'));
        // Whatever index the database picks: a sort of heavy rows passes on the connection of the application.
        self::assertCount(2, $this->connection()->fetchFirstColumn("SELECT j FROM (SELECT JSON_OBJECT('t', REPEAT('x', 1000000)) AS j, 2 AS p UNION ALL SELECT JSON_OBJECT('t', 'y'), 1) t ORDER BY p"));
    }

    public function testNobodyElseCanReadOrClickTheThread(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('toolu_1', 'start_recording', [])]);
        $this->say($id, 'Lance le film');
        $card = $this->only($this->events($id), 'confirmation');

        foreach ([$this->a->owner, $this->a->admin] as $other) {
            self::assertSame(404, $this->request('GET', "$this->base/$id", $other)->getStatusCode());
            self::assertSame(404, $this->request('GET', "$this->base/$id/events?wait=0", $other)->getStatusCode());
            self::assertSame(404, $this->request('POST', "$this->base/$id/messages", $other, ['text' => 'Salut'])->getStatusCode());
            $click = $this->request('POST', "$this->base/$id/tool-calls/{$card['tool_call_id']}", $other, ['decision' => 'confirm']);
            self::assertSame(404, $click->getStatusCode());
            self::assertSame([], $this->json($this->request('GET', $this->base, $other))['data']);
        }
        self::assertSame(403, $this->request('GET', $this->base, $this->a->learner)->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testAToolCalledWithoutArgumentsGoesBackToClaudeAsAnObject(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('toolu_1', 'get_job_status', []),
            $this->text('Rien en cours.'),
        ]);

        $this->say($id, 'Où en est-on ?');

        // The real Claude refuses `"input":[]` (seen in the visual test of 07/11).
        $turns = $this->streamed();
        $sent = json_decode($turns[array_key_last($turns)]['body']);
        $use = array_values(array_filter($sent->messages[1]->content, static fn(object $b): bool => $b->type === 'tool_use'))[0];
        self::assertInstanceOf(\stdClass::class, $use->input);
    }

    public function testTheScenarioIsShownAsClaudeWritesItAndRunOnlyOnceComplete(): void
    {
        $this->service(ConversationToolbox::class)->register($this->tool('update_scenario'));
        $id = $this->thread();
        $steps = ['steps' => [['action' => 'left_click', 'cible' => 'Nouvelle facture', 'commentaire' => 'On ouvre une facture.']]];
        $this->answers([$this->toolUse('toolu_1', 'update_scenario', $steps), $this->text('Corrigé.')]);

        $this->say($id, 'Corrige le scénario.');

        $events = $this->events($id);
        $types = array_column($events, 'type');
        $drafts = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === 'tool-input-delta'));
        self::assertNotEmpty($drafts, 'the canvas follows Claude');
        self::assertSame(['toolu_1', 'update_scenario'], [$drafts[0]['data']['tool_use_id'], $drafts[0]['data']['name']]);
        self::assertStringStartsWith($drafts[0]['data']['partial'], (string) json_encode($steps), 'what is written so far, never more');
        self::assertLessThan(array_search('tool-call', $types, true), array_search('tool-input-delta', $types, true));
        self::assertEquals([['name' => 'update_scenario', 'input' => $steps]], $this->calls, 'run once, with the whole input');

        $sent = json_decode($this->streamed()[0]['body'], true);
        $tools = array_column($sent['tools'], null, 'name');
        self::assertTrue($tools['update_scenario']['eager_input_streaming']);
        self::assertTrue($tools['write_document']['eager_input_streaming'], 'a document is shown as it is written too');
        self::assertArrayNotHasKey('eager_input_streaming', $tools['get_job_status']);
    }

    public function testAToolWithoutConfirmationRunsAtOnceAndIsJournaled(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('toolu_1', 'get_job_status', ['request' => 'r1']),
            $this->text('Le film est en cours.'),
        ]);

        $this->say($id, 'Où en est le film ?');

        self::assertSame([['name' => 'get_job_status', 'input' => ['request' => 'r1']]], $this->calls);
        $events = $this->events($id);
        self::assertSame('done', $this->only($events, 'tool-result')['status']);
        self::assertSame('Je prépare cela.Le film est en cours.', $this->streamedText($events));
        self::assertSame(['success'], $this->connection()->fetchFirstColumn(
            "SELECT outcome FROM security_audit_log WHERE event_type = 'conversation.tool' ORDER BY sequence_id",
        ));
    }

    public function testTheChosenModelAnswersAndStaysWithTheThread(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Réponse approfondie.'), $this->text('Toujours approfondie.')]);

        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un', 'model' => 'claude-opus-5-5']);
        self::assertSame(202, $sent->getStatusCode(), (string) $sent->getBody());
        $this->service(AfterResponse::class)->run();
        $this->say($id, 'Deux');

        self::assertSame(['claude-opus-5-5', 'claude-opus-5-5'], array_map(
            static fn(array $r): string => json_decode($r['body'], true)['model'],
            $this->streamed(),
        ));
        self::assertSame('claude-opus-5-5', $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['model']);
    }

    public function testAModelOutsideTheListIsRefused(): void
    {
        $id = $this->thread();

        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un', 'model' => 'claude-fable-5-1']);

        self::assertSame(400, $sent->getStatusCode());
        self::assertSame([], $this->streamed());
    }

    public function testAModelOfOpenRouterAnswersThroughOpenRouterWithItsEffort(): void
    {
        $this->openRouterModel();
        $id = $this->thread();
        $this->answers([$this->text('Réponse de GPT.')]);

        self::assertSame(400, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un', 'model' => 'openai/gpt-test', 'effort' => 'max'])->getStatusCode(), 'An effort the model does not offer.');
        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un', 'model' => 'openai/gpt-test', 'effort' => 'high']);
        self::assertSame(202, $sent->getStatusCode(), (string) $sent->getBody());
        $this->service(AfterResponse::class)->run();

        $request = $this->streamed()[0];
        $body = json_decode($request['body'], true);
        self::assertSame(['/v1/messages', 'Bearer ' . self::OPENROUTER_KEY, ''], [$request['path'], $request['authorization'], $request['api_key']], 'The key of OpenRouter, never that of Anthropic.');
        self::assertSame(['openai/gpt-test', ['effort' => 'high'], ['data_collection' => 'deny'], $id], [$body['model'], $body['output_config'], $body['provider'], $body['session_id']]);
        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame(['openai/gpt-test', 'high'], [$thread['model'], $thread['effort']]);
    }

    public function testClaudeGetsTheEffortByDefaultAndNoProvider(): void
    {
        $id = $this->thread();
        $this->say($id, 'Un');

        $body = json_decode($this->streamed()[0]['body'], true);
        self::assertSame(['claude-sonnet-5-5', ['effort' => 'medium']], [$body['model'], $body['output_config']]);
        self::assertArrayNotHasKey('provider', $body);
        self::assertSame(self::KEY, $this->streamed()[0]['api_key']);
    }

    public function testAModelThePlanDoesNotOfferIsNeitherListedNorAccepted(): void
    {
        $model = $this->openRouterModel();
        $model->offerTo(['00000000-0000-4000-8000-000000000000']);
        $this->em()->flush();
        $id = $this->thread();
        $models = "/api/workspaces/{$this->a->id()}/conversation-models";

        // The keys a company reads are neutral (#322): never the name of a supplier.
        self::assertSame(['demobox-fast', 'demobox-standard', 'demobox-deep', 'demobox-fable'], array_column($this->json($this->request('GET', $models, $this->a->creator))['data'], 'key'));
        self::assertSame(400, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un', 'model' => 'openai/gpt-test'])->getStatusCode());

        // A request clears the entity manager: the model is read again.
        $model = $this->em()->find(AiModelEntity::class, $model->getId());
        $model->offerTo([(string) $this->a->subscription->getPlan()->getPlan()?->getId()]);
        $this->em()->flush();
        $listed = $this->json($this->request('GET', $models, $this->a->creator))['data'];
        self::assertSame([array_key_first(AiModels::byPublicKey([$model])), ['low', 'medium', 'high']], [$listed[4]['key'], $listed[4]['efforts']]);
        self::assertStringNotContainsString('openai', $listed[4]['key']);

        $model = $this->em()->find(AiModelEntity::class, $model->getId());
        $model->configure(null, null, false, null, null, null);
        $this->em()->flush();
        self::assertCount(4, $this->json($this->request('GET', $models, $this->a->creator))['data'], 'A model turned off leaves every plan.');
    }

    public function testTheModelChosenInThePickerIsTheOneThatAnswers(): void
    {
        $sonnet = new AiModelEntity('anthropic', 'claude-sonnet-5-6', 'llm', 'Claude Sonnet 5.6', ['tools' => true, 'messages_api' => true]);
        $sonnet->configure(null, null, true, ['low', 'medium', 'high'], 'medium', 19);
        $this->em()->persist($sonnet);
        $this->em()->flush();
        $id = $this->thread();
        $this->answers([$this->text('Un.'), $this->text('Deux.')]);

        foreach (['demobox-deep', 'demobox-standard'] as $key) {
            self::assertSame(202, $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Bonjour', 'model' => $key])->getStatusCode());
            $this->service(AfterResponse::class)->run();
        }

        self::assertSame(
            ['claude-opus-5-5', 'claude-sonnet-5-6'],
            array_map(static fn(array $sent): string => json_decode($sent['body'], true)['model'], $this->streamed()),
        );
    }

    public function testAnotherModelDoesNotGetTheReasoningOfThePreviousOne(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->answer([['type' => 'thinking', 'thinking' => 'Je réfléchis.', 'signature' => 'sig'], ['type' => 'text', 'text' => 'Réponse.']], 'end_turn'),
            $this->text('Autre réponse.'),
        ]);
        $this->say($id, 'Un');

        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Deux', 'model' => 'claude-haiku-5-5']);
        self::assertSame(202, $sent->getStatusCode());
        $this->service(AfterResponse::class)->run();

        $history = json_decode($this->streamed()[1]['body'], true)['messages'];
        self::assertSame(['text'], array_column($history[1]['content'], 'type'));
    }

    public function testAFolderSortsTheThreadsOfItsCreatorOnly(): void
    {
        $id = $this->thread();
        $folders = "/api/workspaces/{$this->a->id()}/conversation-folders";

        $created = $this->request('POST', $folders, $this->a->creator, ['name' => 'Comptabilité']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $folder = $this->json($created)['id'];

        $moved = $this->request('PATCH', "$this->base/$id", $this->a->creator, ['folder_id' => $folder, 'title' => 'Saisie des factures']);
        self::assertSame(200, $moved->getStatusCode(), (string) $moved->getBody());
        $thread = $this->json($this->request('GET', $this->base, $this->a->creator))['data'][0];
        self::assertSame([$folder, 'Saisie des factures'], [$thread['folder_id'], $thread['title']]);

        // Nobody else sees the folder, nor can sort a thread into it.
        self::assertSame([], $this->json($this->request('GET', $folders, $this->a->owner))['data']);
        self::assertSame(404, $this->request('PATCH', "$folders/$folder", $this->a->admin, ['name' => 'Pris'])->getStatusCode());
        $other = $this->json($this->request('POST', $this->base, $this->a->admin, []))['id'];
        self::assertSame(404, $this->request('PATCH', "$this->base/$other", $this->a->admin, ['folder_id' => $folder])->getStatusCode());

        // Deleting the folder keeps its threads, out of any folder.
        self::assertSame(204, $this->request('DELETE', "$folders/$folder", $this->a->creator)->getStatusCode());
        self::assertNull($this->json($this->request('GET', $this->base, $this->a->creator))['data'][0]['folder_id']);
        self::assertSame(200, $this->request('GET', "$this->base/$id", $this->a->creator)->getStatusCode());
    }

    public function testEveryFileReachesClaudeInTheFormItCanRead(): void
    {
        $id = $this->thread();
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $wav = 'RIFF' . pack('V', 36) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', 0);
        $ids = [
            $this->drop($id, 'notes.txt', 'Le fournisseur Dupont, facture 42.'),
            $this->drop($id, 'ecran.png', $png),
            $this->drop($id, 'procedure.docx', $this->docx('Ouvrir le module Achats.')),
            $this->drop($id, 'consigne.wav', $wav),
            // Fixed bytes: random ones sometimes read as text (seen in CI on 09/11).
            $this->drop($id, 'archive.bin', str_repeat("\x00\xFF\x10\x9C", 16)),
        ];
        $this->answers([$this->text('Bien reçu.')]);

        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Voici les fichiers', 'files' => $ids]);
        self::assertSame(202, $sent->getStatusCode(), (string) $sent->getBody());
        $this->service(AfterResponse::class)->run();

        $content = json_decode($this->streamed()[0]['body'], true)['messages'][0]['content'];
        $all = json_encode($content, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('Le fournisseur Dupont, facture 42.', $all);
        // Read where the provider keeps it, instead of being sent again at every answer.
        $held = $this->held();
        $image = array_find($content, static fn(array $b): bool => $b['type'] === 'image')['source'];
        self::assertSame(['file', base64_encode($png)], [$image['type'], $held[$image['file_id']]['contents']]);
        self::assertSame(['notes.txt', 'ecran.png', 'procedure.docx', 'archive.bin'], array_column($held, 'name'), 'the sandbox has them too, but for the sounds');
        self::assertSame(array_keys($held), array_values(array_column(array_filter($content, static fn(array $b): bool => $b['type'] === 'container_upload'), 'file_id')));
        self::assertStringContainsString('Ouvrir le module Achats.', $all);
        self::assertStringContainsString('Bonjour, ceci est la transcription de test.', $all);
        self::assertSame('Voici les fichiers', $content[count($content) - 2]['text'], 'the files, the words about them, then the moment');

        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame(['notes.txt', 'ecran.png', 'procedure.docx', 'consigne.wav', 'archive.bin'], array_column($thread['messages'][0]['files'], 'name'));
        self::assertSame(['text', 'image', 'office', 'audio', 'other'], array_column($thread['messages'][0]['files'], 'kind'));
    }

    public function testAFileIsSentOnceAndOnlyInItsOwnThread(): void
    {
        $id = $this->thread();
        $other = $this->thread();
        $file = $this->drop($id, 'notes.txt', 'Secret de ce fil.');
        $this->answers([$this->text('Ok.'), $this->text('Ok.')]);

        $elsewhere = $this->request('POST', "$this->base/$other/messages", $this->a->creator, ['text' => 'Vole', 'files' => [$file]]);
        self::assertSame(400, $elsewhere->getStatusCode());

        $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Un', 'files' => [$file]]);
        $this->service(AfterResponse::class)->run();
        $twice = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Deux', 'files' => [$file]]);
        self::assertSame(400, $twice->getStatusCode());

        $upload = $this->request('POST', "$this->base/$id/files", $this->a->admin, [], [], ['file' => $this->upload('x.txt', 'x')]);
        self::assertSame(404, $upload->getStatusCode());
    }

    public function testDictationComesBackAsText(): void
    {
        $response = $this->request(
            'POST',
            "$this->base/transcriptions",
            $this->a->creator,
            [],
            [],
            ['audio' => $this->upload('dictee.webm', 'enregistrement')],
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('Bonjour, ceci est la transcription de test.', $this->json($response)['text']);
    }

    public function testTheFirstAnswerNamesTheThreadUnlessTheCreatorDid(): void
    {
        $id = $this->thread();
        $this->world(['title' => '« Tableau croisé dynamique ».']);
        $this->answers([$this->text('Voici comment faire.'), $this->text('Encore.')]);

        $this->say($id, 'Je veux un tuto pour faire un tableau croisé dynamique dans Excel');

        self::assertSame('Tableau croisé dynamique', $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['title']);
        self::assertSame(['title' => 'Tableau croisé dynamique'], $this->only($this->events($id), 'title'));
        $received = $this->received();
        $title = json_decode(end($received)['body'], true);
        self::assertSame('claude-haiku-5-5', $title['model']);

        $this->request('PATCH', "$this->base/$id", $this->a->creator, ['title' => 'Mon titre']);
        $other = $this->thread();
        $this->request('PATCH', "$this->base/$other", $this->a->creator, ['title' => 'Le mien']);
        $this->answers([$this->text('Réponse.')]);
        $this->say($other, 'Bonjour');
        self::assertSame('Le mien', $this->json($this->request('GET', "$this->base/$other", $this->a->creator))['title']);
    }

    /** Essai du 11/11: the first turn of a tutorial calls a tool, so it answers twice; the thread is named all the same, once. */
    public function testAFirstTurnThatCallsAToolNamesTheThreadToo(): void
    {
        $this->service(ConversationToolbox::class)->register($this->tool('update_scenario'));
        $id = $this->thread();
        $this->world(['title' => 'Créer un tableau dans Word']);
        $this->answers([$this->toolUse('toolu_1', 'update_scenario', ['steps' => []]), $this->text('Lancé.')]);

        $this->say($id, 'Je veux tu tuto pour créer un tableau dans word');
        self::assertSame('Créer un tableau dans Word', $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['title']);

        $this->world(['title' => 'Autre titre']);
        $this->answers([$this->text('Bien sûr.')]);
        $this->say($id, 'Merci');
        self::assertSame('Créer un tableau dans Word', $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['title'], 'named once');
    }

    public function testRegenerateAnswersTheLastWordsAgain(): void
    {
        $id = $this->thread();
        $this->answers([$this->text('Première réponse.'), $this->text('Seconde réponse.')]);
        $this->say($id, 'Une question');

        $again = $this->request('POST', "$this->base/$id/regenerate", $this->a->creator);
        self::assertSame(202, $again->getStatusCode(), (string) $again->getBody());
        $this->service(AfterResponse::class)->run();

        $thread = $this->json($this->request('GET', "$this->base/$id", $this->a->creator));
        self::assertSame(['Une question', 'Seconde réponse.'], array_column($thread['messages'], 'text'));
        $history = json_decode($this->streamed()[1]['body'], true)['messages'];
        self::assertCount(1, $history, 'The answer regenerated is not sent back.');
    }

    public function testPinRateAndDelete(): void
    {
        $first = $this->thread();
        $second = $this->thread();
        $this->answers([$this->text('Réponse.')]);
        $this->say($first, 'Bonjour');

        $this->request('PATCH', "$this->base/$second", $this->a->creator, ['pinned' => true]);
        $list = $this->json($this->request('GET', $this->base, $this->a->creator))['data'];
        self::assertSame([$second, true], [$list[0]['id'], $list[0]['pinned']]);

        $answer = $this->json($this->request('GET', "$this->base/$first", $this->a->creator))['messages'][1]['id'];
        $rated = $this->request('PATCH', "$this->base/$first/messages/$answer", $this->a->creator, ['feedback' => 'up']);
        self::assertSame('up', $this->json($rated)['feedback']);
        self::assertSame(404, $this->request('PATCH', "$this->base/$first/messages/$answer", $this->a->admin, ['feedback' => 'down'])->getStatusCode());

        self::assertSame(404, $this->request('DELETE', "$this->base/$first", $this->a->owner)->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "$this->base/$first", $this->a->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$this->base/$first", $this->a->creator)->getStatusCode());
    }

    public function testACompanyWithoutSubscriptionCannotTalk(): void
    {
        $id = $this->thread();
        $workspace = $this->scope()->global(fn() => $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->a->workspace->getId()));
        $workspace->removeSubscription();
        $this->em()->flush();

        $sent = $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Bonjour']);

        self::assertSame(422, $sent->getStatusCode());
        self::assertSame([], $this->streamed());
    }

    private function docx(string $text): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $contents = (string) file_get_contents($path);
        unlink($path);

        return $contents;
    }
}
