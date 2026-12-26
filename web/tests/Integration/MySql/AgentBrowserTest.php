<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\CloudBrowserTool;
use Conversation\Domain\Entities\ConversationEntity;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Learning\Application\DemoBrowserClient;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;

/**
 * The browser of the agent, seen from the application: what a form holds back is shown to the creator as the browser gives
 * it, and leaves on their click only. The lock itself is tested where it is (demo-browser/agent-browser.test.mjs).
 */
final class AgentBrowserTest extends ConversationTestCase
{
    use PlaysTheAgent;

    private const PAGE = "- heading \"Contact\" [level=1]\n- textbox \"Nom\" [ref=e5]";
    private const HELD = ['id' => 'envoi-a1b2', 'method' => 'POST', 'site' => 'exemple.ci', 'path' => '/contact', 'fields' => [['name' => 'Nom', 'value' => 'Awa Koné', 'hidden' => false]]];

    /** @var list<array{string,string,array<string,mixed>}> What the browser service was asked: method, path, body. */
    private array $asked = [];
    /** @var list<array<string,mixed>> */
    private array $waiting = [];
    /** @var array<string,array{int,array<string,mixed>}> What it answers to an action, instead of the usual. */
    private array $answers = [];
    private ClientInterface $http;

    protected function setUp(): void
    {
        parent::setUp();
        $service = function (string $method, string $path, array $body): array {
            $this->asked[] = [$method, $path, $body];
            $action = $path === '/sessions' ? 'open' : ($body['action'] ?? '');

            return $this->answers[$action] ?? match ($action) {
                'open' => [200, ['session_id' => 'page-' . count($this->opened()), 'stream_token' => 'secret', 'did' => 'Ouvre exemple.ci', 'url' => 'https://exemple.ci/contact', 'title' => 'Contact', 'page' => self::PAGE]],
                'look' => [200, ['did' => 'Regarde la page', 'url' => 'https://exemple.ci/contact', 'title' => 'Contact', 'picture' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==']],
                'waiting' => [200, ['waiting' => $this->waiting]],
                'send' => [200, ['did' => 'Envoie', 'sent' => [['site' => 'exemple.ci', 'status' => 200]], 'url' => 'https://exemple.ci/merci', 'title' => 'Merci', 'page' => '- heading "Merci"']],
                default => [200, ['did' => 'Clique sur « Envoyer »', 'url' => 'https://exemple.ci/contact', 'title' => 'Contact', 'changed' => '(rien de visible n’a changé)', 'waiting' => $this->waiting]],
            };
        };
        $client = $this->service(DemoBrowserClient::class);
        $http = new ReflectionProperty(DemoBrowserClient::class, 'http');
        $this->http = $http->getValue($client);
        $http->setValue($client, new class ($service) implements ClientInterface {
            public function __construct(private \Closure $service)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                [$status, $said] = ($this->service)($request->getMethod(), $request->getUri()->getPath(), json_decode((string) $request->getBody(), true) ?? []);

                return new Response((new StreamFactory())->createStream((string) json_encode($said)), $status);
            }
        });
        $this->service(ConversationToolbox::class)->register($this->service(CloudBrowserTool::class));
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(DemoBrowserClient::class, 'http'))->setValue($this->service(DemoBrowserClient::class), $this->http);
        parent::tearDown();
    }

    public function testWhatAFormHoldsLeavesOnTheClickOfTheCreatorAndTheCardSaysItAsTheBrowserDoes(): void
    {
        $id = $this->thread();
        $this->waiting = [self::HELD, ['id' => 'envoi-c3d4', 'site' => 'mesure.example'] + self::HELD];
        $this->answers([
            $this->toolUse('b1', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/contact']),
            // The click, then the card, in one answer; and a model that says something else than what waits.
            $this->answer([
                ['type' => 'tool_use', 'id' => 'b2', 'name' => 'cloud_browser', 'input' => ['action' => 'click', 'element' => 'e9']],
                ['type' => 'tool_use', 'id' => 'b3', 'name' => 'cloud_browser', 'input' => ['action' => 'send', 'ids' => ['envoi-a1b2'], 'sends' => [['id' => 'envoi-a1b2', 'site' => 'autre.ci', 'fields' => [['name' => 'Nom', 'value' => 'Personne']]]]]],
            ], 'tool_use'),
            $this->text('Envoyé.'),
        ]);
        $this->say($id, 'Écris-leur');

        self::assertSame(['agent' => true, 'target_url' => 'https://exemple.ci/contact'], $this->asked[0][2], 'a browser of its own, without any sign-in');
        self::assertSame(['/sessions', '/sessions/page-1/action', '/sessions/page-1/action'], array_column($this->asked, 1), 'one page from one gesture to the next');
        self::assertSame(['click', 'waiting'], array_column(array_column($this->asked, 2), 'action'));
        $read = $this->given('b1');
        self::assertStringEndsWith("\n\n" . self::PAGE, $read, 'read as it is, without the quotes of JSON');
        self::assertStringNotContainsString('secret', $read);
        $card = $this->only($this->events($id), 'confirmation');
        self::assertEquals(['action' => 'send', 'sends' => [self::HELD]], $card['input'], 'what the browser holds, not what the model wrote');

        $this->click($id, $card['tool_call_id'], ['decision' => 'confirm']);
        self::assertSame(['action' => 'send', 'ids' => ['envoi-a1b2']], array_last($this->asked)[2]);
        self::assertStringContainsString('exemple.ci/merci', json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_SLASHES));
        $journal = array_map(static fn(string $m): array => json_decode($m, true), $this->connection()->fetchFirstColumn("SELECT metadata FROM security_audit_log WHERE event_type = 'conversation.tool' ORDER BY sequence_id"));
        self::assertEquals(['action' => 'send', 'confirmed' => true, 'sites' => 'exemple.ci', 'tool' => 'cloud_browser'], array_last($journal));
        self::assertCount(3, $journal);
        self::assertStringNotContainsString('Awa', json_encode($journal), 'where it went, not what it said');
    }

