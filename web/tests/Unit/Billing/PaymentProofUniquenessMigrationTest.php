<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use PHPUnit\Framework\TestCase;

final class PaymentProofUniquenessMigrationTest extends TestCase
{
    public function testBothDatabaseMigrationsFailOnHistoryAndAddUniqueness(): void
    {
        foreach (['mysql', 'sqlite'] as $driver) {
            $source = file_get_contents(
                dirname(__DIR__, 3)
                . '/migrations/' . $driver . '/Version44300.php'
            );

            self::assertIsString($source);
            self::assertStringContainsString(
                'Duplicate order payment proofs require reconciliation',
                $source,
            );
            self::assertStringContainsString(
                'CREATE UNIQUE INDEX UNIQ_ORDER_PAYMENT_PROOF',
                $source,
            );
            self::assertStringContainsString(
                'payment_gateway, external_id',
                $source,
            );
        }
    }

    public function testEntityMappingCarriesTheDatabaseInvariant(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
            . '/src/Billing/Domain/Entities/OrderEntity.php'
        );

        self::assertIsString($source);
        self::assertStringContainsString(
            "name: 'UNIQ_ORDER_PAYMENT_PROOF'",
            $source,
        );
    }
}
