<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\ChatModels;
use Assistant\Application\KnowledgeIndex;
use Assistant\Application\LearnerAssistant;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\ValueObjects\Role;

/**
 * The assistant of the learners (lot 7, PR 2): a member asks; the courses they may read are searched, never another
 * company's nor a draft; Claude answers from the extracts and cites them, or says it does not know; each question is
 * kept with what it cost; the day has a limit; the questions mixing several courses take the stronger model.
 */
final class AssistantTest extends AssistantTestCase
{
    public function testTheAnswerCitesItsSourcesAndIsKept(): void
    {
        $ours = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Sélectionnez le texte, puis cliquez sur le bouton G [2]. Rien de plus [9].');

        $asked = $this->request('POST', $this->path, $this->c->learner, ['question' => 'Comment mettre un texte en gras ?']);
        self::assertSame(201, $asked->getStatusCode(), (string) $asked->getBody());
        $question = $this->json($asked)['data'];
        self::assertSame('answered', $question['status']);
        self::assertSame('claude-haiku-5-5', $question['model']);
        self::assertSame('Sélectionnez le texte, puis cliquez sur le bouton G [1]. Rien de plus .', $question['answer'], 'renumbered, an unknown number dropped');
        self::assertCount(1, $question['sources']);
        self::assertSame($ours, $question['sources'][0]['course']);

        // What Claude was given: the prompt, the question, the extracts of our course only.
        $sent = $this->sentToClaude();
        self::assertCount(1, $sent);
        self::assertSame('claude-haiku-5-5', $sent[0]['model']);
        self::assertSame(['type' => 'disabled'], $sent[0]['thinking']);
        $systemText = is_array($sent[0]['system'])
            ? implode("\n", array_column($sent[0]['system'], 'text'))
            : (string) $sent[0]['system'];
        self::assertStringContainsString('INCONNU', $systemText);
        self::assertStringContainsString(self::BOLD, $sent[0]['messages'][0]['content']);

        $row = $this->connection()->fetchAssociative('SELECT status, model, input_tokens, output_tokens, cost_micro_usd FROM learner_question WHERE id = ?', [Uuid::fromString($question['id'])->getBytes()], [ParameterType::BINARY]);
        self::assertSame(['answered', 'claude-haiku-5-5', 1000, 200], [$row['status'], $row['model'], (int) $row['input_tokens'], (int) $row['output_tokens']]);
        self::assertSame(200, (int) $row['cost_micro_usd'], '1000 × 0.10 + 200 × 0.50 micro-dollars');

        $history = $this->json($this->request('GET', $this->path, $this->c->learner));
        self::assertSame([$question['id']], array_column($history['data'], 'id'));
        self::assertSame('claude-haiku-5-5', $history['data'][0]['model']);
        self::assertNull($history['left']);
        self::assertSame([], $this->json($this->request('GET', $this->path, $this->c->creator))['data'], 'one\'s own questions only');
    }

    public function testItSaysWhenItDoesNotKnowAndHoldsTheWordBack(): void
    {
        $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('INCONNU');
        $assistant = $this->service(LearnerAssistant::class);
        $courses = $assistant->readable($this->c->learner);
        $streamed = '';

        $question = $assistant->ask($this->c->workspace, $this->c->learner, $courses, 'Comment payer mes impôts ?', null, null, null, static function (string $text) use (&$streamed): void {
            $streamed .= $text;
        });
        self::assertSame(['unanswered', null, []], [$question['status'], $question['answer'], $question['sources']]);
        self::assertSame('', $streamed, 'the word never reaches the screen');

        $this->claudeSays('Cliquez sur G [1].');
        $question = $assistant->ask($this->c->workspace, $this->c->learner, $courses, 'Et le gras ?', null, null, null, static function (string $text) use (&$streamed): void {
            $streamed .= $text;
        });
        self::assertSame('Cliquez sur G [1].', $streamed, 'the answer, as written');
        self::assertSame('answered', $question['status']);

        // Nothing to read: nothing asked of Claude.
        $other = $this->company('autre');
        $before = count($this->sentToClaude());
        $nothing = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/assistant/questions", $other->learner, ['question' => 'Comment mettre en gras ?']))['data'];
        self::assertSame('unanswered', $nothing['status']);
        self::assertCount($before, $this->sentToClaude());
    }

