<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\TrainingRequestConflict;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * A scenario corrected from the conversation: a new version, rehearsed at once
 * without a click, validated only once rehearsed, filmed only on a second click.
 */
final class TrainingLifecycleTest extends AgentTestCase
{
    private const STEPS = [
        ['action' => 'left_click', 'cible' => 'Bouton « Nouvelle facture »', 'attendu' => 'Le formulaire s’ouvre'],
        ['action' => 'type', 'cible' => 'Champ « Client »', 'valeur' => 'Diallo SARL'],
        ['action' => 'left_click', 'cible' => 'Bouton « Enregistrer »', 'irreversible' => true],
    ];

    private string $token;
    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->paired()['token'];
        $this->id = $this->trainingRequest();

        // The agent explores and proposes version 1, already rehearsed.
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]))['id'];
        $this->agent('PUT', "/api/agent/runs/$run/scenario", $this->token, ['scenario' => [
            'rejouable' => true,
            'etapes' => [['action' => 'left_click', 'cible' => 'Nouvelle facture', 'valeur' => '', 'avant' => '', 'attendu' => '']],
            'controle' => [['genre' => 'cellule', 'cellule' => 'B2', 'contient' => 'Diallo']],
        ]]);
        $this->agent('PATCH', "/api/agent/runs/$run", $this->token, ['status' => 'succeeded']);
    }

    public function testACorrectionIsRehearsedWithoutAClickThenValidatedThenFilmedOnASecondClick(): void
    {
        $version = $this->correct(self::STEPS);
        self::assertSame(2, $version, 'the agent wrote version 1');

        // No click: the rehearsal goes to a workstation at once.
        $next = $this->json($this->agent('GET', '/api/agent/requests/next', $this->token));
        self::assertSame('rehearsal_queued', $next['status']);
        self::assertFalse($next['scenario']['rejouable'], 'never filmed before it is rehearsed');
        self::assertSame([['genre' => 'cellule', 'cellule' => 'B2', 'contient' => 'Diallo']], $next['scenario']['controle'], 'the checks of the file are kept');
        self::assertSame('', $next['scenario']['etapes'][0]['valeur'], 'every field the agent reads is there');

        $rehearsal = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]));
        self::assertSame('rehearsal', $rehearsal['kind']);
        self::assertSame(409, $this->decide('validated')->getStatusCode(), 'not while it is rehearsed');
        $this->agent('PATCH', "/api/agent/runs/{$rehearsal['id']}", $this->token, ['status' => 'succeeded']);

        $request = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/training-requests", $this->c->creator))['data'][0];
        self::assertSame(['proposed', 2, true], [$request['status'], $request['scenario_version'], $request['is_rehearsed']]);
        self::assertTrue($request['scenario']['rejouable']);

        self::assertSame(200, $this->decide('validated')->getStatusCode());
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $this->token)->getStatusCode(), 'validating films nothing');
        self::assertSame(200, $this->decide('recording')->getStatusCode());
        $recording = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]));
        self::assertSame('recording', $recording['kind']);
        self::assertSame('Diallo SARL', $recording['request']['scenario']['etapes'][1]['valeur']);

        self::assertSame(['success'], $this->audited('agent.scenario.corrected'));
        self::assertSame(['success'], $this->audited('agent.recording.requested'));
    }

    public function testAFailedRehearsalHandsTheScenarioBackWithItsReasonAndCannotBeValidated(): void
    {
        $this->correct(self::STEPS);
        $rehearsal = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]))['id'];
        $this->agent('PATCH', "/api/agent/runs/$rehearsal", $this->token, ['status' => 'failed', 'reason' => "le guide s'est arrêté à l'étape 2 : champ introuvable"]);

        $request = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/training-requests", $this->c->creator))['data'][0];
        self::assertSame(['proposed', false], [$request['status'], $request['is_rehearsed']], 'proposed again, not failed: the creator corrects it');
        self::assertStringContainsString('étape 2', $request['failure_reason']);

        $refused = $this->decide('validated');
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('scenario_not_rehearsed', $this->json($refused)['code'] ?? $this->json($refused)['error']['code'] ?? null);
        self::assertSame(409, $this->decide('recording')->getStatusCode());
    }

    public function testEachCorrectionIsAVersionKept(): void
    {
        $this->correct(self::STEPS);
        $this->finishRunAs('succeeded');
        $this->correct([self::STEPS[0]]);

        $versions = $this->connection()->fetchAllAssociative(
            'SELECT number, source, rehearsal FROM training_request_scenario ORDER BY number'
        );
        self::assertSame([
            ['number' => 1, 'source' => 'agent', 'rehearsal' => 'succeeded'],
            ['number' => 2, 'source' => 'conversation', 'rehearsal' => 'succeeded'],
            ['number' => 3, 'source' => 'conversation', 'rehearsal' => 'pending'],
        ], array_map(fn(array $v) => ['number' => (int) $v['number']] + $v, $versions));
    }

    public function testACorrectionAfterValidationUndoesIt(): void
    {
        self::assertSame(200, $this->decide('validated')->getStatusCode());
        $this->correct(self::STEPS);

        self::assertSame(409, $this->decide('recording')->getStatusCode(), 'the new version must be rehearsed and validated again');
        self::assertSame('rehearsal_queued', $this->json($this->agent('GET', '/api/agent/requests/next', $this->token))['status']);
    }

    /** Essai Paint du 10/11 : a drag goes from its target to its value, and reaches the agent as written. */
    public function testADragReachesTheAgentWithItsEnd(): void
    {
        $this->correct([['action' => 'left_click_drag', 'cible' => 'Coin haut gauche de la toile', 'valeur' => 'Coin bas droit de la toile', 'attendu' => 'Un rectangle']]);

        $step = $this->json($this->agent('GET', '/api/agent/requests/next', $this->token))['scenario']['etapes'][0];
        self::assertSame(['left_click_drag', 'Coin haut gauche de la toile', 'Coin bas droit de la toile'], [$step['action'], $step['cible'], $step['valeur']]);
    }

    public function testNoCorrectionWhileTheAgentWorks(): void
    {
        $this->correct(self::STEPS);
        $this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]);

        $this->expectException(TrainingRequestConflict::class);
        $this->correct(self::STEPS);
    }

    /** @return iterable<string,array{list<array<string,mixed>>,string}> */
    public static function wrongSteps(): iterable
    {
        yield 'nothing' => [[], 'between 1 and'];
        yield 'an unknown gesture' => [[['action' => 'drag', 'cible' => 'x']], 'the action is one of'];
        yield 'no target' => [[['action' => 'key', 'cible' => ' ']], 'cible'];
        yield 'a drag without its end' => [[['action' => 'left_click_drag', 'cible' => 'Coin de la toile', 'valeur' => ' ']], 'where the drag ends'];
        yield 'irreversible before the end' => [[['action' => 'left_click', 'cible' => 'Supprimer', 'irreversible' => true], ['action' => 'key', 'cible' => 'Entrée']], 'only the last step'];
        yield 'too many' => [array_fill(0, 101, ['action' => 'key', 'cible' => 'Tab']), 'between 1 and'];
        yield 'a value too long' => [[['action' => 'type', 'cible' => 'Champ', 'valeur' => str_repeat('a', 2001)]], 'valeur'];
    }

    /**
     * @dataProvider wrongSteps
     * @param list<array<string,mixed>> $steps
     */
    public function testAStepListIsCheckedAsTheAgentReadsIt(array $steps, string $why): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($why);
        $this->correct($steps);
    }

    /** A text typed into a blank document aims at no field: the creator can still correct such a scenario (Word, 28/12). */
    public function testATextTypedStraightIntoThePageNeedsNoTarget(): void
    {
        self::assertGreaterThan(0, $this->correct([['action' => 'type', 'cible' => '', 'valeur' => 'Compte rendu']]));
    }

    /** @param list<array<string,mixed>> $steps */
    private function correct(array $steps): int
    {
        $this->em()->clear();
        $request = $this->em()->find(TrainingRequestEntity::class, new Id($this->id));
        $creator = $this->em()->find(UserEntity::class, $this->c->creator->getId());
        $version = $this->service(TrainingRequests::class)->correct($request, $creator, $steps);
        $this->em()->flush();

        return $version->getNumber();
    }

    private function finishRunAs(string $status): void
    {
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]))['id'];
        $this->agent('PATCH', "/api/agent/runs/$run", $this->token, ['status' => $status]);
    }

    private function decide(string $decision): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('PATCH', "/api/workspaces/{$this->c->id()}/training-requests/{$this->id}", $this->c->creator, ['decision' => $decision]);
    }
}
