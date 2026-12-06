<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\ComposioConnector;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;

/**
 * The apps a company connected, from the creator's chat (05/12): any creator connects, under the company's name and
 * their own; reading runs at once, writing waits for a click; each call is logged with who made it and its cost, and
 * takes its share of the creator's plan, given back when it fails.
 */
final class ConnectorsInChatTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        // One test sets a price of the plan: the next ones start from the default.
        (new ReflectionProperty(ComposioConnector::class, 'secondsPerCall'))->setValue($this->service(ComposioConnector::class), ComposioConnector::DEFAULT_SECONDS_PER_CALL);
    }

    public function testACreatorConnectsReadsAtOnceWritesOnAClickAndPaysFromTheirPlan(): void
    {
        // A creator connects Notion: the connection is the company's, marked with their name.
        $this->fake([
            new DiactorosJsonResponse(['session_id' => 'trs_1'], 201),
            new DiactorosJsonResponse(['connected_account_id' => 'ca_notion', 'status' => 'INITIATED', 'redirect_url' => 'https://connect.composio.dev/link/n1'], 201),
        ]);
        $answer = $this->request('POST', "$this->base/integrations/composio/connect", $this->c->creator, ['toolkit' => 'notion']);
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        // Composio keeps every try: an earlier one given up comes last in its list, and must not win.
        $this->fake([new DiactorosJsonResponse(['items' => [
            ['id' => 'ca_notion', 'toolkit' => ['slug' => 'notion'], 'status' => 'ACTIVE', 'updated_at' => '2026-12-06T07:28:25Z'],
            ['id' => 'ca_old', 'toolkit' => ['slug' => 'notion'], 'status' => 'EXPIRED', 'updated_at' => '2026-12-05T22:43:02Z'],
        ]], 200)]);
        $synced = $this->json($this->request('POST', "$this->base/integrations/composio/sync", $this->c->creator))['data'];
        $notion = array_values(array_filter($synced['connections'], static fn(array $c): bool => $c['toolkit'] === 'notion'))[0];
        self::assertSame(['active', true], [$notion['status'], $notion['connected_by'] !== null], 'who connected it stays after a sync');
        self::assertSame(403, $this->request('GET', "$this->base/integrations/composio", $this->c->learner)->getStatusCode(), 'a learner connects nothing');

        // The agent finds the connected apps, then every action of one, the writing ones too.
        $thread = $this->json($this->request('POST', "$this->base/conversations", $this->c->creator, []))['id'];
        [$found] = $this->call($thread, 'find_connected_tools', []);
        self::assertSame(['notion'], $found['connected']);
        $this->fake([new DiactorosJsonResponse(['items' => [
            ['slug' => 'NOTION_FETCH_DATA', 'name' => 'Fetch data', 'description' => 'Fetch a page', 'input_parameters' => ['type' => 'object']],
            ['slug' => 'NOTION_DELETE_BLOCK', 'name' => 'Delete block', 'description' => 'Delete', 'tags' => ['destructiveHint']],
        ]], 200)]);
        [$actions] = $this->call($thread, 'find_connected_tools', ['toolkit' => 'notion']);
        self::assertSame([['NOTION_FETCH_DATA', true], ['NOTION_DELETE_BLOCK', false]], array_map(static fn(array $a): array => [$a['tool'], $a['read_only']], $actions['actions']));
        [, $failed] = $this->call($thread, 'find_connected_tools', ['toolkit' => 'slack']);
        self::assertTrue($failed, 'an app not connected is refused');

        // Reading runs at once; writing waits for the click.
        $toolbox = $this->service(ConversationToolbox::class);
        $conversation = $this->conversation($thread);
        self::assertFalse($toolbox->needsConfirmation('use_connected_tool', $conversation, ['toolkit' => 'notion', 'tool' => 'NOTION_FETCH_DATA']));
        self::assertTrue($toolbox->needsConfirmation('use_connected_tool', $conversation, ['toolkit' => 'slack', 'tool' => 'SLACK_SEND_MESSAGE']));
        self::assertTrue($toolbox->needsConfirmation('use_connected_tool', $conversation, ['toolkit' => 'notion', 'tool' => 'NOTION_SEARCH_AND_UPDATE_PAGE']), 'a word that writes wins');
        self::assertTrue($toolbox->needsConfirmation('use_connected_tool', $conversation, ['toolkit' => 'notion', 'tool' => 'NOTION_DO_SOMETHING']), 'unclear: a click');

        // A call: its result, its log with who and what it cost, and a second of the creator's plan.
        $http = $this->fake([new DiactorosJsonResponse(['successful' => true, 'data' => ['title' => 'Onboarding']], 200)]);
        [$read, $failed] = $this->call($thread, 'use_connected_tool', ['toolkit' => 'notion', 'tool' => 'NOTION_FETCH_DATA', 'arguments' => ['page_id' => 'p1']]);
        self::assertFalse($failed, json_encode($read) ?: '');
        self::assertSame(['title' => 'Onboarding'], $read['result']);
        self::assertStringEndsWith('/tools/execute/NOTION_FETCH_DATA', (string) $http->requests[0]->getUri());
        $log = $this->connection()->fetchAssociative("SELECT trigger_kind, status, cost_micro_usd, user_id, conversation_id FROM composio_action_log WHERE tool_name = 'NOTION_FETCH_DATA'") ?: [];
        self::assertSame(['chat', 'success', 5000], [$log['trigger_kind'], $log['status'], (int) $log['cost_micro_usd']]);
        self::assertSame($this->c->creator->getId()->getValue()->getBytes(), $log['user_id']);
        self::assertSame((new Id($thread))->getValue()->getBytes(), $log['conversation_id']);
        self::assertSame(1, $this->secondsUsed($this->c->creator), 'a call takes one second of the plan');

        // A call that fails costs Composio's call, and gives the second back.
        $this->fake([new DiactorosJsonResponse(['successful' => false, 'error' => 'page not found'], 200)]);
        [, $failed] = $this->call($thread, 'use_connected_tool', ['toolkit' => 'notion', 'tool' => 'NOTION_FETCH_DATA', 'arguments' => ['page_id' => 'nope']]);
        self::assertTrue($failed);
        self::assertSame(1, $this->secondsUsed($this->c->creator), 'a failed call is given back');

        // The month, for the company: calls and cost.
        $usage = $this->json($this->request('GET', "$this->base/integrations/composio", $this->c->owner))['data']['usage'];
        self::assertSame([2, 2, 0.01], [$usage['calls'], $usage['chat_calls'], $usage['cost_usd']]);

        // A plan that no longer covers it: refused before anything leaves.
        $this->connection()->executeStatement('UPDATE plan_snapshot SET video_minutes_cap = 1');
        (new ReflectionProperty(ComposioConnector::class, 'secondsPerCall'))->setValue($this->service(ComposioConnector::class), 600);
        $none = $this->fake([]);
        [$refused, $failed] = $this->call($thread, 'use_connected_tool', ['toolkit' => 'notion', 'tool' => 'NOTION_FETCH_DATA']);
        self::assertTrue($failed, json_encode($refused) ?: '');
        self::assertCount(0, $none->requests, 'nothing left for Composio');

        // Another company sees nothing of it, and only its author or a manager disconnects it.
        $other = $this->company('autre-connecteurs');
        self::assertSame(404, $this->request('GET', "$this->base/integrations/composio", $other->creator)->getStatusCode());
        // Connected by someone else (the owner): the creator may not disconnect it, an admin may.
        $this->connection()->executeStatement(
            'UPDATE composio_connection SET connected_by = ?',
            [$this->c->owner->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertSame(403, $this->request('DELETE', "$this->base/integrations/composio/notion", $this->c->creator)->getStatusCode(), 'not their connection');
        self::assertSame(200, $this->request('DELETE', "$this->base/integrations/composio/notion", $this->c->admin)->getStatusCode());
    }

    public function testTheCallsOfALiveAgentArePaidByItsCreator(): void
    {
        $this->connection()->insert('composio_connection', [
            'id' => \Ramsey\Uuid\Uuid::uuid7()->getBytes(),
            'workspace_id' => $this->c->workspace->getId()->getValue()->getBytes(),
            'toolkit' => 'hubspot',
            'connected_account_id' => 'ca_hubspot',
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Démo du logiciel',
            'schedule_mode' => 'fixed',
            'starts_at' => (new \DateTimeImmutable('+2 days'))->format('c'),
            'duration_min' => 30,
            'mcp_policy' => ['funnel_actions' => [], 'live_tools' => [['toolkit' => 'hubspot', 'tool' => 'HUBSPOT_CREATE_CONTACT']]],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $agent = $this->json($created)['data']['id'];
        $composio = $this->service(ComposioConnector::class);
        // The company read afresh each time, as a new request would: the plan may have changed in between.
        $live = function () use ($composio, $agent) {
            $this->em()->clear();

            return $composio->executeTool($this->em()->find(\Workspace\Domain\Entities\WorkspaceEntity::class, $this->c->workspace->getId()), 'hubspot', 'HUBSPOT_CREATE_CONTACT', ['email' => 'a@b.test'], 'live_tool', $agent, [['toolkit' => 'hubspot', 'tool' => 'HUBSPOT_CREATE_CONTACT']]);
        };

        // A call of the agent: its creator pays it, and it says so in the journal.
        $this->fake([new DiactorosJsonResponse(['successful' => true, 'data' => ['id' => 'c1']], 200)]);
        $live();
        self::assertSame(1, $this->secondsUsed($this->c->creator), 'the creator of the agent pays');
        self::assertSame($this->c->creator->getId()->getValue()->getBytes(), $this->connection()->fetchOne("SELECT user_id FROM composio_action_log WHERE trigger_kind = 'live_tool'"));

        // Their plan no longer covers it: the call is refused before anything leaves.
        $this->connection()->executeStatement('UPDATE plan_snapshot SET video_minutes_cap = 1');
        (new ReflectionProperty(ComposioConnector::class, 'secondsPerCall'))->setValue($composio, 600);
        $none = $this->fake([]);
        try {
            $live();
            self::fail('a plan that no longer covers it refuses');
        } catch (\Learning\Application\ConnectorPlanExhausted) {
            self::assertCount(0, $none->requests);
        }
    }

    /** @param list<\Psr\Http\Message\ResponseInterface> $answers */
    private function fake(array $answers): FakeGuardedClient
    {
        $http = new FakeGuardedClient($answers);
        $composio = $this->service(ComposioConnector::class);
        (new ReflectionProperty(ComposioConnector::class, 'http'))->setValue($composio, $http);
        (new ReflectionProperty(ComposioConnector::class, 'apiKey'))->setValue($composio, 'comp_test_key');

        return $http;
    }

    private function secondsUsed(UserEntity $user): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT video_seconds FROM member_usage WHERE user_id = ?',
            [$user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    private function conversation(string $thread): ConversationEntity
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($thread));
        self::assertNotNull($conversation);

        return $conversation;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function call(string $thread, string $tool, array $input, ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->conversation($thread);
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        self::assertNotNull($user);
        $this->scope()->reset();
        $this->scope()->enter($conversation->getWorkspace(), $user);
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }
}
