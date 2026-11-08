<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The canvas edits the scenario of the thread's request. Words only keep the
 * version and its rehearsal; a gesture makes a new version, rehearsed at once.
 * Neither validates nor films: those still wait for their cards.
 */
final class CanvasScenarioTest extends AgentTestCase
{
    private string $thread;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->paired()['token'];
        $this->thread = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []))['id'];
        $this->em()->clear();
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        $user = $this->em()->find(UserEntity::class, $this->c->creator->getId());
        $this->service(ConversationToolbox::class)->call('create_training_request', $conversation, $user, ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        $this->em()->flush();

        // The agent explores and proposes version 1, rehearsed.
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->requestId()]))['id'];
        $this->agent('PUT', "/api/agent/runs/$run/scenario", $this->token, ['scenario' => ['rejouable' => true, 'controle' => [['regle' => 'garder']], 'etapes' => [
            ['action' => 'left_click', 'cible' => 'Nouvelle facture', 'valeur' => '', 'avant' => '', 'attendu' => '', 'source' => 1],
            ['action' => 'type', 'cible' => 'Client', 'valeur' => 'Diallo SARL', 'avant' => '', 'attendu' => '', 'source' => 2],
        ]]]);
        $this->agent('PATCH', "/api/agent/runs/$run", $this->token, ['status' => 'succeeded']);
    }

    public function testWordsOnlyKeepTheVersionAndItsRehearsal(): void
    {
        $document = $this->document(1);
        $document['introduction'] = "# Saisir une facture\n\nEn deux gestes.";
        $document['etapes'][0]['commentaire'] = 'On ouvre une **nouvelle** facture.';

        $saved = $this->save($document);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertFalse($this->json($saved)['data']['rehearsed']);

        $request = $this->json($saved)['data']['request'];
        self::assertSame([1, 'proposed', true], [$request['version'], $request['status'], $request['rehearsed']], 'still the same rehearsed version');
        [$version] = $this->versions();
        self::assertSame("# Saisir une facture\n\nEn deux gestes.", $version['introduction']);
        self::assertSame('On ouvre une **nouvelle** facture.', $version['etapes'][0]['commentaire']);
        self::assertSame(1, $version['etapes'][0]['source'], 'what the agent knows of a step stays');

        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $this->token)->getStatusCode(), 'nothing for the agent to do');
    }

    public function testAGestureMakesANewVersionRehearsedWithoutAClick(): void
    {
        $document = $this->document(1);
        $document['etapes'][1]['valeur'] = 'Ndiaye & fils';
        $document['etapes'][1]['commentaire'] = 'Le client.';

        $saved = $this->json($this->save($document))['data'];
        self::assertTrue($saved['rehearsed']);
        self::assertSame([2, 'rehearsal_queued', false], [$saved['request']['version'], $saved['request']['status'], $saved['request']['rehearsed']]);

        $versions = $this->versions();
        self::assertSame(['agent', 'editor'], array_column($versions, 'source'));
        self::assertSame([false, true], array_column($versions, 'current'));
        self::assertSame('Le client.', $versions[1]['etapes'][1]['commentaire']);

        $next = $this->json($this->agent('GET', '/api/agent/requests/next', $this->token));
        self::assertSame('rehearsal_queued', $next['status']);
        self::assertEquals([['regle' => 'garder']], $next['scenario']['controle'], 'the checks of the file are kept');
        self::assertSame(['agent.scenario.corrected'], $this->auditedEvents('agent.scenario.corrected'));
    }

    public function testNothingIsValidatedNorFilmedFromTheCanvas(): void
    {
        $document = $this->document(1);
        $document['etapes'][0]['cible'] = 'Bouton Nouvelle facture';
        $this->save($document + ['status' => 'validated', 'decision' => 'recording']);

        $request = $this->json($this->request('GET', $this->path('/request'), $this->c->creator))['data'];
        self::assertSame('rehearsal_queued', $request['status'], 'a rehearsal, never a validation nor a film');
        self::assertSame([], $this->auditedEvents('agent.scenario.decided'));
        self::assertSame([], $this->auditedEvents('agent.recording.requested'));
    }

    public function testAnOlderVersionIsRefusedAndSoIsABadStep(): void
    {
        self::assertSame(409, $this->save($this->document(1, base: 3))->getStatusCode(), 'Claude or another tab wrote since');
        self::assertSame('scenario_changed', $this->json($this->save($this->document(1, base: 0)))['code']);

        $document = $this->document(1);
        $document['etapes'][0]['irreversible'] = true;
        self::assertSame(422, $this->save($document)->getStatusCode(), 'only the last step can be irreversible');
        $document = $this->document(1);
        $document['etapes'][0]['commentaire'] = str_repeat('a', 4001);
        self::assertSame(422, $this->save($document)->getStatusCode());
        $document = $this->document(1);
        $document['conclusion'] = ['pas un texte'];
        self::assertSame(422, $this->save($document)->getStatusCode());
        self::assertCount(1, $this->versions());
    }

    public function testWhileTheAgentWorksOnlyWordsAreSaved(): void
    {
        $document = $this->document(1);
        $document['etapes'][0]['cible'] = 'Autre bouton';
        $this->save($document);
        $this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->requestId()]);

        $busy = $this->document(2);
        $busy['etapes'][0]['cible'] = 'Encore un autre';
        self::assertSame('request_busy', $this->json($this->save($busy))['code']);

        $words = $this->document(2);
        $words['conclusion'] = 'Voilà.';
        self::assertSame(200, $this->save($words)->getStatusCode(), 'the agent never reads the words');
    }

    public function testOnlyTheOwnerOfTheThreadReachesItsCanvas(): void
    {
        $other = $this->company('autre');
        foreach ([$this->c->learner, $this->c->admin, $other->creator] as $user) {
            self::assertContains($this->request('GET', $this->path('/request/versions'), $user)->getStatusCode(), [403, 404]);
            self::assertContains($this->request('PUT', $this->path('/request/scenario'), $user, $this->document(1))->getStatusCode(), [403, 404]);
        }
        self::assertCount(1, $this->versions());
    }

    /** @return array<string,mixed> The document of a version, as the canvas sends it back. */
    private function document(int $number, ?int $base = null): array
    {
        $version = $this->versions()[$number - 1];

        return [
            'base' => $base ?? $this->json($this->request('GET', $this->path('/request'), $this->c->creator))['data']['version'],
            'introduction' => $version['introduction'],
            'conclusion' => $version['conclusion'],
            'etapes' => $version['etapes'],
        ];
    }

    /** @param array<string,mixed> $document */
    private function save(array $document): ResponseInterface
    {
        return $this->request('PUT', $this->path('/request/scenario'), $this->c->creator, $document);
    }

    /** @return list<array<string,mixed>> */
    private function versions(): array
    {
        return $this->json($this->request('GET', $this->path('/request/versions'), $this->c->creator))['data'];
    }

    private function path(string $end = ''): string
    {
        return "/api/workspaces/{$this->c->id()}/conversations/{$this->thread}{$end}";
    }

    private function requestId(): string
    {
        return $this->json($this->request('GET', $this->path('/request'), $this->c->creator))['data']['id'];
    }

    /** @return list<string> */
    private function auditedEvents(string $event): array
    {
        return array_fill(0, count($this->audited($event)), $event);
    }
}
