<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;

/** k08, 12/10, 21/10 and 23/10: a mistyped key would leave the model unpriced, so refused by ModelGate. */
final class NewModelRatesMigrationTest extends TestCase
{
    public function testEveryPriceNamesARateTheCatalogueDeclares(): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46740.php';
        require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46760.php';
        require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46780.php';
        require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46790.php';

        $declared = [];
        foreach (['import.json', 'base.json'] as $file) {
            $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/' . $file), true);
            array_walk_recursive($catalogue, static function ($value, $key) use (&$declared): void {
                if ($key === 'key' && is_string($value)) { $declared[$value] = true; }
            });
        }

        foreach (array_keys(\Migrations\MySql\Version46740::RATES + \Migrations\MySql\Version46760::RATES + \Migrations\MySql\Version46780::RATES + \Migrations\MySql\Version46790::RATES) as $rate) {
            self::assertArrayHasKey($rate, $declared, $rate);
        }
    }
}
