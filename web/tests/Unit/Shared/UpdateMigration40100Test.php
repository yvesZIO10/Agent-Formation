<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Migrations\Update\Version40100;
use Option\Application\Commands\SaveOptionCommand;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\CommandBus\Dispatcher;

final class UpdateMigration40100Test extends TestCase
{
    public function testMigrationAddsDefaultsWithoutRemovingExistingBillingData(): void
    {
        $saved = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (SaveOptionCommand $command) use (&$saved): void {
                $saved[$command->key->value] = json_decode(
                    (string) $command->value->value,
                    true,
                    flags: JSON_THROW_ON_ERROR
                );
            }
        );

        $billing = [
            'custom_credits' => ['enabled' => true, 'rate' => 250],
            'packs' => [['id' => 'existing-pack', 'credits' => 5000]],
        ];

        (new Version40100(
            $dispatcher,
            $billing,
            ['name' => 'Avatawork'],
            ['chat' => ['name' => 'Assistant Avatawork']]
        ))->up();

        self::assertSame(250, $saved['billing']['credits_per_currency']);
        self::assertSame('unpaced', $saved['billing']['usage_mode']);
        self::assertSame(6, $saved['billing']['session_hours']);
        self::assertSame($billing['packs'], $saved['billing']['packs']);
        self::assertFalse($saved['site']['allow_account_deletion']);
        self::assertFalse($saved['features']['chat']['temporary_chat']['is_enabled']);
    }
}
