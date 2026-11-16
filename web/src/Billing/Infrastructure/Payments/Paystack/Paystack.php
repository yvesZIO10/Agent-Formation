<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Paystack;

use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Helper;
use Billing\Infrastructure\Payments\OffsitePaymentGatewayInterface;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Override;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * Paystack in XOF, without its Subscriptions API: the card is charged by its
 * authorization code when a period is due (SubscriptionRenewalService), and
 * mobile money, which has no reusable authorization, stays prepaid.
 */
class Paystack implements OffsitePaymentGatewayInterface
{
    public const LOOKUP_KEY = 'paystack';

    /** Paystack wants XOF multiplied by 100, although XOF has no subunit. */
    private const SUBUNITS = 100;

    public function __construct(
        private PaystackClient $client,
        private Helper $helper,
        private UriFactoryInterface $uris,
        private EncrypterInterface $encrypter,
    ) {
    }

    /** The reference is ours and derives from the order: what comes back in a URL proves nothing. */
    public static function orderReference(OrderEntity $order): string
    {
        return 'ord-' . $order->getId();
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->client->secretKey() !== '';
    }

    #[Override]
    public function getName(): string
    {
        return 'Paystack';
    }

    #[Override]
    public function getLogo(): string
    {
        return '';
    }

    #[Override]
    public function getButtonBackgroundColor(): string
    {
        return '#011B33';
    }

    #[Override]
    public function getButtonTextColor(): string
    {
        return '#ffffff';
    }

    #[Override]
    public function purchase(OrderEntity $order): UriInterface
    {
        $email = $order->getWorkspace()->getOwner()->getEmail()?->value;
        if ($email === null) {
            throw new PaymentException('The owner has no e-mail address');
        }

        [, $answer] = $this->client->send('POST', '/transaction/initialize', [
            'amount' => $this->amountOf($order),
            'email' => $email,
            'currency' => CurrencyCode::XOF->value,
            'reference' => self::orderReference($order),
            'callback_url' => $this->helper->generateReturnUrl($order, self::LOOKUP_KEY),
            'metadata' => json_encode([
                'order_id' => (string) $order->getId(),
                'cancel_action' => $this->helper->generateCancelUrl($order, self::LOOKUP_KEY),
            ], JSON_THROW_ON_ERROR),
        ]);

        $url = $answer->data->authorization_url ?? null;
        if (($answer->status ?? null) !== true || !is_string($url)) {
            throw new PaymentException('Paystack refused to start the payment');
        }

        return $this->uris->createUri($url);
    }

    /**
     * A payment of the market place (lot 6, palier 6, PR 3): its page at Paystack, for an amount in CFA francs.
     * Its outcome is read by verify(), never from what comes back in the URL.
     *
     * @throws PaymentException When Paystack does not start it.
     */
    public function startTransaction(string $reference, string $email, int $francs, string $callbackUrl): string
    {
        [, $answer] = $this->client->send('POST', '/transaction/initialize', [
            'amount' => $francs * self::SUBUNITS,
            'email' => $email,
            'currency' => CurrencyCode::XOF->value,
            'reference' => $reference,
            'callback_url' => $callbackUrl,
        ]);
        $url = $answer->data->authorization_url ?? null;
        if (($answer->status ?? null) !== true || !is_string($url)) {
            throw new PaymentException('Paystack refused to start the payment');
        }

        return $url;
    }

    /**
     * A refund of a purchase of the market place, of this amount in CFA francs: what Paystack calls it. Done or not
     * is told later by its webhook.
     *
     * @throws PaymentException When Paystack does not take it.
     */
    public function refund(string $reference, int $francs, string $note): string
    {
        [, $answer] = $this->client->send('POST', '/refund', [
            'transaction' => $reference,
            'amount' => $francs * self::SUBUNITS,
            'currency' => CurrencyCode::XOF->value,
            'merchant_note' => mb_substr($note, 0, 200),
        ]);
        $id = $answer->data->id ?? null;
        if (($answer->status ?? null) !== true || !is_scalar($id)) {
            throw new PaymentException('Paystack refused the refund');
        }

        return (string) $id;
    }

    /** CFA francs, from the subunits Paystack counts in. */
    public static function francs(int $subunits): int
    {
        return intdiv($subunits, self::SUBUNITS);
    }

    /** @param array<string,mixed> $params Ignored: only the verification API decides. */
    #[Override]
    public function completePurchase(OrderEntity $order, array $params = []): string
    {
        $reference = self::orderReference($order);
        $transaction = $this->verify($reference);

        if (($transaction->status ?? null) !== 'success') {
            throw new PaymentException('The transaction is not paid');
        }

        $this->assertAmount($transaction, $reference, $this->amountOf($order));
        $this->holdAuthorization($order, $transaction);

        return $reference;
    }

