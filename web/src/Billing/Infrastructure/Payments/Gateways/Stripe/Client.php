<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments\Gateways\Stripe;

use Billing\Infrastructure\Payments\PaymentModeSelector;
use Easy\Container\Attributes\Inject;
use Stripe\StripeClient;

class Client extends StripeClient
{
    private ?string $secretKey;

    public function __construct(
        PaymentModeSelector $modeSelector,
        #[Inject('option.stripe.mode')]
        ?string $mode = 'test',
        #[Inject('option.stripe.test.secret_key')]
        ?string $testSecretKey = null,
        #[Inject('option.stripe.live.secret_key')]
        ?string $liveSecretKey = null,
    ) {
        $this->secretKey = $modeSelector->select(
            $mode,
            [
                'test' => $testSecretKey,
                'live' => $liveSecretKey,
            ],
            'test'
        );

        if ($this->secretKey) {
            parent::__construct($this->secretKey);
        }
    }
}
