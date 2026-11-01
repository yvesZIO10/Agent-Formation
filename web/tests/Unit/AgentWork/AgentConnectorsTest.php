<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\AgentConnectors;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\PlanConfig;
use Composio\Application\ComposioActionKind;
use Composio\Application\ComposioToolkits;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Les connecteurs d'une routine : ce que l'admin permet, que la personne a connecté, avec les verrous d'écriture du chat. */
final class AgentConnectorsTest extends TestCase
{
    private const ACTIONS = [
        ['slug' => 'GMAIL_SEND_EMAIL', 'description' => 'Send an e-mail.'],
        ['slug' => 'GMAIL_FETCH_EMAILS', 'description' => 'Fetch e-mails.'],
    ];

    public function testARunGetsOnlyTheAllowedConnectedToolsBoundToThePersonsConnection(): void
    {
        $connection = $this->connection('gmail');
        $connectors = $this->connectors(['gmail' => ['mode' => 'write'], 'slack' => ['mode' => 'read']], $connection);

        $run = $connectors->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail', 'slack']);

        // Slack is chosen but not allowed to this Agent: it is not offered.
        self::assertSame(['composio__gmail_fetch_emails', 'composio__gmail_send_email'], array_keys($run['tools']));
        self::assertSame('composio', $run['tools']['composio__gmail_send_email']['handler']);
        self::assertFalse($run['tools']['composio__gmail_send_email']['read_only']);
        self::assertSame(['connection_id' => (string) $connection->getId()], $run['connections']['composio__gmail_fetch_emails']);
    }

    /** 27/10: a read the person set to « Requires approval » is offered, marked to wait for them. */
    public function testAReadThePersonWantsToApproveIsMarkedToAsk(): void
    {
        $connection = $this->connection('gmail');
        $connection->setPermission('GMAIL_FETCH_EMAILS', ComposioConnectionEntity::ASK, true);
        $run = $this->connectors(['gmail' => ['mode' => 'read']], $connection)
            ->forRun($this->workspace(['composio' => true]), $this->user(), ['gmail'], ['gmail'], false);

        self::assertTrue($run['tools']['composio__gmail_fetch_emails']['asks']);
        self::assertTrue($run['tools']['composio__gmail_fetch_emails']['read_only']);
    }

    public function testWritingStaysClosedWithoutThePlanOrTheToolkitAllowingIt(): void
    {
        $readOnlyPlan = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => true, 'composio_write' => false]), $this->user(), ['gmail'], ['gmail']);
        $readOnlyToolkit = $this->connectors(['gmail' => ['mode' => 'read']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail']);

        self::assertSame(['composio__gmail_fetch_emails'], array_keys($readOnlyPlan['tools']));
        self::assertSame(['composio__gmail_fetch_emails'], array_keys($readOnlyToolkit['tools']));

        // A run nobody watches only reads, even where writing is open (recette t07, 30/09).
        $unattended = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail'], false);
        self::assertSame(['composio__gmail_fetch_emails'], array_keys($unattended['tools']));
    }

    public function testNothingIsOfferedWithoutComposioInThePlanOrAConnection(): void
    {
        $noPlan = $this->connectors(['gmail' => ['mode' => 'write']], $this->connection('gmail'))
            ->forRun($this->workspace(['composio' => false]), $this->user(), ['gmail'], ['gmail']);
        $notConnected = $this->connectors(['gmail' => ['mode' => 'write']], null)
            ->forRun($this->workspace(['composio' => true, 'composio_write' => true]), $this->user(), ['gmail'], ['gmail']);

        self::assertSame(['tools' => [], 'connections' => []], $noPlan);
        self::assertSame(['tools' => [], 'connections' => []], $notConnected);
    }

    /** t07 (06/10): an unplugged Gmail is named before the run, so the routine waits instead of answering « not done ». */
    public function testARoutineKnowsWhichOfItsConnectorsWouldNotReachTheRun(): void
    {
        $plan = $this->workspace(['composio' => true]);

        self::assertSame([], $this->connectors(['gmail' => ['mode' => 'read']], $this->connection('gmail'))->missing($plan, $this->user(), ['gmail']));
        self::assertSame(['Gmail'], $this->connectors(['gmail' => ['mode' => 'read']], null)->missing($plan, $this->user(), ['gmail']));
        self::assertSame(['Gmail'], $this->connectors(['gmail' => ['mode' => 'read']], $this->connection('gmail'))->missing($this->workspace(['composio' => false]), $this->user(), ['gmail']));
        self::assertSame([], $this->connectors(['gmail' => ['mode' => 'read']], null)->missing($plan, $this->user(), []));
    }

    public function testTheFormSeesWhatIsOpenAndWhatThePersonConnected(): void
    {
        $connectors = $this->connectors(['gmail' => ['mode' => 'write'], 'slack' => ['mode' => 'read']], $this->connection('gmail'));

        self::assertSame([
            ['toolkit' => 'gmail', 'label' => 'Gmail', 'logo' => null, 'connected' => true],
            ['toolkit' => 'slack', 'label' => 'Slack', 'logo' => null, 'connected' => false],
        ], $connectors->offered($this->workspace(['composio' => true]), $this->user()));
        // A routine only reads with its connectors, whatever the plan opens (r03): the form announces no writing.
        self::assertSame([], array_column($connectors->offered($this->workspace(['composio' => true, 'composio_write' => true]), $this->user()), 'writes'));
        self::assertSame([], $connectors->offered($this->workspace(['composio' => false]), $this->user()));
    }

    private function connectors(array $toolkits, ?ComposioConnectionEntity $connection): AgentConnectors
    {
        $repository = $this->createMock(ComposioConnectionRepositoryInterface::class);
        $repository->method('findForUserAndToolkit')->willReturnCallback(fn ($ws, $user, string $toolkit) => $connection?->getToolkit() === $toolkit ? $connection : null);
        $repository->method('listForUser')->willReturn($connection ? [$connection] : []);

        return new AgentConnectors(new ComposioCatalog($this->client()), $repository, new ComposioToolkits($toolkits), new ComposioActionKind());
    }

    private function client(): ComposioClient
    {
        $payload = ['items' => array_map(static fn (array $action): array => $action + ['input_parameters' => ['type' => 'object', 'properties' => []]], self::ACTIONS)];
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturnCallback(function () use ($payload) {
            $response = new Response('php://memory', 200);
            $response->getBody()->write((string) json_encode($payload));
            $response->getBody()->rewind();
            return $response;
        });

        return new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'secret-key');
    }

    private function connection(string $toolkit): ComposioConnectionEntity
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasUser')->willReturn(true);
        $connection = new ComposioConnectionEntity($workspace, $this->createMock(UserEntity::class), $toolkit);
        $connection->activate('ca_' . $toolkit);

        return $connection;
    }

    /** @param array<string,bool> $tools */
    private function workspace(array $tools): WorkspaceEntity
    {
        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn(new PlanConfig(['tools' => $tools]));
        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('getSubscription')->willReturn($subscription);
        $workspace->method('getId')->willReturn(new Id('018f2c11-1111-7000-8000-000000000000'));

        return $workspace;
    }

    private function user(): UserEntity
    {
        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('018f2c11-0000-7000-8000-000000000000'));

        return $user;
    }
}
