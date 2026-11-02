<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO\Exceptions;

use RuntimeException;

final class AccountLinkRequiresReauthenticationException extends RuntimeException
{
}