    public function testTheAssistantReadsOnlyWhatThePersonMayRead(): void
    {
        $ours = $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->course($this->c, 'Le brouillon', 'Le mot de passe du coffre-fort est caché sous le clavier du bureau.', false);
        $other = $this->company('autre');
        $theirs = $this->course($other, 'Chez eux', 'Pour mettre en gras chez nous, appuyez sur F12 dans le logiciel maison.');
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Appuyez sur F12 [1].');

        $this->json($this->request('POST', "/api/workspaces/{$other->id()}/assistant/questions", $other->learner, ['question' => 'Comment mettre en gras ? Et le mot de passe du coffre ?']));
        $extracts = $this->sentToClaude()[0]['messages'][0]['content'];
        self::assertStringContainsString('F12', $extracts);
        self::assertStringNotContainsString('bouton G', $extracts, 'never another company');
        self::assertStringNotContainsString('coffre-fort', $extracts, 'never a draft');

        // Their course, their lesson, their question: refused or ignored here.
        self::assertSame(404, $this->request('POST', $this->path, $this->c->learner, ['question' => 'Gras ?', 'course' => $theirs])->getStatusCode());
        $theirLesson = $this->lessonOf($other, $theirs);
        self::assertSame(404, $this->request('POST', $this->path, $this->c->learner, ['question' => 'Gras ?', 'course' => $ours, 'lesson' => $theirLesson])->getStatusCode());
        $theirQuestion = $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assistant/questions", $other->learner))['data'][0]['id'];
        $this->claudeSays('Cliquez sur G [1].');
        $mine = $this->request('POST', $this->path, $this->c->learner, ['question' => 'Et le gras ?', 'follows' => $theirQuestion]);
        self::assertSame(201, $mine->getStatusCode(), (string) $mine->getBody());
        self::assertCount(1, $this->sentToClaude()[1]['messages'], 'not their exchange');
        self::assertContains($this->request('GET', $this->path, $other->owner)->getStatusCode(), [403, 404], 'another company\'s route');
    }

