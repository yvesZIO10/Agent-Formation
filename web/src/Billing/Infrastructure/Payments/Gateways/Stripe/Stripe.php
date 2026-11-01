<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\Stripe;

use Billing\Domain\Entities\CouponEntity;
use Billing\Domain\Entities\OrderEntity;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\DiscountType;
use Billing\Infrastructure\Payments\CardPaymentGatewayInterface;
use Billing\Infrastructure\Payments\Helper;
use Billing\Infrastructure\Payments\PurchaseToken;
use Billing\Infrastructure\Payments\WebhookHandlerInterface;
use Easy\Container\Attributes\Inject;
use Laminas\Diactoros\Uri;
use Psr\Http\Message\UriInterface;
use Shared\Infrastructure\Atributes\BuiltInAspect;
use Stripe\Coupon;
use Stripe\Customer;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\Price;
use Stripe\Product;
use Stripe\SetupIntent;
use Stripe\Subscription;

#[BuiltInAspect]
class Stripe implements CardPaymentGatewayInterface
{
    public const LOOKUP_KEY = 'stripe';

    public function __construct(
        private Client $client,
        private Helper $helper,
        #[Inject('option.stripe.is_enabled')]
        private bool $isEnabled = false,
        #[Inject('option.stripe.currency')]
        private ?string $currency = null,
        #[Inject('option.stripe.type')]
        private string $type = 'card',
        #[Inject('option.stripe.automatic_tax')]
        private bool $automaticTax = false,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->isEnabled;
    }

    public function getName(): string
    {
        return 'Stripe';
    }

    public function purchase(
        OrderEntity $order
    ): UriInterface|PurchaseToken {
        try {
            if ($this->type === 'checkout') {
                return $this->createCheckoutSession($order);
            }

            if ($order->getPlan()->getBillingCycle()->isRecurring()) {
                return $this->createSubscription($order);
            } else {
                return $this->createOrder($order);
            }
        } catch (ApiErrorException $th) {
            throw new PaymentException($th->getMessage(), $th->getCode(), $th);
        }
    }

    public function completePurchase(
        OrderEntity $order,
        array $params = []
    ): string {
        if (isset($params['session_id'])) {
            return $this->completeCheckoutSessionPurchase($order, $params);
        }

        if ($order->getPlan()->getBillingCycle()->isRecurring()) {
            return $this->completeSubscriptionPurchase($order, $params);
        } else {
            return $this->completeOrderPurchase($order, $params);
        }
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        try {
            // Retrieve the subscription
            $subs = $this->client->subscriptions
                ->retrieve($subscriptionId);

            if ($subs->status === Subscription::STATUS_CANCELED) {
                return;
            }

            $subs->cancel([], [
                'idempotency_key' => hash(
                    'sha256',
                    'avatawork.subscription.cancel.' . $subscriptionId
                ),
            ]);
        } catch (ApiErrorException $th) {
            throw new PaymentException($th->getMessage(), $th->getCode(), $th);
        }
    }

    public function getWebhookHandler(): string|WebhookHandlerInterface
    {
        return WebhookRequestHandler::class;
    }

