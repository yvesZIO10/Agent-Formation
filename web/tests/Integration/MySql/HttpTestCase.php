<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\MemberCap;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Router\Mapper\AttributeMapper;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\Uri;
use Presentation\Jwt\UserJwt;
use Presentation\ServerRequestHandler;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\ValueObjects\Email as InvitationEmail;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Requests through the real router and middlewares, on MySQL. Each request
 * starts as a new PHP process would: empty unit of work, no current workspace.
 * The rollback of MySqlTestCase stands in for the transactions of production,
 * so ResponsePersistenceFinalizer (which refuses an open one) is replayed here.
 */
abstract class HttpTestCase extends MySqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->scope()->disable();

        // Without it the router parses all of src/ on each request.
        $this->service(AttributeMapper::class)->enableCaching();
    }

    protected function tearDown(): void
    {
        $this->scope()->reset();
        $this->em()->clear();
        parent::tearDown();
    }

    protected function em(): EntityManagerInterface
    {
        return $this->service(EntityManagerInterface::class);
    }

    protected function scope(): WorkspaceScope
    {
        return $this->service(WorkspaceScope::class);
    }

    /** @param array<string,mixed>|string $body An array is sent as JSON, a string as it is. */
    protected function request(
        string $method,
        string $path,
        ?UserEntity $user,
        array|string $body = [],
        array $headers = [],
        array $files = [],
    ): ResponseInterface {
        $this->em()->clear();
        $this->scope()->reset();

        $request = (new ServerRequest())
            ->withMethod($method)
            ->withUri(new Uri('https://app.example.test' . $path));
        parse_str($request->getUri()->getQuery(), $query);
        $request = $request->withQueryParams($query);

        if ($user !== null) {
            // Signed for the row as stored: an earlier request may have changed it.
            $stored = $this->scope()->global(fn() => $this->em()->find(UserEntity::class, $user->getId()));
            $request = $request->withHeader(
                'Authorization',
                'Bearer ' . (new UserJwt($stored))->getJwtString()
            );
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if (is_string($body)) {
            // A raw body, an image for instance: its type comes with the headers.
            $request = $request->withBody((new StreamFactory())->createStream($body));
        } elseif ($body !== []) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        }

        if ($files !== []) {
            $request = $request->withUploadedFiles($files);
        }

        $response = $this->service(ServerRequestHandler::class)->handle($request);

        if ($response->getStatusCode() < 400) {
            $this->em()->flush();
        }
        $this->em()->clear();
        $this->scope()->disable();

        return $response;
    }

    /** @return array<string,mixed> */
    protected function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    protected function user(string $email): UserEntity
    {
        $user = new UserEntity(new Email($email), new FirstName('Test'), new LastName('Person'));
        $user->verifyEmail($user->getEmailVerificationToken());
        $this->em()->persist($user);

        return $user;
    }

    /**
     * A complete company, flushed: the four roles, a team with the learner in
     * it, a pending invitation, a subscription and an order.
     */
    /** A meter at the rates the founder would set: 1000 credits a dollar, 20 % of margin, 600 francs a dollar. */
    protected function meter(): \Billing\Application\Services\CreditMeter
    {
        $rates = new \Billing\Application\Services\CreditRates($this->em(), $this->service(\Ai\Application\AiModels::class), $this->service(\Ai\Infrastructure\OpenRouterCatalog::class), 1000, 20, 600);

        return new \Billing\Application\Services\CreditMeter($this->service(\Billing\Application\Services\Credits::class), $rates, $this->scope(), $this->em());
    }

    protected function company(string $slug, ?int $memberCap = null): Company
    {
        $owner = $this->user("owner@$slug.test");
        $workspace = $owner->createWorkspace(new Name("Societe $slug"));

        $members = [];
        foreach ([WorkspaceMembershipRole::ADMIN, WorkspaceMembershipRole::CREATOR, WorkspaceMembershipRole::LEARNER] as $role) {
            $member = $this->user("{$role->value}@$slug.test");
            $workspace->addUser($member, $role);
            $member->setCurrentWorkspace($workspace);
            $members[] = $member;
        }

        $team = $workspace->addTeam(new Name("Equipe $slug"));
        $team->addUser($members[2]);

        $plan = new PlanEntity(new Title("Plan $slug"), new Price(5000), BillingCycle::MONTHLY);
        $plan->setMemberCap(new MemberCap($memberCap));
        // Crédit unifié: a company with no credit is refused before any call to Claude; the tests' have plenty.
        $plan->setCredits(1_000_000, 0);
        $snapshot = $plan->getSnapshot();
        $this->em()->persist($plan);
        $this->em()->persist($snapshot);

        $subscription = new SubscriptionEntity($workspace, $snapshot);
        $subscription->grantPeriod();
        $workspace->subscribe($subscription);
        $invitation = $workspace->invite(new InvitationEmail("guest@$slug.test"));
        $order = new OrderEntity($workspace, $plan, CurrencyCode::from('XOF'));
        $this->em()->persist($subscription);
        $this->em()->persist($order);

        $this->em()->flush();

        return new Company(
            $workspace,
            $owner,
            $members[0],
            $members[1],
            $members[2],
            $team,
            $invitation,
            (string) $invitation->getToken(),
            $subscription,
            $order,
        );
    }
}

final readonly class Company
{
    public function __construct(
        public WorkspaceEntity $workspace,
        public UserEntity $owner,
        public UserEntity $admin,
        public UserEntity $creator,
        public UserEntity $learner,
        public TeamEntity $team,
        public WorkspaceInvitationEntity $invitation,
        public string $invitationToken,
        public SubscriptionEntity $subscription,
        public OrderEntity $order,
    ) {
    }

    public function id(): string
    {
        return (string) $this->workspace->getId();
    }
}
