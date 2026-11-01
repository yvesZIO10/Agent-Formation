<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Avatawork\Paystack\TransactionVerifier;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use PHPUnit\Framework\TestCase;

final class PaystackTransactionVerifierTest extends TestCase
{
    private const REFERENCE = 'AW-ORDER.123=ok';
    private const ORDER_ID = 'f352ca99-0dda-4e42-9360-92ad70ab9ed4';
    private const PLAN_ID = '0976206c-4bd5-48cd-b08a-c10313aedbf6';
    private const AMOUNT = 12500;
    private const CURRENCY = 'XOF';
    private const EMAIL = 'owner@example.com';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3)
            . '/packages/avatawork/paystack/src/TransactionVerifier.php';
    }

    public function testAcceptsOnlyTheExpectedImmutableTransactionFacts(): void
    {
        $transaction = $this->transaction();

        self::assertSame(
            $transaction,
            $this->verifier()->verify(
                $transaction,
                self::REFERENCE,
                self::ORDER_ID,
                self::PLAN_ID,
                self::AMOUNT,
                self::CURRENCY,
                strtoupper(self::EMAIL),
            ),
        );
    }

    /** @dataProvider invalidReferences */
    public function testRejectsUnsafeCallbackReferences(mixed $reference): void
    {
        $this->expectException(PaymentException::class);

        $this->verifier()->validateReference($reference);
    }

    /** @return iterable<string,array{0:mixed}> */
    public function invalidReferences(): iterable
    {
        yield 'missing' => [null];
        yield 'array pollution' => [['reference']];
        yield 'path traversal' => ['../transaction'];
        yield 'encoded slash' => ['order%2Fother'];
        yield 'control characters' => ["order\r\nInjected: value"];
        yield 'too long' => [str_repeat('a', 101)];
    }

    /** @dataProvider invalidTransactions */
    public function testRejectsAnyMismatchedOrAmbiguousFact(mixed $transaction): void
    {
        $this->expectException(PaymentException::class);

        $this->verifier()->verify(
            $transaction,
            self::REFERENCE,
            self::ORDER_ID,
            self::PLAN_ID,
            self::AMOUNT,
            self::CURRENCY,
            self::EMAIL,
        );
    }

    /** @return iterable<string,array{0:mixed}> */
    public function invalidTransactions(): iterable
    {
        yield 'non-object payload' => [null];
        yield 'failed status' => [$this->transaction(status: 'failed')];
        yield 'substituted reference' => [
            $this->transaction(reference: 'AW-OTHER'),
        ];
        yield 'string amount is ambiguous' => [
            $this->transaction(amount: (string) self::AMOUNT),
        ];
        yield 'modified amount' => [$this->transaction(amount: 1)];
        yield 'modified currency' => [$this->transaction(currency: 'NGN')];
        yield 'modified order' => [
            $this->transaction(orderId: '72fe9518-6ab0-42ef-beb7-cd2b64169efa'),
        ];
        yield 'modified plan' => [
            $this->transaction(planId: '5c71ce4c-fc2c-4318-aed3-2f0bb91e9054'),
        ];
        yield 'modified beneficiary' => [
            $this->transaction(email: 'attacker@example.com'),
        ];
        yield 'invalid transaction id' => [$this->transaction(id: 0)];
    }

    private function verifier(): TransactionVerifier
    {
        return new TransactionVerifier();
    }

    private function transaction(
        string $status = 'success',
        string $reference = self::REFERENCE,
        int|string $amount = self::AMOUNT,
        string $currency = self::CURRENCY,
        string $orderId = self::ORDER_ID,
        string $planId = self::PLAN_ID,
        string $email = self::EMAIL,
        int|string $id = 92837465,
    ): object {
        return (object) [
            'id' => $id,
            'status' => $status,
            'reference' => $reference,
            'amount' => $amount,
            'currency' => $currency,
            'metadata' => (object) [
                'order_id' => $orderId,
                'plan_snapshot_id' => $planId,
            ],
            'customer' => (object) [
                'email' => $email,
            ],
        ];
    }
}
