<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Microsoft\Application\Graph\MicrosoftTokenEndpointException;
use Microsoft\Application\Security\MicrosoftAuthenticationException;
use Microsoft\Application\Security\MicrosoftDelegatedConsentException;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\MicrosoftDelegatedGraphCallbackRequestHandler;
use ReflectionClass;
use RuntimeException;
use Throwable;

final class MicrosoftDelegatedGraphCallbackReasonTest extends TestCase
{
    public function testDuplicateMicrosoftIdentityGetsAnActionableSafeReason(): void
    {
        self::assertSame(
            'account_already_linked',
            $this->reason(new MicrosoftDelegatedConsentException(
                MicrosoftDelegatedConsentException::ACCOUNT_LINKED,
            )),
        );
    }

    public function testTenantMismatchGetsAnActionableSafeReason(): void
    {
        self::assertSame(
            'wrong_organization',
            $this->reason(new MicrosoftAuthenticationException(
                MicrosoftAuthenticationException::TENANT_MISMATCH,
            )),
        );
    }

    public function testProviderOutageDoesNotExposeTheProviderException(): void
    {
        self::assertSame(
            'temporarily_unavailable',
            $this->reason(new MicrosoftTokenEndpointException('TOKEN_ENDPOINT_UNAVAILABLE')),
        );
    }

    public function testUnknownFailureUsesOnlyTheGenericProductCode(): void
    {
        self::assertSame(
            'delegated_connection',
            $this->reason(new RuntimeException('provider response containing internal details')),
        );
    }

    private function reason(Throwable $error): string
    {
        $handler = (new ReflectionClass(MicrosoftDelegatedGraphCallbackRequestHandler::class))
            ->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($handler, 'publicFailureReason');

        return $method->invoke($handler, $error);
    }
}
