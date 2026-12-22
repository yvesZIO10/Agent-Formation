<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\AppApiPolicy;
use PHPUnit\Framework\TestCase;

/** The assistant renames the company by itself; it never hands the company over, nor names a lead, without the click. */
final class AppApiOwnershipConfirmationTest extends TestCase
{
    private const WS = '/api/workspaces/019a0000-0000-7000-8000-000000000001';

    public function testOnlyNameAndAddressSkipTheClick(): void
    {
        self::assertFalse(AppApiPolicy::needsConfirmation('PATCH', self::WS, ['name' => 'Acme', 'address' => 'Dakar']));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', self::WS, ['owner_id' => '019a0000-0000-7000-8000-000000000002']));
        self::assertTrue(AppApiPolicy::needsConfirmation('POST', self::WS, ['name' => 'Acme', 'owner_id' => '019a0000-0000-7000-8000-000000000002']));
        self::assertTrue(AppApiPolicy::needsConfirmation('PATCH', self::WS, ['Acme']), 'an unnamed field is not a name');
    }

    public function testMarkingATeamLeadNeedsTheClick(): void
    {
        self::assertTrue(AppApiPolicy::needsConfirmation(
            'PUT',
            self::WS . '/teams/019a0000-0000-7000-8000-000000000003/members/019a0000-0000-7000-8000-000000000004/lead',
            ['lead' => true],
        ));
    }
}