    /**
     * The transaction as Paystack has it, whatever anyone told us.
     *
     * @return object|null Null when Paystack does not know the reference.
     * @throws PaymentException When the answer says nothing either way.
     */
    public function verify(string $reference): ?object
    {
        [$status, $answer] = $this->client->send('GET', '/transaction/verify/' . rawurlencode($reference));

        if (($answer->status ?? null) === true && is_object($answer->data ?? null)) {
            return $answer->data;
        }

        if ($status === 400 || $status === 404) {
            return null;
        }

        throw new PaymentException('Paystack could not verify the transaction');
    }

    /** @throws PaymentException When the transaction is not exactly the one expected. */
    public function assertAmount(object $transaction, string $reference, int $amount): void
    {
        if (
            ($transaction->reference ?? null) !== $reference
            || ($transaction->amount ?? null) !== $amount
            || ($transaction->currency ?? null) !== CurrencyCode::XOF->value
        ) {
            throw new PaymentException('The transaction does not match what was due');
        }
    }

    /**
     * Charges the stored card. The outcome is read afterwards from verify():
     * an answer here, or none, settles nothing.
     *
     * @throws PaymentException When the outcome is unknown.
     */
    public function chargeAuthorization(SubscriptionEntity $subscription, string $reference): void
    {
        $this->client->send('POST', '/transaction/charge_authorization', [
            'authorization_code' => $this->encrypter->decrypt(
                (string) $subscription->getPaymentAuthorization(),
                self::encryptionContext($subscription->getWorkspace()->getId()),
            ),
            'email' => $subscription->getPaymentAuthorizationEmail(),
            'amount' => $this->renewalAmountOf($subscription),
            'currency' => CurrencyCode::XOF->value,
            'reference' => $reference,
        ]);
    }

    /** The seats of the next period at the price of the plan, with the coupon and tax of the first order. */
    public function renewalAmountOf(SubscriptionEntity $subscription): int
    {
        return OrderEntity::renewalOf($subscription)->getTotalPrice()->value * self::SUBUNITS;
    }

    /**
     * Charges seats added during the period on the card kept for the renewals,
     * at once, as Claude Team. The outcome is read by completePurchase() and
     * the webhook, by the reference of the order: an answer here settles nothing.
     *
     * @throws PaymentException When the outcome is unknown.
     */
    public function chargeOrder(OrderEntity $order, SubscriptionEntity $subscription): void
    {
        $this->client->send('POST', '/transaction/charge_authorization', [
            'authorization_code' => $this->encrypter->decrypt(
                (string) $subscription->getPaymentAuthorization(),
                self::encryptionContext($subscription->getWorkspace()->getId()),
            ),
            'email' => $subscription->getPaymentAuthorizationEmail(),
            'amount' => $this->amountOf($order),
            'currency' => CurrencyCode::XOF->value,
            'reference' => self::orderReference($order),
        ]);
    }

    /** Nothing to cancel at Paystack: dropping the authorization here stops the charges. */
    #[Override]
    public function cancelSubscription(string $id): void
    {
    }

    #[Override]
    public function getWebhookHandler(): string|WebhookHandlerInterface
    {
        return PaystackWebhookHandler::class;
    }

    private function amountOf(OrderEntity $order): int
    {
        if ($order->getCurrencyCode() !== CurrencyCode::XOF) {
            throw new PaymentException('Paystack is used in XOF only');
        }

        return $order->getTotalPrice(true)->value * self::SUBUNITS;
    }

    /** Only a card marked reusable renews by itself, and only if it can be stored safely. Everything else is prepaid. */
    private function holdAuthorization(OrderEntity $order, object $transaction): void
    {
        $authorization = $transaction->authorization ?? null;
        $code = $authorization->authorization_code ?? null;
        $email = $transaction->customer->email ?? null;

        if (
            ($transaction->channel ?? null) === 'card'
            && ($authorization->reusable ?? null) === true
            && is_string($code)
            && is_string($email)
            && $this->encrypter->isAvailable()
        ) {
            $order->holdPaymentAuthorization(
                $this->encrypter->encrypt($code, self::encryptionContext($order->getWorkspace()->getId())),
                $email,
            );
        }
    }

    private static function encryptionContext(object $workspaceId): string
    {
        return 'paystack-authorization:' . $workspaceId;
    }
}