    public function testTheLimitsAndTheRefusals(): void
    {
        $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Cliquez sur G [1].');

        foreach (['empty' => '  ', 'too long' => str_repeat('a', 1001), 'a list' => ['a']] as $case => $question) {
            self::assertSame(422, $this->request('POST', $this->path, $this->c->learner, ['question' => $question])->getStatusCode(), $case);
        }
        // Unified credits govern learner assistant usage (no hardcoded daily question cap).
        for ($i = 0; $i < 2; $i++) {
            self::assertSame(201, $this->request('POST', $this->path, $this->c->learner, ['question' => "Le gras ? $i"])->getStatusCode());
        }
        self::assertNull($this->json($this->request('GET', $this->path, $this->c->learner))['left']);
        self::assertSame(201, $this->request('POST', $this->path, $this->c->creator, ['question' => 'Le gras ?'])->getStatusCode());

        $this->relayTo(self::$url, null);
        $off = $this->request('POST', $this->path, $this->c->owner, ['question' => 'Le gras ?']);
        self::assertSame([503, 'claude_unavailable'], [$off->getStatusCode(), $this->json($off)['code'] ?? null]);
        $this->relayTo(self::$url, self::KEY);

        // Dictation route is reachable by learners and validates missing audio cleanly.
        $missingAudio = $this->request('POST', "/api/workspaces/{$this->c->id()}/assistant/transcriptions", $this->c->learner, []);
        self::assertSame(400, $missingAudio->getStatusCode(), (string) $missingAudio->getBody());

        // The company as the entity manager holds it now: the requests cleared it.
        $workspace = $this->scope()->global(fn() => $this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->c->workspace->getId()));
        $workspace->removeSubscription();
        $this->em()->flush();
        $unpaid = $this->request('POST', $this->path, $this->c->owner, ['question' => 'Le gras ?']);
        self::assertSame([422, 'subscription_required'], [$unpaid->getStatusCode(), $this->json($unpaid)['code'] ?? null]);
        $unpaidDictation = $this->request('POST', "/api/workspaces/{$this->c->id()}/assistant/transcriptions", $this->c->learner, []);
        self::assertSame([402, 'credits_exhausted'], [$unpaidDictation->getStatusCode(), $this->json($unpaidDictation)['code'] ?? null]);
    }

    public function testAQuestionMixingThreeCoursesTakesTheStrongerModel(): void
    {
        foreach (['Word', 'Excel', 'Outlook'] as $software) {
            $this->course($this->c, "Le gras dans $software", "Dans $software, pour mettre un texte en gras, cliquez sur le bouton G du ruban.");
        }
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Partout, le bouton G [1] [2] [3].');

        $question = $this->json($this->request('POST', $this->path, $this->c->learner, ['question' => 'Comment mettre en gras dans Word, Excel et Outlook ?']))['data'];
        self::assertSame('claude-sonnet-5-5', $this->sentToClaude()[0]['model']);
        self::assertSame(['type' => 'between_tools'], $this->sentToClaude()[0]['thinking']);
        self::assertCount(3, $question['sources']);
    }

    public function testTheSuperAdminSetsTheModelsAndTheLimit(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();
        foreach (['a model of another kind' => ['model' => 'gpt-5'], 'a limit of 0' => ['daily_limit' => 0], 'too many' => ['daily_limit' => 501], 'not a number' => ['daily_limit' => 'trente']] as $case => $set) {
            self::assertSame(422, $this->request('POST', '/admin/api/options', $root, ['assistant' => $set])->getStatusCode(), $case);
        }
        self::assertSame(204, $this->request('POST', '/admin/api/options', $root, ['assistant' => ['model' => 'claude-sonnet-5-5', 'model_complex' => 'claude-opus-5-5', 'daily_limit' => '12']])->getStatusCode());
        self::assertSame(['model' => 'claude-sonnet-5-5', 'effort' => null, 'model_complex' => 'claude-opus-5-5', 'effort_complex' => null, 'daily_limit' => 12], $this->service(LearnerAssistant::class)->settings());
    }

    public function testEachChatRunsOnTheModelAndTheEffortOfTheBackOffice(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();
        self::assertSame(422, $this->request('POST', '/admin/api/options', $root, ['ai' => ['sop_effort' => 'beaucoup']])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/admin/api/options', $root, ['ai' => ['creator_model' => 'gpt-5']])->getStatusCode());
        $saved = $this->request('POST', '/admin/api/options', $root, [
            'ai' => ['creator_model' => 'auto', 'creator_effort' => 'auto', 'sop_model' => 'claude-opus-5-5', 'sop_effort' => 'high'],
            'assistant' => ['model' => 'claude-sonnet-5-5', 'effort' => 'low'],
        ]);
        self::assertSame(204, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame([null, null], $this->service(ChatModels::class)->of(ChatModels::CREATOR));

        $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Cliquez sur G [1].');
        $asked = $this->request('POST', $this->path, $this->c->learner, ['question' => 'Comment mettre en gras ?']);
        self::assertSame(201, $asked->getStatusCode(), (string) $asked->getBody());

        $base = "/api/workspaces/{$this->c->id()}/knowledge/sop";
        $sop = $this->json($this->request('POST', $base, $this->c->creator, ['title' => 'Notes de repas']))['data']['id'];
        $written = $this->request('POST', "$base/$sop/interview", $this->c->creator, ['message' => 'Écris la procédure']);
        self::assertSame(200, $written->getStatusCode(), (string) $written->getBody());

        self::assertSame(
            [['claude-sonnet-5-5', 'low'], ['claude-opus-5-5', 'high']],
            array_map(static fn(array $sent): array => [$sent['model'], $sent['output_config']['effort'] ?? null], $this->sentToClaude()),
        );
    }

    public function testCourseSummaryAndMultiTurnFollowUpsKeepContext(): void
    {
        $courseId = $this->course($this->c, 'Facturation Pro', 'Pour annuler une facture validée, ouvrez le menu Avoirs puis cliquez sur Émettre un avoir.');
        $lessonId = $this->lessonOf($this->c, $courseId);
        $this->service(KnowledgeIndex::class)->run();

        // 1. Deictic lesson summary question ("Résume cette leçon") receives the open lesson's chunks + course/lesson context.
        $this->claudeSays('Ouvrez **Avoirs** puis cliquez sur **Émettre un avoir** [1].');
        $q1Resp = $this->request('POST', $this->path, $this->c->learner, [
            'question' => 'Résume cette leçon',
            'course' => $courseId,
            'lesson' => $lessonId,
        ]);
        self::assertSame(201, $q1Resp->getStatusCode(), (string) $q1Resp->getBody());
        $q1 = $this->json($q1Resp)['data'];
        self::assertSame('answered', $q1['status']);
        self::assertStringContainsString('Facturation Pro', $this->sentToClaude()[0]['messages'][0]['content']);
        self::assertStringContainsString('Émettre un avoir', $this->sentToClaude()[0]['messages'][0]['content']);

        // 2. Second and third chained follow-ups keep multi-turn history (up to 4 prior turns).
        $this->claudeSays('Cliquez sur le menu Avoirs en haut à gauche [1].');
        $q2 = $this->json($this->request('POST', $this->path, $this->c->learner, [
            'question' => 'Où est ce menu ?',
            'course' => $courseId,
            'lesson' => $lessonId,
            'follows' => $q1['id'],
        ]))['data'];
        self::assertSame('answered', $q2['status']);

        $this->claudeSays('Puis validez votre avoir [1].');
        $q3 = $this->json($this->request('POST', $this->path, $this->c->learner, [
            'question' => 'Et ensuite ?',
            'course' => $courseId,
            'lesson' => $lessonId,
            'follows' => $q2['id'],
        ]))['data'];
        self::assertSame('answered', $q3['status']);
        // 2 prior user/assistant pairs (4 messages) + current user turn = 5 messages sent to Claude.
        self::assertCount(5, $this->sentToClaude()[2]['messages']);
    }

    public function testLearnerLiveVoiceEndpointsAreScopedAndPersistHistory(): void
    {
        $courseId = $this->course($this->c, 'Tableaux Word', 'Cliquez sur Insertion puis Tableau pour créer un tableau.');
        $lessonId = $this->lessonOf($this->c, $courseId);
        $this->service(KnowledgeIndex::class)->run();

        // 1. Voice tool `search_courses` returns extracts & sources for the learner's readable courses.
        $toolResp = $this->request('POST', "/api/workspaces/{$this->c->id()}/assistant/voice/tools", $this->c->learner, [
            'call_id' => 'call_voice_1',
            'name' => 'search_courses',
            'arguments' => json_encode(['query' => 'créer un tableau']),
            'course' => $courseId,
            'lesson' => $lessonId,
        ]);
        self::assertSame(200, $toolResp->getStatusCode(), (string) $toolResp->getBody());
        $toolData = $this->json($toolResp);
        self::assertSame('done', $toolData['tool_call']['status']);
        self::assertNotEmpty($toolData['tool_call']['result']['sources']);
        self::assertSame($courseId, $toolData['tool_call']['result']['sources'][0]['course']);

        // 2. Creator tools are strictly rejected on the learner voice endpoint.
        $blocked = $this->request('POST', "/api/workspaces/{$this->c->id()}/assistant/voice/tools", $this->c->learner, [
            'call_id' => 'call_bad',
            'name' => 'write_document',
            'arguments' => '{}',
        ]);
        self::assertSame(400, $blocked->getStatusCode(), (string) $blocked->getBody());

        // 3. Spoken exchange persists into learner_question history.
        $savedResp = $this->request('POST', "/api/workspaces/{$this->c->id()}/assistant/voice/items", $this->c->learner, [
            'role' => 'assistant',
            'question' => 'Comment insérer un tableau ?',
            'text' => 'Ouvrez Insertion puis cliquez sur Tableau.',
            'sources' => $toolData['tool_call']['result']['sources'],
            'course' => $courseId,
            'lesson' => $lessonId,
        ]);
        self::assertSame(201, $savedResp->getStatusCode(), (string) $savedResp->getBody());
        $saved = $this->json($savedResp);
        self::assertSame('Comment insérer un tableau ?', $saved['item']['question']);
        self::assertSame('Ouvrez Insertion puis cliquez sur Tableau.', $saved['item']['answer']);
        self::assertNotEmpty($saved['item']['sources']);
        self::assertCount(count($toolData['tool_call']['result']['sources']), $saved['item']['sources']);

        $history = $this->json($this->request('GET', $this->path, $this->c->learner));
        self::assertSame([$saved['item']['id']], array_column($history['data'], 'id'));
    }
}
