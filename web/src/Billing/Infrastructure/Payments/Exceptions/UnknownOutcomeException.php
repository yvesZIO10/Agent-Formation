<?php

namespace Billing\Infrastructure\Payments\Exceptions;

/**
 * Nothing readable came back: the provider may have moved the money, or not. Only its later word (a webhook, a
 * verification) settles it; trying again under a new reference may pay twice.
 */
class UnknownOutcomeException extends PaymentException
{
}
