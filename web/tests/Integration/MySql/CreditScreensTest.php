<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\Credits;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 4: a member refused for want of credit asks the owner in one click; the owner is told once when
 * the credit falls under 20 % of the plan's; the Subscription page says who spent what.
 */
final class CreditScreensTest extends HttpTestCase
{
    private Company $c;
    private RecordingTransport $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('ecrans');
        $this->mails = $this->service(TransportInterface::class);
        $this->mails->failing = false;
    }

    public function testAMemberAsksTheOwnerOnceAnHour(): void
    {
        $sent = count($this->mails->sent);
        $asked = $this->request('POST', "/api/workspaces/{$this->c->id()}/credits/request", $this->c->learner, []);
        self::assertSame(200, $asked->getStatusCode(), (string) $asked->getBody());
        self::assertCount($sent + 1, $this->mails->sent);
        $mail = $this->mails->sent[$sent]->getOriginalMessage();
        self::assertSame((string) $this->c->workspace->getOwner()->getEmail()?->value, $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('demande une recharge', (string) $mail->getSubject());

        $again = $this->request('POST', "/api/workspaces/{$this->c->id()}/credits/request", $this->c->learner, []);
        self::assertSame(429, $again->getStatusCode());
        self::assertCount($sent + 1, $this->mails->sent);
    }

    public function testTheOwnerIsToldOnceWhenTheCreditFallsUnderTwentyPercent(): void
    {
        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = 100 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $this->em()->clear();
        $credits = $this->service(Credits::class);
        $sent = count($this->mails->sent);

        $credits->consume($this->workspace(), null, 'text', 70);
        self::assertCount($sent, $this->mails->sent, '30 left: above the line');
        $credits->consume($this->workspace(), null, 'text', 15);
        self::assertCount($sent + 1, $this->mails->sent, '15 left: under it');
        self::assertStringContainsString('moins de 20 %', (string) $this->mails->sent[$sent]->getOriginalMessage()->getSubject());
        $credits->consume($this->workspace(), null, 'text', 5);
        self::assertCount($sent + 1, $this->mails->sent, 'once');
    }

    public function testTheOwnerSeesWhoSpentWhat(): void
    {
        $credits = $this->service(Credits::class);
        $credits->consume($this->workspace(), $this->c->creator, 'text', 12);
        $credits->consume($this->workspace(), $this->c->creator, 'voice', 3);
        $credits->consume($this->workspace(), null, 'storage', 1);

        $overview = $this->json($this->request('GET', '/api/billing/overview', $this->c->owner, [], ['X-Workspace-Id' => $this->c->id()]));
        $spent = $overview['spent'];
        self::assertSame([$this->c->creator->getId()->getValue()->toString(), null], array_column($spent, 'id'));
        self::assertEqualsWithDelta(15.0, $spent[0]['total'], 0.001);
        self::assertEqualsWithDelta(12.0, $spent[0]['kinds']['text'], 0.001);
        self::assertEqualsWithDelta(1.0, $spent[1]['kinds']['storage'], 0.001);
    }

    private function workspace(): WorkspaceEntity
    {
        return $this->scope()->global(fn() => $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId()));
    }
}
