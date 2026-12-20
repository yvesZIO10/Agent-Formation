<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\UnknownOutcomeException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Learning\Application\Payouts;
use Learning\Application\Refunds;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Email\EmailService;
use Tests\Support\Fixtures;

/** Payouts and refunds of the market place: money leaves once, a click or an unclear answer never sends it twice. */
final class MarketMoneyOnceTest extends TestCase
{
    public function testAPayoutSentAgainByAnotherClickSendsNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn($this->failedPayout());
        $db->expects(self::once())->method('executeStatement')->with(self::stringContains('AND status = ? AND attempts = ?'))->willReturn(0);
        $paystack = $this->createMock(Paystack::class);
        $paystack->expects(self::never())->method('transfer');

        $this->expectException(InvalidArgumentException::class);
        (new Payouts($db, $paystack, $this->createStub(Refunds::class)))->retry(Uuid::fromBytes($this->failedPayout()['id'])->toString());
    }

    public function testATransferWithNoClearAnswerStaysSentAndCannotBeSentAgain(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturnOnConsecutiveCalls($this->failedPayout(), ['recipient_code' => 'RCP_1', 'bank_name' => 'Banque', 'last4' => '6789']);
        $db->method('executeStatement')->willReturn(1);
        $paystack = $this->createStub(Paystack::class);
        $paystack->method('transfer')->willThrowException(new UnknownOutcomeException('Paystack could not be reached'));
        $db->expects(self::once())->method('update')->with('payout', self::callback(static fn(array $set): bool => $set['status'] === 'sent' && str_contains((string) $set['failure'], 'peut-être parti')));

        (new Payouts($db, $paystack, $this->createStub(Refunds::class)))->retry(Uuid::fromBytes($this->failedPayout()['id'])->toString());
    }

    public function testARefundDecidedByAnotherClickRefundsNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn($this->requestedRefund());
        $db->expects(self::once())->method('executeStatement')->willReturn(0);
        $paystack = $this->createMock(Paystack::class);
        $paystack->expects(self::never())->method('refund');

        $this->expectException(InvalidArgumentException::class);
        $this->refunds($db, $paystack)->decide(Uuid::fromBytes($this->requestedRefund()['id'])->toString(), 'grant', null, Fixtures::userAndWorkspace()[0]);
    }

    public function testARefundRefusedThereWaitsAgainAndAnUnclearOneStaysTaken(): void
    {
        foreach ([[new PaymentException('Paystack refused the refund'), 1], [new UnknownOutcomeException('Paystack could not be reached'), 0]] as [$error, $putBack]) {
            $db = $this->createMock(Connection::class);
            $db->method('fetchAssociative')->willReturn($this->requestedRefund());
            $db->method('executeStatement')->willReturn(1);
            $db->expects(self::exactly($putBack))->method('update')->with('purchase_refund', ['status' => 'requested', 'decided_at' => null, 'decided_by' => null]);
            $paystack = $this->createStub(Paystack::class);
            $paystack->method('refund')->willThrowException($error);

            try {
                $this->refunds($db, $paystack)->decide(Uuid::fromBytes($this->requestedRefund()['id'])->toString(), 'grant', null, Fixtures::userAndWorkspace()[0]);
                self::fail('The refusal was swallowed.');
            } catch (PaymentException $thrown) {
                self::assertSame($error, $thrown);
            }
        }
    }

    public function testTheOwnerIsToldWhenThePayoutAccountChanges(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturn(false);
        $paystack = $this->createStub(Paystack::class);
        $paystack->method('banks')->willReturn([['code' => 'MTN', 'name' => 'MTN Mobile Money', 'type' => 'mobile_money', 'kind' => 'mobile_money']]);
        $paystack->method('createRecipient')->willReturn('RCP_1');
        $emails = $this->createMock(EmailService::class);
        $emails->expects(self::once())->method('sendTextOrFail')->with(['fixture@example.test'], self::anything(), self::stringContains('••••6789'));

        (new Payouts($db, $paystack, $this->createStub(Refunds::class), null, null, $emails))
            ->saveAccount($workspace, ['holder' => 'Awa Diop', 'account_number' => '0701236789', 'bank_code' => 'MTN'], $owner);
    }

    /** @return array<string,mixed> */
    private function failedPayout(): array
    {
        return ['id' => Uuid::fromString('0193a3c0-0000-7000-8000-000000000001')->getBytes(), 'status' => 'failed', 'attempts' => 1, 'workspace_id' => 'company', 'amount' => 12000];
    }

    /** @return array<string,mixed> */
    private function requestedRefund(): array
    {
        return [
            'id' => Uuid::fromString('0193a3c0-0000-7000-8000-000000000002')->getBytes(), 'status' => 'requested', 'reference' => 'mkt-1',
            'price' => 15000, 'title' => 'Excel', 'course_id' => 'course', 'user_id' => null, 'email' => null, 'first_name' => null, 'language' => null,
        ];
    }

    private function refunds(Connection $db, Paystack $paystack): Refunds
    {
        return new Refunds($db, $paystack, $this->createStub(EventDispatcherInterface::class));
    }
}
