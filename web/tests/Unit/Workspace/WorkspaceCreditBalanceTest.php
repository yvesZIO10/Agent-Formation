<?php
declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

final class WorkspaceCreditBalanceTest extends TestCase
{
    public function testRemainingBalanceCanBeReservedWithoutAllowingAnOverdraft(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $workspace->setCreditCount(new CreditCount(1287.885673));
        $workspace->allocate(new CreditCount(1180.913272));

        self::assertTrue($workspace->hasSufficientCredit(new CreditCount(106.972401)));
        self::assertFalse($workspace->hasSufficientCredit(new CreditCount(106.97240100001)));
        self::assertFalse($workspace->hasSufficientCredit(new CreditCount(107)));
        self::assertTrue($workspace->hasSufficientCredit(new CreditCount(100)));
    }
}
