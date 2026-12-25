<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Domain\Entities\TrainingRequestEntity;
use Conversation\Application\AppApiPolicy;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use Easy\Router\Mapper\AttributeMapper;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The real tools of the thread: one request per thread, in its company, by
 * its creator. Validating and recording wait for a click; correcting and
 * rehearsing do not. The agent's news reach the thread without Claude.
 */
final class ConversationToolsTest extends AgentTestCase
{
    private const STEPS = [
        ['action' => 'left_click', 'cible' => 'Bouton « Nouvelle facture »'],
        ['action' => 'type', 'cible' => 'Champ « Client »', 'valeur' => 'Diallo SARL'],
    ];

    private string $thread;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->paired()['token'];
        $this->thread = $this->newThread($this->c->creator);
    }

    public function testTheSixToolsAreThereAndOnlyValidatingAndRecordingWaitForAClick(): void
    {
        $toolbox = $this->service(ConversationToolbox::class);
        $names = array_column($toolbox->definitions(sandbox: true), 'name');

        foreach (['create_training_request', 'get_job_status', 'update_scenario', 'start_rehearsal', 'validate_scenario', 'start_recording'] as $tool) {
            self::assertContains($tool, $names);
        }
        self::assertSame(count(ConversationModuleBootstrapper::TOOLS), count(array_unique($names)));
        self::assertTrue($toolbox->needsConfirmation('validate_scenario'));
        self::assertTrue($toolbox->needsConfirmation('start_recording'));
        self::assertFalse($toolbox->needsConfirmation('update_scenario'), 'a correction is rehearsed without a click');
        self::assertFalse($toolbox->needsConfirmation('start_rehearsal'));
        self::assertFalse($toolbox->needsConfirmation('create_training_request'));
    }

    public function testTheInstructionsAndTheToolsOnlyNameToolsThatExist(): void
    {
        $tools = $this->service(ConversationToolbox::class)->definitions(sandbox: true);
        $names = array_column($tools, 'name');
        $dir = dirname(__DIR__, 3);
        $prompts = implode("\n", array_map(static fn(string $f): string => (string) file_get_contents("$dir/resources/prompts/$f.md"), ['createur', 'createur-bac-a-sable', 'delegue', 'relecture']));
        preg_match_all('/`([a-z0-9]+(?:_[a-z0-9]+)+)`/', $prompts, $said);
        self::assertSame([], array_values(array_diff($said[1], $names, ['code_execution', 'web_search', 'web_fetch', ConversationToolbox::SEARCH])));

        // A tool nobody is offered is dead code: it goes, as the first engine of films did.
        $dead = [];
        foreach (glob("$dir/src/Conversation/Application/Tools/*Tool.php") ?: [] as $file) {
            preg_match("/function name\\(\\): string\\s*\\{\\s*return '([a-z0-9_]+)'/", (string) file_get_contents($file), $match);
            if (isset($match[1]) && !in_array($match[1], $names, true)) {
                $dead[] = $match[1];
            }
        }
        self::assertSame([], $dead);
        self::assertSame(0, preg_match('/\b(?:search_style_references|prepare_voiceover|draft_2d_scene|draft_2d_video|render_2d_video)\b/', (string) json_encode($tools), $found), $found[0] ?? '');
    }

    public function testAnActionOfTheApplicationIsFoundByTheWordsOfTheCreator(): void
    {
        $found = fn(string $query): array => array_map(
            static fn(array $action): string => "{$action['method']} {$action['path']}",
            $this->call('list_app_endpoints', ['query' => $query])[0]['endpoints'] ?? [],
        );
        foreach (['membres', 'Retirer un membre', 'users'] as $query) {
            self::assertContains('DELETE /api/workspaces/{workspace}/users/[uuid:uid]', $found($query), $query);
        }
        self::assertContains('GET /api/workspaces/{workspace}/roles', $found('membres'), 'where the people are read');
        self::assertContains('PUT /api/workspaces/{workspace}/appearance', $found('couleurs'));
        self::assertNotContains('GET /api/workspaces/{workspace}/replays', $found('rôle'), 'a word is not looked for inside another one');
        self::assertArrayHasKey('teams', $this->call('list_app_endpoints', ['query' => 'xylophone'])[0]['domains'], 'nothing found: the overview');

        $unnamed = [];
        foreach ($this->service(AttributeMapper::class) as $route) {
            [$method, $path] = [strtoupper($route->method->value), (string) $route->path];
            if (in_array($method, AppApiPolicy::ALLOWED_METHODS, true) && AppApiPolicy::isDiscoverableTemplate($method, $path, false) && AppApiPolicy::about($method, $path) === '') {
                $unnamed[] = "{$method} {$path}";
            }
        }
        self::assertSame([], $unnamed, 'name them in AppApiPolicy::LABELS: the agent looks for an action by this name');
    }

    public function testAnActionThatDoesNotExistIsSaidSoWithoutACard(): void
    {
        $thread = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        foreach (['GET' => 'users', 'DELETE' => 'invitations'] as $method => $what) {
            $input = ['method' => $method, 'path' => "/api/workspaces/{workspace}/{$what}"];
            self::assertFalse($this->service(ConversationToolbox::class)->needsConfirmation('call_app_api', $thread, $input), 'no click that leads nowhere');
            [$result, $failed] = $this->call('call_app_api', $input);
            self::assertTrue($failed);
            self::assertStringContainsString('list_app_endpoints', (string) json_encode($result));
            self::assertStringNotContainsString('n’existe plus', (string) json_encode($result, JSON_UNESCAPED_UNICODE), 'it never existed');
        }
    }

    public function testFromTheRequestToTheRecordingInOneThread(): void
    {
        [$created] = $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        self::assertSame('submitted', $created['status']);
        self::assertSame('submitted', $this->thisRequest()['status'], 'the thread knows its request');

        [, $failed] = $this->call('create_training_request', ['prompt' => 'Autre chose', 'software' => 'word']);
        self::assertTrue($failed, 'one request in progress per thread');

        $this->explore();
        $notes = $this->notes();
        self::assertStringStartsWith('Le scénario est prêt : 1 étape', end($notes), 'written by the platform');

        [$corrected] = $this->call('update_scenario', ['steps' => [self::STEPS[0] + ['commentaire' => 'On ouvre une **nouvelle** facture.'], self::STEPS[1]], 'introduction' => 'Saisir une facture en deux gestes.']);
        self::assertSame([2, 'rehearsal_queued'], [$corrected['version'], $corrected['status']]);
        self::assertSame('On ouvre une **nouvelle** facture.', $corrected['steps'][0]['commentaire'], 'Claude writes the words of the tutorial too');
        $scenario = json_decode((string) $this->connection()->fetchOne('SELECT scenario FROM training_request_scenario WHERE number = 2'), true);
        self::assertSame('Saisir une facture en deux gestes.', $scenario['introduction']);

        [, $failed] = $this->call('validate_scenario', ['version' => 2]);
        self::assertTrue($failed, 'not before its rehearsal');

        $this->runAndFinish('rehearsal', 'succeeded');
        self::assertSame('Répétition réussie de la version 2 : le scénario peut être validé.', $this->lastNote());

        [$result, $failed] = $this->call('validate_scenario', ['version' => 1]);
        self::assertTrue($failed, 'an older version is never validated by mistake');
        self::assertStringContainsString('version en cours est la 2', $result['error']);

        [$validated] = $this->call('validate_scenario', ['version' => 2]);
        self::assertSame('validated', $validated['status']);
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $this->token)->getStatusCode(), 'validating films nothing');

        [$queued] = $this->call('start_recording', ['version' => 2]);
        self::assertSame('recording_queued', $queued['status']);
        $this->runAndFinish('recording', 'succeeded');
        self::assertMatchesRegularExpression('/^Enregistrement terminé : la version 2, 2 étapes, filmée en \d+ min \d{2} s\. La vidéo est en cours d.envoi/u', (string) $this->lastNote(), 'a report, not a word');
        self::assertSame('completed', $this->thisRequest()['status']);
    }

    /** Décision du 11/11 : the agent picks the file joined to the thread, never one of the workstation; for its author's PC only. */
    public function testASampleFileGoesFromTheThreadToThePcOfTheAuthorOnly(): void
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        $this->service(ConversationAttachments::class)->store($conversation, 'facture-exemple.txt', 'Facture DOC-42');
        $this->em()->flush();

        [$wrong, $refused] = $this->call('create_training_request', ['prompt' => 'Joindre une facture', 'software' => 'web', 'url' => 'https://exemple.test', 'fichier' => 'autre.pdf']);
        self::assertTrue($refused);
        self::assertStringContainsString('facture-exemple.txt', json_encode($wrong, JSON_UNESCAPED_UNICODE) ?: '');

        [$created] = $this->call('create_training_request', ['prompt' => 'Joindre une facture', 'software' => 'web', 'url' => 'https://exemple.test', 'fichier' => 'Facture-Exemple.txt']);
        $next = $this->json($this->agent('GET', '/api/agent/requests/next', $this->token));
        self::assertSame(['nom' => 'facture-exemple.txt', 'taille' => 14], $next['fichier']);

        $file = $this->agent('GET', "/api/agent/requests/{$created['id']}/file", $this->token);
        self::assertSame(200, $file->getStatusCode());
        self::assertSame('Facture DOC-42', (string) $file->getBody());

        $colleague = $this->paired(name: 'PC admin', by: $this->c->admin)['token'];
        self::assertSame(404, $this->agent('GET', "/api/agent/requests/{$created['id']}/file", $colleague)->getStatusCode(), 'never the PC of a colleague');
    }

    public function testAFailedRehearsalSaysWhereItStoppedInTheThread(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->explore();
        $this->call('update_scenario', ['steps' => self::STEPS]);
        $this->runAndFinish('rehearsal', 'failed', "le guide s'est arrêté à l'étape 2 : champ introuvable");

        self::assertSame(
            "La répétition de la version 2 a échoué : le guide s'est arrêté à l'étape 2 : champ introuvable. Dites ce qu'il faut corriger.",
            $this->lastNote(),
        );
        [$status] = $this->call('get_job_status');
        self::assertSame(['proposed', false], [$status['status'], $status['rehearsed']]);
    }

    public function testAnExplorationThatProposedNothingSaysSoInTheThread(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->runAndFinish('exploration', 'succeeded');

        self::assertSame("L'agent n'a pas pu préparer le scénario : il n'en a proposé aucun.", $this->lastNote());
        self::assertSame('failed', $this->thisRequest()['status']);
    }

    public function testAnySoftwareIsAskedByItsName(): void
    {
        [$refused, $failed] = $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'application']);
        self::assertTrue($failed);
        self::assertStringContainsString('il faut son nom', $refused['error']);

        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'application', 'application' => 'Sage 100 Comptabilité']);
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->requestId()]));
        self::assertSame(['application', 'Sage 100 Comptabilité'], [$run['request']['software'], $run['request']['application']]);
    }

    /** Another software keeps what the agent entered: the thread says so, until the agent undoes it (10/11). */
    public function testWhatTheRehearsalLeftInAnotherSoftwareIsSaid(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'application', 'application' => 'Sage 100 Comptabilité']);
        $this->explore();
        self::assertStringContainsString("ce que l'agent a saisi pendant l'exploration et la répétition reste dans « Sage 100 Comptabilité »", (string) $this->lastNote());
    }

    public function testAFreshCopyLeavesNothingToSay(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->explore();
        self::assertStringNotContainsString('Attention', (string) $this->lastNote());
    }

    public function testAPostponedRunSaysTheRequestWaits(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->runAndFinish('exploration', 'postponed', 'Reportée sur le poste.');

        self::assertStringStartsWith('Reportée sur le poste « ', (string) $this->lastNote());
        self::assertStringContainsString('10 minutes', (string) $this->lastNote());
        self::assertSame('submitted', $this->thisRequest()['status'], 'it waits, it did not fail');
    }

    public function testTheAgentsReasonIsNotSaidTwice(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->runAndFinish('exploration', 'failed', "L'agent n'a pas pu faire la tâche : la page n'a pas de vue détaillée.");

        self::assertSame("L'agent n'a pas pu préparer le scénario : la page n'a pas de vue détaillée.", $this->lastNote());
    }

    public function testAWrongStepListIsRefusedInFrench(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->explore();

        [$result, $failed] = $this->call('update_scenario', ['steps' => [['action' => 'drag', 'cible' => 'x']]]);
        self::assertTrue($failed);
        self::assertStringStartsWith('Scénario refusé', $result['error']);
        self::assertSame('proposed', $this->thisRequest()['status'], 'nothing changed');
    }

    public function testTheProgressOfARunIsReadWhileTheAgentWorks(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->explore();
        $this->call('update_scenario', ['steps' => self::STEPS]);
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->requestId()]))['id'];

        // The agent sends its journal every few seconds, before the end of the run.
        $this->agent('POST', "/api/agent/runs/$run/events", $this->token, ['events' => [
            ['phase' => 'repetition', 'step' => 1, 'action' => 'left_click', 'decision' => 'fait', 'reason' => '', 'duration_ms' => 400],
        ]]);
        [$status] = $this->call('get_job_status');
        self::assertSame(['rehearsing', 'rehearsal', 'running', 1, 2], [
            $status['status'], $status['run']['kind'], $status['run']['status'], $status['run']['step'], $status['run']['total'],
        ]);

        $bar = $this->json($this->request('GET', $this->path('/request'), $this->c->creator))['data'];
        self::assertSame(1, $bar['run']['step'], 'the progress bar reads the same');
    }

    public function testAToolNeverReachesAnotherThreadOrCompany(): void
    {
        $beta = $this->company('beta');
        $theirs = $this->trainingRequest($beta);

        // A thread of alpha pointed at a request of beta, as a bug or a forged row would.
        $this->em()->clear();
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        $conversation->attach($this->em()->find(TrainingRequestEntity::class, new Id($theirs)));
        $this->em()->flush();

        [$result, $failed] = $this->call('get_job_status');
        self::assertTrue($failed);
        self::assertStringContainsString("n'a pas encore de demande", $result['error']);
        [, $failed] = $this->call('update_scenario', ['steps' => self::STEPS]);
        self::assertTrue($failed);

        // Nor does the progress bar of another creator's thread open.
        self::assertSame(404, $this->request('GET', $this->path('/request'), $this->c->admin)->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$beta->id()}/conversations/{$this->thread}/request", $beta->owner)->getStatusCode());
    }

    public function testOnlyTheCreatorOfTheThreadActsAndNeverALearner(): void
    {
        [$result, $failed] = $this->call('create_training_request', ['prompt' => 'Saisir', 'software' => 'excel'], $this->c->admin);
        self::assertTrue($failed, 'not the owner of the thread');
        self::assertStringContainsString('Seul le créateur', $result['error']);

        $this->em()->clear();
        $learnerThread = new ConversationEntity(
            $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId()),
            $this->em()->find(UserEntity::class, $this->c->learner->getId()),
        );
        $this->em()->persist($learnerThread);
        $this->em()->flush();
        $this->thread = (string) $learnerThread->getId();
        [, $failed] = $this->call('create_training_request', ['prompt' => 'Saisir', 'software' => 'excel'], $this->c->learner);
        self::assertTrue($failed, 'a learner asks for nothing');
    }

    public function testTheNoteCallsNoModelAndLandsOnlyInTheThreadOfTheRequest(): void
    {
        $this->call('create_training_request', ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $other = $this->newThread($this->c->creator);
        $this->explore();

        self::assertCount(1, $this->notes());
        self::assertSame([], $this->notes($other));
        $usage = $this->connection()->fetchOne('SELECT COALESCE(SUM(input_tokens + output_tokens), 0) FROM conversation_message');
        self::assertSame(0, (int) $usage, 'no token: Claude was not called');

        $messages = $this->json($this->request('GET', $this->path(), $this->c->creator))['messages'];
        $last = $messages[array_key_last($messages)];
        self::assertTrue($last['note'], 'shown as a note: neither regenerated nor rated');
    }

    /** @return array{0: array<string,mixed>, 1: bool} */
    private function call(string $tool, array $input = [], ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }

    private function newThread(UserEntity $owner): string
    {
        $created = $this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $owner, []);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());

        return $this->json($created)['id'];
    }

    private function path(string $end = ''): string
    {
        return "/api/workspaces/{$this->c->id()}/conversations/{$this->thread}{$end}";
    }

    /** @return array<string,mixed> */
    private function thisRequest(): array
    {
        return $this->json($this->request('GET', $this->path('/request'), $this->c->creator))['data'];
    }

    private function requestId(): string
    {
        return $this->thisRequest()['id'];
    }

    /** The agent explores the request of the thread and proposes version 1. */
    private function explore(): void
    {
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->requestId()]))['id'];
        $this->agent('PUT', "/api/agent/runs/$run/scenario", $this->token, ['scenario' => [
            'rejouable' => true,
            'etapes' => [['action' => 'left_click', 'cible' => 'Nouvelle facture', 'valeur' => '', 'avant' => '', 'attendu' => '']],
        ]]);
        $this->agent('PATCH', "/api/agent/runs/$run", $this->token, ['status' => 'succeeded']);
    }

    private function runAndFinish(string $kind, string $status, ?string $reason = null): void
    {
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->requestId()]));
        self::assertSame($kind, $run['kind']);
        $this->agent('PATCH', "/api/agent/runs/{$run['id']}", $this->token, ['status' => $status, 'reason' => $reason]);
    }

    private function lastNote(): ?string
    {
        $notes = $this->notes();

        return $notes === [] ? null : $notes[array_key_last($notes)];
    }

    /** @return list<string> The texts the platform wrote in a thread, oldest first. */
    private function notes(?string $thread = null): array
    {
        return array_map(
            fn(string $data): string => json_decode($data, true)['text'],
            $this->connection()->fetchFirstColumn(
                "SELECT data FROM conversation_event WHERE type = 'note' AND conversation_id = UNHEX(?) ORDER BY seq",
                [str_replace('-', '', $thread ?? $this->thread)],
            ),
        );
    }
}
