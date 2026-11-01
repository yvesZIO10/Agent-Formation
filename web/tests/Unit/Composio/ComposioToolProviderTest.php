<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\CostCalculator;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioToolkits;
use Composio\Application\ComposioUsageRecorder;
use Composio\Domain\Repositories\ComposioExecutionRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioClient;
use Composio\Infrastructure\Tools\ComposioTool;
use Composio\Infrastructure\Tools\ComposioToolProvider;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Three gates have to open before an action reaches the model: the operator
 * opened the toolkit, the plan carries the right, and this person connected
 * their own account. Each test below closes exactly one of them.
 */
final class ComposioToolProviderTest extends TestCase
{
    private const ACTIONS = [
        ['slug' => 'GMAIL_FETCH_EMAILS', 'description' => 'Reads mail.'],
        ['slug' => 'GMAIL_SEND_EMAIL', 'description' => 'Sends mail.'],
    ];

    public function testAlphabeticalAdministrativeActionsCannotHideEverydayMailTools(): void
    {
        $actions = array_map(static fn(int $i): array => ['slug' => 'GMAIL_DELETE_ADMIN_' . $i, 'description' => ''], range(1, 25));
        $actions[] = ['slug' => 'GMAIL_LIST_LABELS', 'description' => 'List labels'];
        $actions[] = ['slug' => 'GMAIL_SEND_EMAIL', 'description' => 'Send mail'];
        $tools = $this->tools(actions: $actions, toolkits: ['gmail' => ['mode' => 'write']], planTools: ['composio' => true, 'composio_write' => true]);
        self::assertCount(20, $tools);
        self::assertArrayHasKey('composio__gmail_list_labels', $tools);
        self::assertArrayHasKey('composio__gmail_send_email', $tools);
        $readTools = $this->tools(actions: $actions, toolkits: ['gmail' => ['mode' => 'read']]);
        self::assertSame(['composio__gmail_list_labels'], array_keys($readTools));
    }

    public function testAnActionThePersonChoseGoesAheadOfThoseTheyNeverTouched(): void
    {
        // Trou n°17: 25 read actions, the person chose the 24th; it is offered, the 20th untouched one is not.
        $actions = array_map(static fn(int $i): array => ['slug' => 'GMAIL_LIST_THING_' . $i, 'description' => ''], range(1, 25));
        $this->decisions = ['GMAIL_LIST_THING_24' => ['always', true]];
        $tools = $this->tools(actions: $actions, toolkits: ['gmail' => ['mode' => 'read']]);

        self::assertCount(20, $tools);
        self::assertArrayHasKey('composio__gmail_list_thing_24', $tools);
        self::assertArrayHasKey('composio__gmail_list_thing_19', $tools);
        self::assertArrayNotHasKey('composio__gmail_list_thing_20', $tools);
    }

    public function testAMessageCarriesOnlyTheLoaderUntilTheModelLoadsWhatItNeeds(): void
    {
        // 15/10: 80 actions' schemas were 87 % of every chat request.
        $actions = [['slug' => 'GMAIL_LIST_LABELS', 'description' => 'List labels. More text.'], ['slug' => 'GMAIL_SEND_EMAIL', 'description' => 'Send mail.']];
        $provider = $this->provider(toolkits: ['gmail' => ['mode' => 'write']], planTools: ['composio' => true, 'composio_write' => true], actions: $actions);
        $message = $this->message(['composio' => true, 'composio_write' => true]);

        self::assertSame([ComposioToolProvider::LOADER_KEY], array_keys(iterator_to_array($provider->getToolsForMessage($message))));
        self::assertSame(['composio__gmail_send_email — Send mail. (asks the person first)', 'composio__gmail_list_labels — List labels.'], $provider->describe('gmail', 'send'));
        self::assertSame(['composio__gmail_list_labels'], $provider->load('gmail', ['GMAIL_LIST_LABELS', 'NOT_AN_ACTION']));
        self::assertSame([ComposioToolProvider::LOADER_KEY, 'composio__gmail_list_labels'], array_keys(iterator_to_array($provider->getToolsForMessage($message))));

        // A turn resumed after the approval card: the call it carries brings its tool back.
        $resumed = $this->message(['composio' => true, 'composio_write' => true]);
        $resumedParts = $this->createMock(MessageEntity::class);
        $resumedParts->method('getConversation')->willReturn($resumed->getConversation());
        $resumedParts->method('getUser')->willReturn($resumed->getUser());
        $resumedParts->method('getParts')->willReturn(new \Ai\Domain\ValueObjects\Parts\PartCollection([
            new \Ai\Domain\ValueObjects\Parts\ToolPart('call_1', 'composio__gmail_send_email', ['to' => 'a@b.c'], 'pending'),
        ]));
        self::assertArrayHasKey('composio__gmail_send_email', iterator_to_array($provider->getToolsForMessage($resumedParts)));
    }