    private function createCheckoutSession(
        OrderEntity $order
    ): UriInterface {
        $customer = $this->findOrCreateCustomer($order);
        $orderId = (string) $order->getId()->getValue();

        $successUrl = $this->helper->generateReturnUrl($order, self::LOOKUP_KEY)
            . '?session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $this->helper->generateCancelUrl($order, self::LOOKUP_KEY);

        if ($order->getPlan()->getBillingCycle()->isRecurring()) {
            $price = $this->findOrCreatePrice($order);
            $coupon = $order->getCoupon()
                ? $this->findOrCreateCoupon($order->getCoupon(), $price->currency)
                : null;

            $params = [
                'mode' => 'subscription',
                'customer' => $customer->id,
                'line_items' => [[
                    'price' => $price->id,
                    'quantity' => 1,
                    'tax_rates' => $this->automaticTax ? [] : $this->buildManualTaxRateIds($order),
                ]],
                'subscription_data' => [
                    'metadata' => [
                        'order_id' => $orderId,
                    ],
                ],
                'automatic_tax' => ['enabled' => $this->automaticTax],
                'tax_id_collection' => ['enabled' => $this->automaticTax],
                'customer_update' => $this->automaticTax ? ['name' => 'auto', 'shipping' => 'auto'] : [],
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ];

            $trial_period_days = $order->getTrialPeriodDays()->value;
            if ($trial_period_days && $trial_period_days > 0) {
                $params['subscription_data']['trial_period_days'] = $trial_period_days;
            }

            $params['discounts'] = $coupon
                ? [['coupon' => $coupon->id]]
                : [];
        } else {
            list($amount, $currency) = $this->helper->convert(
                $order->getSubtotal(),
                $order->getCurrencyCode(),
                $this->currency
            );

            $coupon = $order->getCoupon()
                ? $this->findOrCreateCoupon($order->getCoupon(), $currency->value)
                : null;

            $taxRates = $this->buildManualTaxRateIds($order);

            $params = [
                'mode' => 'payment',
                'customer' => $customer->id,
                'line_items' => [[
                    'price_data' => [
                        'currency' => $currency->value,
                        'product_data' => [
                            'name' => $order->getPlan()->getTitle()->value,
                        ],
                        'unit_amount' => $amount->value,
                        'tax_behavior' => ($this->automaticTax || !empty($taxRates))
                            ? 'exclusive'
                            : 'unspecified',
                    ],
                    'quantity'   => 1,
                    'tax_rates'  => $taxRates,
                ]],
                'discounts' => $coupon ? [['coupon' => $coupon->id]] : [],
                'payment_intent_data' => [
                    'metadata' => [
                        'order_id' => $orderId,
                    ],
                ],
                'automatic_tax' => ['enabled' => $this->automaticTax],
                'tax_id_collection' => ['enabled' => $this->automaticTax],
                'customer_update' => $this->automaticTax ? ['name' => 'auto', 'shipping' => 'auto'] : [],
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ];
        }

        $session = $this->client->checkout->sessions->create($params);

        return new Uri($session->url);
    }

    private function completeCheckoutSessionPurchase(
        OrderEntity $order,
        array $params = []
    ): string {
        if (!isset($params['session_id'])) {
            throw new PaymentException('Missing parameter: session_id');
        }

        try {
            $session = $this->client->checkout->sessions->retrieve(
                $params['session_id'],
                [
                    'expand' => [
                        'subscription',
                        'payment_intent.latest_charge',
                    ],
                ]
            );
        } catch (ApiErrorException $th) {
            throw new PaymentException($th->getMessage(), $th->getCode(), $th);
        }

        if ($session->status !== 'complete') {
            throw new PaymentException('Checkout session not complete');
        }

        if ($session->mode === 'subscription') {
            $subscription = $session->subscription;

            if (!$subscription) {
                throw new PaymentException('Subscription not found in checkout session');
            }

            if (
                !in_array(
                    $subscription->status,
                    [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING]
                )
            ) {
                throw new PaymentException('Subscription not active');
            }

            if (
                ($subscription->metadata->order_id ?? null)
                !== (string) $order->getId()->getValue()
            ) {
                throw new PaymentException('Subscription does not match order');
            }

            return $subscription->id;
        }

        $intent = $session->payment_intent;
        $charge = $intent?->latest_charge ?? null;

        if (!$charge) {
            throw new PaymentException('Charge not found in checkout session');
        }

        // Checkout may calculate automatic tax at the provider. The trusted
        // order metadata binds that provider-calculated amount to this order.
        $this->assertPaymentIntentMatchesOrder($intent, $order, false);

        return $charge->id;
    }

    private function createSubscription(
        OrderEntity $order
    ): PurchaseToken {
        $customer = $this->findOrCreateCustomer($order);
        $price = $this->findOrCreatePrice($order);
        $coupon = $order->getCoupon()
            ? $this->findOrCreateCoupon($order->getCoupon(), $price->currency)
            : null;

        $params = [
            'customer' => $customer->id,
            'items' => [[
                'price' => $price->id,
                'tax_rates' => $this->buildManualTaxRateIds($order),
            ]],
            'metadata' => [
                'order_id' => (string) $order->getId()->getValue(),
            ],
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => [
                'save_default_payment_method' => 'on_subscription'
            ],
            'automatic_tax' => ['enabled' => $this->automaticTax],
            'expand' => [
                'latest_invoice.payment_intent',
                'pending_setup_intent'
            ]
        ];

        $trial_period_days = $order->getTrialPeriodDays()->value;
        if ($trial_period_days && $trial_period_days > 0) {
            $params['trial_period_days'] = $trial_period_days;
        }

        $params['discounts'] = $coupon
            ? [['coupon' => $coupon->id]]
            : [];

        $sub = $this->client->subscriptions->create($params);

        return new PurchaseToken(
            $sub->latest_invoice->payment_intent->client_secret
                ?? $sub->pending_setup_intent->client_secret
        );
    }

