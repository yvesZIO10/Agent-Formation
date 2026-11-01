<?php

declare(strict_types=1);

namespace Tests\Unit\Billing;

use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;

/**
 * Les styles du Studio arrivent après les forfaits existants : un forfait
 * enregistré sans la clé doit les offrir, et un choix explicite doit tenir.
 */
final class PlanConfigStylesTest extends TestCase
{
    public function testAPlanSavedBeforeStylesOffersThem(): void
    {
        $config = new PlanConfig([]);

        self::assertTrue($config->styles->isEnabled);
        self::assertTrue($config->styles->workspaceStylesEnabled);
        self::assertNull($config->styles->customStylesLimit);
    }

    public function testAnExplicitRestrictionRoundTrips(): void
    {
        $original = new PlanConfig([
            'styles' => ['is_enabled' => true, 'custom_styles_limit' => '3', 'workspace_styles_enabled' => false],
        ]);

        $reloaded = new PlanConfig(json_decode((string) json_encode($original), true));

        self::assertSame(3, $reloaded->styles->customStylesLimit);
        self::assertFalse($reloaded->styles->workspaceStylesEnabled);
    }
}
