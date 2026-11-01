<?php

declare(strict_types=1);

namespace Tests\Support;

use Watch\Domain\Providers\ProviderRateLimiterInterface;

final class AllowAllProviderRateLimiter implements ProviderRateLimiterInterface
{
    /** @var list<array{provider:string,tenantKey:string,limit:int,windowSeconds:int}> */
    public array $calls = [];

    public function consume(string $provider, string $tenantKey, int $limit, int $windowSeconds): void
    {
        $this->calls[] = compact('provider', 'tenantKey', 'limit', 'windowSeconds');
    }
}