    private function createOrder(
        OrderEntity $order
    ): PurchaseToken {
        $customer = $this->findOrCreateCustomer($order);

        list($amount, $currency) = $this->helper->convert(
            $order->getTotalPrice(),
            $order->getCurrencyCode(),
            $this->currency
        );

        $params = [
            'amount' => $amount->value,
            'currency' => $currency->value,
            'customer' => $customer->id,
            'metadata' => [
                'order_id' => (string) $order->getId()->getValue(),
                'tax_amount' => $order->getTaxAmount()->value,
                'discount_amount' => $order->getDiscount()->value,
            ],
            'description' => $order->getPlan()->getTitle()->value,
            'capture_method' => 'automatic',
        ];

        $intent = $this->client->paymentIntents->create($params);
        return new PurchaseToken($intent->client_secret);
    }

    private function findOrCreateCustomer(
        OrderEntity $order
    ): Customer {
        $ws = $order->getWorkspace();
        $user = $ws->getOwner();
        $contactEmail = $user->requireContactEmail()->value;

        $customer = null;

        try {
            $customers = $this->client->customers->search([
                'query' => 'email:"' . $contactEmail
                    . '" AND metadata["user_id"]:"'
                    . (string) $user->getId()->getValue() . '"',
            ]);

            $customer = $customers->data[0] ?? null;

            if ($customer && !$customer->isDeleted()) {
                return $customer;
            }
        } catch (ApiErrorException $th) {
            // Error: The search feature is temporarily unavailable in your region.

            // Iterate over all customers
            $cursor = null;
            while (true) {
                $params = ['limit' => 100];
                if ($cursor) {
                    $params['starting_after'] = $cursor;
                }

                $customers = $this->client->customers->all($params);


                foreach ($customers->data as $c) {
                    if (
                        $c->email == $contactEmail
                        && isset($c->metadata->user_id)
                        && $c->metadata->user_id == (string) $user->getId()->getValue()
                        && !$c->isDeleted()
                    ) {
                        return $c;
                    }

                    $cursor = $c->id;
                }

                if (!$customers->has_more) {
                    break;
                }
            }
        }

        $params = [
            'email' => $contactEmail,
            'name' => $user->getFirstName()->value . ' ' . $user->getLastName()->value,
            'metadata' => [
                'user_id' => (string) $user->getId()->getValue(),
            ],
        ];

        if ($ws->getAddress()) {
            $address = [];

            if ($ws->getAddress()->city) {
                $address['city'] = $ws->getAddress()->city;
            }

            if ($ws->getAddress()->country) {
                $address['country'] = $ws->getAddress()->country;
            }

            if ($ws->getAddress()->line1) {
                $address['line1'] = $ws->getAddress()->line1;
            }

            if ($ws->getAddress()->line2) {
                $address['line2'] = $ws->getAddress()->line2;
            }

            if ($ws->getAddress()->zip) {
                $address['postal_code'] = $ws->getAddress()->zip;
            }

            if ($ws->getAddress()->state) {
                $address['state'] = $ws->getAddress()->state;
            }

            if ($address) {
                $params['address'] = $address;
            }
        }

        $customer = $this->client->customers->create($params);

        return $customer;
    }

    private function findOrCreatePrice(
        OrderEntity $order
    ): Price {
        $product = $this->findOrCreateProduct($order);
        $plan = $order->getPlan();
        $id = (string) $plan->getId()->getValue();
        $targetTaxBehavior = $this->automaticTax ? 'exclusive' : 'unspecified';

        list($amount, $currency) = $this->helper->convert(
            $plan->getPrice(),
            $order->getCurrencyCode(),
            $this->currency
        );

        try {
            $prices = $this->client->prices->search(
                [
                    'query' => 'product:"' . $product->id . '" AND metadata["plan_snapshot_id"]:"' . $id . '" AND metadata["tax_behavior"]:"' . $targetTaxBehavior . '"',
                ]
            );

            $price = $prices->data[0] ?? null;

            if (
                $price
                && !$price->isDeleted()
                && strtolower($price->currency) == strtolower($currency->value)
            ) {
                return $price;
            }
        } catch (ApiErrorException $th) {
            // Error: The search feature is temporarily unavailable in your region.

            // Iterate over all prices
            $cursor = null;
            while (true) {
                $params = ['limit' => 100];
                if ($cursor) {
                    $params['starting_after'] = $cursor;
                }

                $prices = $this->client->prices->all($params);

                foreach ($prices->data as $p) {
                    if (
                        $p->product == $product->id
                        && isset($p->metadata->plan_snapshot_id)
                        && $p->metadata->plan_snapshot_id == $id
                        && !$p->isDeleted()
                        && strtolower($p->currency) == strtolower($currency->value)
                        && ($p->metadata->tax_behavior ?? 'unspecified') == $targetTaxBehavior
                    ) {
                        return $p;
                    }

                    $cursor = $p->id;
                }

                if (!$prices->has_more) {
                    break;
                }
            }
        }

        $params = [
            'currency' => $currency->value,
            'metadata' => [
                'plan_snapshot_id' => (string) $plan->getId()->getValue(),
                'tax_behavior' => $targetTaxBehavior,
            ],
            'product' => $product->id,
            'recurring' => [
                'interval' => 'day',
                'interval_count' => $plan->getBillingCycle() == BillingCycle::YEARLY ? 365 : 30,
            ],
            'unit_amount' => $amount->value,
            'tax_behavior' => $targetTaxBehavior,
        ];

        $price = $this->client->prices->create($params);

        return $price;
    }