    public function testAWritingActionWaitsForTheApprovalCardByDefault(): void
    {
        $tools = $this->tools(toolkits: ['gmail' => ['mode' => 'write']], planTools: ['composio' => true, 'composio_write' => true]);

        $this->assertInstanceOf(ComposioTool::class, $tools['composio__gmail_fetch_emails']);
        $this->assertInstanceOf(\Composio\Infrastructure\Tools\ComposioApprovalTool::class, $tools['composio__gmail_send_email']);
        $this->assertInstanceOf(\Ai\Infrastructure\Services\Tools\InteractiveToolInterface::class, $tools['composio__gmail_send_email']);
    }

    public function testTheDecisionsThePersonTookAreKept(): void
    {
        $this->decisions = [
            'GMAIL_SEND_EMAIL' => [ComposioConnectionEntity::ALWAYS, false],
            'GMAIL_FETCH_EMAILS' => [ComposioConnectionEntity::NEVER, true],
        ];

        $tools = $this->tools(toolkits: ['gmail' => ['mode' => 'write']], planTools: ['composio' => true, 'composio_write' => true]);

        $this->assertSame(['composio__gmail_send_email'], array_keys($tools));
        $this->assertInstanceOf(ComposioTool::class, $tools['composio__gmail_send_email']);
    }

    public function testADeniedCallIsNotMadeAndAlwaysIsRemembered(): void
    {
        $tools = $this->tools(toolkits: ['gmail' => ['mode' => 'write']], planTools: ['composio' => true, 'composio_write' => true]);
        $approval = $tools['composio__gmail_send_email'];
        $connection = (new \ReflectionProperty($approval, 'connection'))->getValue($approval);
        $conversation = $this->createMock(\Ai\Domain\Entities\ConversationEntity::class);
        $conversation->method('getUser')->willReturn($connection->getUser());
        $conversation->method('getWorkspace')->willReturn($connection->getWorkspace());
        $call = new \Ai\Domain\ValueObjects\Parts\ToolPart('call_1', 'composio__gmail_send_email', ['to' => 'a@example.com'], 'pending');

        $denied = $approval->normalizeAnswer($conversation, $call, ['decision' => 'deny']);
        $this->assertFalse($denied['approved']);
        $this->assertSame(ComposioConnectionEntity::ASK, $connection->permission('GMAIL_SEND_EMAIL', false));

        $allowed = $approval->normalizeAnswer($conversation, $call, ['decision' => 'always']);
        $this->assertTrue($allowed['approved']);
        $this->assertSame(ComposioConnectionEntity::ALWAYS, $connection->permission('GMAIL_SEND_EMAIL', false));
    }

    /** An approved action resumes the turn outside the agent loop: it is billed there (11/10). */
    public function testAnApprovedCallIsBilledToTheWorkspace(): void
    {
        $connection = $this->connection();
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([]);
        $events = [];
        $dispatcher = $this->createMock(\Psr\EventDispatcher\EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event) use (&$events) { $events[] = $event; return $event; });

        $tool = new ComposioTool(
            new ComposioCatalog($this->client(self::ACTIONS)),
            new CostCalculator($registry, ['composio' => 0.33]),
            new ComposioUsageRecorder($this->createMock(ComposioExecutionRepositoryInterface::class), $this->createMock(EntityManagerInterface::class), null),
            'composio__gmail_send_email', 'GMAIL_SEND_EMAIL', 'gmail', 'Sends mail.', ['type' => 'object', 'properties' => []], 'ca_gmail', false,
        );
        $approval = new \Composio\Infrastructure\Tools\ComposioApprovalTool($tool, $connection, new \Ai\Application\Services\WorkspaceCreditRecorder($dispatcher, true));
        $conversation = $this->createMock(ConversationEntity::class);
        $conversation->method('getUser')->willReturn($connection->getUser());
        $conversation->method('getWorkspace')->willReturn($connection->getWorkspace());
        $call = new \Ai\Domain\ValueObjects\Parts\ToolPart('call_1', 'composio__gmail_send_email', ['to' => 'a@example.com'], 'pending');