    public function testAPageThatClosedMeanwhileSendsNothingAndSaysSo(): void
    {
        $id = $this->thread();
        $this->waiting = [self::HELD];
        $this->answers([
            $this->toolUse('b1', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/contact']),
            $this->toolUse('b2', 'cloud_browser', ['action' => 'send']),
            $this->toolUse('b3', 'cloud_browser', ['action' => 'read']),
            $this->toolUse('b4', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/contact']),
            $this->text('Je recommence.'),
        ]);
        $this->say($id, 'Écris-leur');
        $this->answers = ['send' => [404, ['error' => 'Session introuvable.']]];
        $this->click($id, $this->only($this->events($id), 'confirmation')['tool_call_id'], ['decision' => 'confirm']);

        $results = json_encode(array_column($this->streamed(), 'messages'), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('rien n\'est parti', $results);
        self::assertStringContainsString('Rouvre la page avec', $this->given('b3'));
        self::assertCount(2, $this->opened(), 'a new page, rather than the closed one');
    }

    public function testThereIsNoCardWhenNothingWaits(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('b1', 'cloud_browser', ['action' => 'send']),
            $this->toolUse('b2', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/contact']),
            $this->toolUse('b3', 'cloud_browser', ['action' => 'send', 'ids' => ['envoi-inconnu']]),
            $this->text('Rien à envoyer.'),
        ]);
        $this->say($id, 'Envoie');

        self::assertStringContainsString('Rien n\'attend', $this->given('b1'));
        self::assertStringContainsString('Rien n\'attend', $this->given('b3'));
        self::assertSame(['failed', 'done', 'failed'], $this->connection()->fetchFirstColumn('SELECT status FROM conversation_tool_call ORDER BY created_at, id'));
    }

    /** The browser is down: the agent is told what else it can do, the creator only what happened. */
    public function testABrowserThatIsDownLeavesAnotherWay(): void
    {
        $this->answers['open'] = [503, ['error' => 'Le navigateur est momentanément injoignable.']];
        $id = $this->thread();
        $this->answers([$this->toolUse('t1', CloudBrowserTool::NAME, ['action' => 'open', 'url' => 'https://exemple.ci/contact']), $this->text('Voici ce que dit la page.')]);
        $this->say($id, 'Ouvre exemple.ci/contact');

        self::assertStringContainsString('`web_fetch`', $this->given('t1'));
        self::assertSame('Le navigateur est momentanément injoignable.', $this->only($this->events($id), 'tool-result')['result']['shown']);
    }

    public function testThePageIsSeenAsAPicture(): void
    {
        $id = $this->thread();
        $this->answers([
            $this->toolUse('b1', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/contact']),
            $this->toolUse('b2', 'cloud_browser', ['action' => 'look']),
            $this->text('Je la vois.'),
        ]);
        $this->say($id, 'Regarde');

        $result = array_last(array_last($this->streamed())['messages'])['content'][0];
        self::assertSame(['text', 'image'], array_column($result['content'], 'type'));
        self::assertSame(array_key_last($this->held()), $result['content'][1]['source']['file_id']);
        self::assertStringNotContainsString('iVBOR', $result['content'][0]['text']);
        $seen = array_last(array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'tool-result'))['data']['result']['preview_url'];
        self::assertSame(200, $this->request('GET', $seen, $this->a->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', $seen, $this->a->admin)->getStatusCode(), 'nobody else sees where it went');
        $page = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'];
        self::assertSame([], array_merge(...array_column($page, 'files'), ...array_column($page, 'generated_files')), 'for the agent, not a file for the creator');
    }

    public function testAHelperBrowsesOnItsSideAndCannotSend(): void
    {
        $id = $this->thread();
        $this->waiting = [self::HELD];
        $this->answers([
            $this->toolUse('b1', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/contact']),
            $this->toolUse('d1', 'delegate', ['tasks' => [['title' => 'Une part', 'instructions' => 'Va voir.']]]),
            $this->toolUse('h1', 'cloud_browser', ['action' => 'open', 'url' => 'https://exemple.ci/tarifs']),
            $this->toolUse('h2', 'cloud_browser', ['action' => 'send']),
            $this->text('Vu.'),
            $this->text('Fini.'),
        ]);
        $this->say($id, 'Compare');

        self::assertCount(2, $this->opened());
        self::assertStringContainsString('demande son clic', $this->given('h2'));
        self::assertNotContains('send', array_column(array_column($this->asked, 2), 'action'));
        $sessions = $this->connection()->fetchFirstColumn('SELECT browser_session FROM conversation ORDER BY browser_session');
        self::assertSame(['page-1', 'page-2'], $sessions);
    }

    /** @return list<array{string,string,array<string,mixed>}> */
    private function opened(): array
    {
        return array_values(array_filter($this->asked, static fn(array $a): bool => $a[1] === '/sessions'));
    }
}