    private function findOrCreateProduct(
        OrderEntity $order
    ): Product {
        $plan = $order->getPlan()->getPlan() ?? $order->getPlan();
        $id = (string) $plan->getId()->getValue();

        try {
            $product = $this->client->products->retrieve($id);
        } catch (ApiErrorException $th) {
            if ($th->getHttpStatus() != 404) {
                throw $th;
            }

            $product = null;
        }

        if (!$product || $product->isDeleted()) {
            $params = [
                'id' => $id,
                'name' => $plan->getTitle()->value,
                'shippable' => false,
            ];

            if ($plan->getDescription()->value) {
                $params['description'] = $plan->getDescription()->value;
            }

            $product = $this->client->products->create($params);
        }

        return $product;
    }

    private function findOrCreateCoupon(
        CouponEntity $entity,
        string $currency
    ): Coupon {
        $currency = strtoupper($currency);
        $code = $entity->getCode()->value;
        $type = $entity->getDiscountType();

        if ($type == DiscountType::FIXED) {
            $code = $code . '-' . $currency;
        }

        try {
            $coupon = $this->client->coupons->retrieve($code);
            if (!$coupon->isDeleted()) {
                return $coupon;
            }
        } catch (ApiErrorException $th) {
            if ($th->getHttpStatus() != 404) {
                throw $th;
            }
        }

        $params = [
            'id' => $code,
            'name' => $entity->getCode()->value, // Original code
            'metadata' => [
                'id' => (string) $entity->getId()->getValue(),
            ],
        ];

        if ($type == DiscountType::FIXED) {
            $params['amount_off'] = $entity->getAmount()->value;
            $params['currency'] = $currency;
        } else {
            $params['percent_off'] = $entity->getAmount()->value / 100;
        }

        $cycle = $entity->getCycleCount()->value;
        if (is_null($cycle)) {
            $params['duration'] = 'forever';
        } elseif ($cycle == 1) {
            $params['duration'] = 'once';
        } elseif ($cycle > 1) {
            $params['duration'] = 'repeating';
            $params['duration_in_months'] = ($entity->getBillingCycle() == BillingCycle::YEARLY ? 12 : 1) * $cycle;
        }

        $coupon = $this->client->coupons->create($params);

        return $coupon;
    }

    private function completeSubscriptionPurchase(
        OrderEntity $order,
        array $params = []
    ): string {
        if (!isset($params['payment_intent']) && !isset($params['setup_intent'])) {
            throw new PaymentException('Missing parameter: payment_intent or setup_intent');
        }

        try {
            if (isset($params['payment_intent'])) {
                $resp = $this->client->paymentIntents->retrieve($params['payment_intent'], [
                    'expand' => [
                        'latest_charge.invoice.subscription'
                    ],
                ]);

                if ($resp->status != PaymentIntent::STATUS_SUCCEEDED) {
                    throw new PaymentException('Payment intent not succeeded');
                }

                $subscription = $resp->latest_charge->invoice->subscription;
            } else {
                $resp = $this->client->setupIntents->retrieve($params['setup_intent'], [
                    'expand' => [
                        'customer',
                        'customer.subscriptions'
                    ],
                ]);

                if ($resp->status != SetupIntent::STATUS_SUCCEEDED) {
                    throw new PaymentException('Setup intent not succeeded');
                }

                $subs = $resp->customer->subscriptions->all();
                $subscription = null;

                foreach ($subs as $sub) {
                    if ($sub->metadata->order_id == (string) $order->getId()->getValue()) {
                        $subscription = $sub;
                        break;
                    }
                }
            }
        } catch (ApiErrorException $th) {
            throw new PaymentException($th->getMessage(), $th->getCode(), $th);
        }

        if (!$subscription) {
            throw new PaymentException('Subscription not found');
        }

        if ($subscription->metadata->order_id != (string) $order->getId()->getValue()) {
            throw new PaymentException('Subscription does not match order');
        }

        if (
            !in_array(
                $subscription->status,
                [Subscription::STATUS_ACTIVE, Subscription::STATUS_TRIALING]
            )
        ) {
            throw new PaymentException('Subscription not active');
        }

        return $subscription->id;
    }