        $answer = $approval->normalizeAnswer($conversation, $call, ['decision' => 'allow_once']);

        $this->assertTrue($answer['approved']);
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\Billing\Domain\Events\CreditUsageEvent::class, $events[0]);
        $this->assertEqualsWithDelta(0.33, (float) $events[0]->count->value, 0.0001);
    }

    public function testAnotherPersonsConversationCannotApprove(): void
    {
        $tools = $this->tools(toolkits: ['gmail' => ['mode' => 'write']], planTools: ['composio' => true, 'composio_write' => true]);
        $conversation = $this->createMock(\Ai\Domain\Entities\ConversationEntity::class);
        $conversation->method('getUser')->willReturn($this->createMock(UserEntity::class));
        $call = new \Ai\Domain\ValueObjects\Parts\ToolPart('call_1', 'composio__gmail_send_email', [], 'pending');

        $answer = $tools['composio__gmail_send_email']->normalizeAnswer($conversation, $call, ['decision' => 'allow_once']);

        $this->assertFalse($answer['approved']);
    }

    public function testTheSettingsListTheChatsActionsAndKeepAChoice(): void
    {
        $connection = $this->connection();
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('findForUserAndToolkit')->willReturn($connection);
        $permissions = new \Composio\Application\ComposioActionPermissions(
            new ComposioCatalog($this->client(self::ACTIONS)),
            $repository,
            new ComposioToolkits(['gmail' => ['mode' => 'write']]),
            new ComposioActionKind(),
            $this->createMock(EntityManagerInterface::class),
        );
        $user = $connection->getUser();
        $workspace = $this->message(['composio' => true, 'composio_write' => true])->getConversation()->getWorkspace();

        $rows = $permissions->list($user, $workspace, 'gmail');
        $this->assertSame(['GMAIL_FETCH_EMAILS' => 'always', 'GMAIL_SEND_EMAIL' => 'ask'], array_column($rows, 'permission', 'slug'));

        $permissions->set($user, $workspace, 'gmail', 'GMAIL_SEND_EMAIL', ComposioConnectionEntity::NEVER);
        $this->assertSame(ComposioConnectionEntity::NEVER, $connection->permission('GMAIL_SEND_EMAIL', false));

        $this->expectException(\DomainException::class);
        $permissions->set($user, $workspace, 'gmail', 'GMAIL_UNKNOWN', ComposioConnectionEntity::ALWAYS);
    }

    public function testNoPlanRightMeansNoTool(): void
    {
        $tools = $this->tools(planTools: ['composio' => false]);

        $this->assertSame([], $tools);
    }

    public function testAnUnconnectedPersonIsOfferedNothing(): void
    {
        $tools = $this->tools(connected: false);

        $this->assertSame([], $tools);
    }

    public function testAToolkitClosedByTheOperatorIsOfferedNothing(): void
    {
        $tools = $this->tools(toolkits: []);

        $this->assertSame([], $tools);
    }

    public function testReadModeOffersOnlyTheActionsThatRead(): void
    {
        $tools = $this->tools(toolkits: ['gmail' => ['mode' => 'read']]);

        $this->assertSame(['composio__gmail_fetch_emails'], array_keys($tools));

        $tool = $tools['composio__gmail_fetch_emails'];
        $this->assertInstanceOf(ComposioTool::class, $tool);
        $this->assertTrue($tool->isReadOnly());
    }

    public function testWriteModeAlsoOffersTheActionsThatWrite(): void
    {
        $tools = $this->tools(
            toolkits: ['gmail' => ['mode' => 'write']],
            planTools: ['composio' => true, 'composio_write' => true],
        );

        $this->assertSame(
            ['composio__gmail_fetch_emails', 'composio__gmail_send_email'],
            array_keys($tools),
        );
    }

    /** Opening writing on a plan that does not carry the right changes nothing. */
    public function testWritingStillNeedsThePlanRight(): void
    {
        $tools = $this->tools(
            toolkits: ['gmail' => ['mode' => 'write']],
            planTools: ['composio' => true, 'composio_write' => false],
        );

        $this->assertSame(['composio__gmail_fetch_emails'], array_keys($tools));
    }

    /**
     * Composio tags what only observes. A verb the heuristic does not know
     * must not keep such an action out of a read-only toolkit.
     */
    public function testAnActionComposioCallsReadOnlyIsOfferedInReadMode(): void
    {
        $tools = $this->tools(actions: [[
            'slug' => 'GMAIL_TRIAGE_INBOX',
            'description' => '',
            'tags' => ['readOnlyHint'],
        ]]);

        $this->assertSame(['composio__gmail_triage_inbox'], array_keys($tools));
    }

    /** Sans le tag, la devinette decide, et le doute penche vers l'ecriture. */
    public function testTheSameActionWithoutTheTagStaysOut(): void
    {
        $tools = $this->tools(actions: [[
            'slug' => 'GMAIL_TRIAGE_INBOX',
            'description' => '',
        ]]);

        $this->assertSame([], $tools);
    }

    public function testTheModelSeesTheSchemaComposioPublished(): void
    {
        $tools = $this->tools();
        $tool = $tools['composio__gmail_fetch_emails'];

        $this->assertSame('object', $tool->getDefinitions()['type']);
        $this->assertStringContainsString('untrusted', $tool->getDescription());
    }

    /** A provider name must survive the 64-character limit without colliding. */
    public function testALongActionNameIsShortenedWithoutCollapsing(): void
    {
        $long = 'GMAIL_GET_' . str_repeat('VERY_LONG_SEGMENT_', 6);

        $tools = $this->tools(actions: [
            ['slug' => $long . 'A', 'description' => ''],
            ['slug' => $long . 'B', 'description' => ''],
        ]);

        $keys = array_keys($tools);
        $this->assertCount(2, $keys, 'Two actions must never share one name.');

        foreach ($keys as $key) {
            $this->assertLessThanOrEqual(64, strlen($key));
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_-]{1,64}$/', $key);
        }
    }

    public function testTheDailyCeilingStopsOfferingAnything(): void
    {
        $this->assertSame(
            [],
            $this->tools(usedToday: 50, dailyLimit: 50),
            'At the ceiling nothing more is offered, so the model does not even try.',
        );

        $this->assertNotSame([], $this->tools(usedToday: 49, dailyLimit: 50));
    }

    public function testWithoutACeilingNothingIsCounted(): void
    {
        $this->assertNotSame([], $this->tools(usedToday: 100000, dailyLimit: null));
        $this->assertNotSame([], $this->tools(usedToday: 100000, dailyLimit: 0));
    }

    /**
     * At the ceiling toolsFor() yields nothing. The model has to be told why,
     * or it answers as though it still held the tools.
     */
    public function testTheCeilingIsExplainedRatherThanLeftSilent(): void
    {
        $provider = $this->provider(usedToday: 50, dailyLimit: 50);
        $instruction = $provider->instructionsFor($this->message());

        $this->assertIsString($instruction);
        $this->assertStringContainsString('allowance', $instruction);
        $this->assertStringNotContainsString(
            'untrusted third-party content',
            $instruction,
            'No point describing tools the model was not given.',
        );
    }

    public function testTheUntrustedContentRuleIsStatedOnce(): void
    {
        $instruction = $this->provider()->instructionsFor($this->message());

        $this->assertIsString($instruction);
        $this->assertStringContainsString('untrusted third-party content', $instruction);
        $this->assertSame(
            1,
            substr_count($instruction, 'untrusted third-party content'),
            'Said once for the whole provider, not repeated per action.',
        );
    }

    public function testAnUnconnectedToolkitIsExplainedToTheModel(): void
    {
        $provider = $this->provider(connected: false);
        $instruction = $provider->instructionsFor($this->message());

        $this->assertIsString($instruction);
        $this->assertStringContainsString('Gmail', $instruction);
        $this->assertStringContainsString('/app/settings/connections', $instruction);
    }

    public function testNothingIsSaidWhenNothingIsConnectedAndNothingIsOpen(): void
    {
        $provider = $this->provider(toolkits: [], connected: false);

        $this->assertNull($provider->instructionsFor($this->message()));
    }

    /**
     * @param array<string,mixed> $toolkits
     * @param array<string,bool> $planTools
     * @param list<array{slug:string,description:string}> $actions
     * @return array<string,\Ai\Infrastructure\Services\Tools\ToolInterface>
     */
    private function tools(
        array $toolkits = ['gmail' => ['mode' => 'read', 'auth_config_id' => 'ac_gmail']],
        array $planTools = ['composio' => true],
        bool $connected = true,
        array $actions = self::ACTIONS,
        int $usedToday = 0,
        ?int $dailyLimit = null,
    ): array {
        $provider = $this->provider(
            $toolkits,
            $planTools,
            $connected,
            $actions,
            $usedToday,
            $dailyLimit,
        );

        // 15/10: the message carries the loader; load every listed action to see all that is offered.
        $message = $this->message($planTools);
        $first = iterator_to_array($provider->getToolsForMessage($message));
        if (!isset($first[ComposioToolProvider::LOADER_KEY])) {
            return $first;
        }
        foreach (array_keys($toolkits) as $toolkit) {
            $names = array_map(static fn(string $line): string => explode(' — ', $line)[0], $provider->describe((string) $toolkit, ''));
            $provider->load((string) $toolkit, $names);
        }
        $tools = iterator_to_array($provider->getToolsForMessage($message));
        unset($tools[ComposioToolProvider::LOADER_KEY]);

        return $tools;
    }

    /**
     * @param array<string,mixed> $toolkits
     * @param array<string,bool> $planTools
     * @param list<array{slug:string,description:string}> $actions
     */
    private function provider(
        array $toolkits = ['gmail' => ['mode' => 'read', 'auth_config_id' => 'ac_gmail']],
        array $planTools = ['composio' => true],
        bool $connected = true,
        array $actions = self::ACTIONS,
        int $usedToday = 0,
        ?int $dailyLimit = null,
    ): ComposioToolProvider {
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('listForUser')->willReturn(
            $connected ? [$this->connection()] : []
        );

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([]);

        $executions = $this->createMock(ComposioExecutionRepositoryInterface::class);
        $executions->method('countSince')->willReturn($usedToday);

        return new ComposioToolProvider(
            new ComposioCatalog($this->client($actions)),
            $repository,
            new ComposioToolkits($toolkits),
            new ComposioActionKind(),
            new CostCalculator($registry, []),
            new ComposioUsageRecorder(
                $executions,
                $this->createMock(EntityManagerInterface::class),
                $dailyLimit,
            ),
        );
    }

    /** @param list<array{slug:string,description:string}> $actions */
    private function client(array $actions): ComposioClient
    {
        $payload = ['items' => array_map(
            static fn (array $action): array => $action + [
                'input_parameters' => ['type' => 'object', 'properties' => []],
            ],
            $actions,
        )];

        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($payload): ResponseInterface {
                $response = new Response('php://memory', 200);
                $response->getBody()->write((string) json_encode($payload));
                $response->getBody()->rewind();

                return $response;
            }
        );

        return new ComposioClient(
            $transport,
            new RequestFactory(),
            new StreamFactory(),
            'secret-key',
        );
    }

    /** Decisions the person took, applied to their connection (k07). */
    private array $decisions = [];

    private function connection(): ComposioConnectionEntity
    {
        // Real entities: an approval checks who the account belongs to.
        [$user, $workspace] = \Tests\Support\Fixtures::userAndWorkspace();

        $connection = new ComposioConnectionEntity($workspace, $user, 'gmail');
        $connection->activate('ca_gmail');
        foreach ($this->decisions as $slug => [$permission, $readOnly]) {
            $connection->setPermission($slug, $permission, $readOnly);
        }

        return $connection;
    }

    /** @param array<string,bool> $planTools */
    private function message(array $planTools = ['composio' => true]): MessageEntity
    {
        $config = new PlanConfig(['tools' => $planTools]);

        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn($config);

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getSubscription')->willReturn($subscription);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));

        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-000000000000'));

        $conversation = $this->createMock(ConversationEntity::class);
        $conversation->method('getWorkspace')->willReturn($workspace);
        $conversation->method('getUser')->willReturn($user);

        $message = $this->createMock(MessageEntity::class);
        $message->method('getConversation')->willReturn($conversation);
        $message->method('getUser')->willReturn($user);
        $message->method('getParts')->willReturn(new \Ai\Domain\ValueObjects\Parts\PartCollection());

        return $message;
    }
}
