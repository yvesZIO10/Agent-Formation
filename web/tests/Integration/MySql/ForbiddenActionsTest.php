<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Domain\Entities\ForbiddenActionsEntity;

/** What the agent must never do: the list of the company reaches the guard of the agent, the brief's otherwise. */
class ForbiddenActionsTest extends AgentTestCase
{
    private function path(?Company $company = null): string
    {
        return '/api/workspaces/' . ($company ?? $this->c)->id() . '/forbidden-actions';
    }

    /** @return array<string,mixed> */
    private function execution(string $token): array
    {
        $response = $this->agent('POST', '/api/agent/runs', $token, ['request_id' => $this->trainingRequest()]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response);
    }

    public function testTheAgentGetsTheListOfTheBriefUntilTheCompanyWritesItsOwn(): void
    {
        $token = $this->paired()['token'];
        self::assertSame(ForbiddenActionsEntity::DEFAULTS, $this->execution($token)['request']['forbidden_actions']);

        $mine = ['  Valider la facture ', 'Valider la facture', '', 'Imprimer'];
        $saved = $this->request('PUT', $this->path() . '/excel', $this->c->admin, ['actions' => $mine]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(['Valider la facture', 'Imprimer'], $this->json($saved)['actions'], 'trimmed, once each, no blank');

        self::assertSame(['Valider la facture', 'Imprimer'], $this->execution($token)['request']['forbidden_actions']);
        $page = $this->json($this->request('GET', $this->path(), $this->c->owner))['data'];
        self::assertSame(['word', 'excel', 'powerpoint', 'access', 'web', 'application', 'animation_2d'], array_column($page, 'software'), 'one list for all the other software');
        self::assertSame([false, true], [$page[0]['customized'], $page[1]['customized']]);
    }

    public function testTheListIsNeverEmptyNorTooLongNorForAnUnknownSoftware(): void
    {
        $put = fn (string $software, array $body) => $this->request('PUT', $this->path() . "/$software", $this->c->admin, $body);

        self::assertSame(400, $put('word', ['actions' => ['', '  ']])->getStatusCode());
        self::assertSame(400, $put('word', [])->getStatusCode());
        self::assertSame(400, $put('word', ['actions' => array_fill(0, 31, 'x')])->getStatusCode());
        self::assertSame(400, $put('word', ['actions' => [str_repeat('x', 201)]])->getStatusCode());
        self::assertSame(404, $put('paint', ['actions' => ['x']])->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM agent_forbidden_actions'));
    }

    /** @dataProvider unauthorisedRoles */
    public function testOnlyAnAdminOrTheOwnerDecides(string $role): void
    {
        $user = $this->c->{$role};

        self::assertSame(403, $this->request('GET', $this->path(), $user)->getStatusCode());
        self::assertSame(403, $this->request('PUT', $this->path() . '/word', $user, ['actions' => ['rien']])->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM agent_forbidden_actions'));
    }

    /** @return iterable<string,array{string}> */
    public static function unauthorisedRoles(): iterable
    {
        yield 'creator' => ['creator'];
        yield 'learner' => ['learner'];
    }

    public function testTheListOfAnotherCompanyNeverReachesTheAgent(): void
    {
        $other = $this->company('autre');
        $this->request('PUT', $this->path($other) . '/excel', $other->admin, ['actions' => ['Secret de B']]);

        self::assertSame(ForbiddenActionsEntity::DEFAULTS, $this->execution($this->paired()['token'])['request']['forbidden_actions']);
        self::assertSame(ForbiddenActionsEntity::DEFAULTS, $this->json($this->request('GET', $this->path(), $this->c->owner))['data'][1]['actions']);
    }
}