    private function completeOrderPurchase(
        OrderEntity $order,
        array $params = []
    ): string {
        if (!isset($params['payment_intent'])) {
            throw new PaymentException('Missing parameter: payment_intent');
        }

        try {
            $resp = $this->client->paymentIntents->retrieve($params['payment_intent'], [
                'expand' => [
                    'latest_charge'
                ],
            ]);
        } catch (ApiErrorException $th) {
            throw new PaymentException($th->getMessage(), $th->getCode(), $th);
        }

        $charge = $resp->latest_charge;

        $this->assertPaymentIntentMatchesOrder($resp, $order);

        return $charge->id;
    }

    private function assertPaymentIntentMatchesOrder(
        PaymentIntent $intent,
        OrderEntity $order,
        bool $verifyAmount = true,
    ): void {
        if ($intent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            throw new PaymentException('Payment intent not succeeded');
        }

        if (
            ($intent->metadata->order_id ?? null)
            !== (string) $order->getId()->getValue()
        ) {
            throw new PaymentException('Payment intent does not match order');
        }

        if (!$verifyAmount) {
            return;
        }

        [$amount, $currency] = $this->helper->convert(
            $order->getTotalPrice(),
            $order->getCurrencyCode(),
            $this->currency
        );

        if (
            (int) $intent->amount !== $amount->value
            || strtolower((string) $intent->currency)
                !== strtolower($currency->value)
        ) {
            throw new PaymentException(
                'Payment amount or currency does not match order'
            );
        }
    }

    /**
     * Find an existing active Stripe TaxRate matching the given parameters, or
     * create a new one. The list of active tax rates is typically very small so a
     * full-list scan is acceptable.
     */
    private function findOrCreateTaxRate(
        string $displayName,
        float $percentage,
        bool $inclusive
    ): \Stripe\TaxRate {
        $rates = $this->client->taxRates->all(['active' => true, 'limit' => 100]);

        foreach ($rates->data as $rate) {
            if (
                $rate->display_name === $displayName
                && abs($rate->percentage - $percentage) < 0.001
                && $rate->inclusive === $inclusive
            ) {
                return $rate;
            }
        }

        return $this->client->taxRates->create([
            'display_name' => $displayName,
            'percentage'   => $percentage,
            'inclusive'    => $inclusive,
        ]);
    }

    /**
     * Build an array of Stripe TaxRate IDs from the tax lines already attached to
     * the order. Returns an empty array when automatic tax is enabled (Stripe
     * handles it) or when the order carries no tax lines.
     *
     * For percent lines the stored rate (0–1) is converted to a Stripe percentage
     * (0–100). For fixed-amount lines an implied percentage is derived from the
     * plan list price so that Stripe charges the same monetary amount.
     *
     * @return string[]
     */
    private function buildManualTaxRateIds(OrderEntity $order): array
    {
        if ($this->automaticTax) {
            return [];
        }

        $lines = $order->getTaxLines();

        if (empty($lines)) {
            return [];
        }

        $inclusive = false; // all manual tax lines are exclusive (added on top)
        $planPrice = $order->getPlan()->getPrice()->value;
        $ids = [];

        foreach ($lines as $line) {
            if ($line->kind === 'fixed') {
                if ($planPrice <= 0) {
                    continue;
                }
                $percentage = round($line->amount->value / $planPrice * 100, 4);
            } else {
                $percentage = round($line->rate * 100, 4);
            }

            if ($percentage <= 0) {
                continue;
            }

            $rate = $this->findOrCreateTaxRate($line->name, $percentage, $inclusive);
            $ids[] = $rate->id;
        }

        return $ids;
    }
}
