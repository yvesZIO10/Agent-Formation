<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\ProviderAlerts;
use ArrayIterator;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;

final class ProviderAlertsTest extends TestCase
{
    public function testAdminsAreWarnedOncePerCrossingAndAgainWhenItGetsWorse(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE `option` (id BLOB, created_at TEXT, updated_at TEXT, `key` TEXT, value TEXT)');

        $admin = $this->createMock(UserEntity::class);
        $admin->method('getEmail')->willReturn(new Email('admin@example.test'));
        $users = $this->createMock(UserRepositoryInterface::class);
        $users->method('filterByRole')->willReturnSelf();
        $users->method('getIterator')->willReturnCallback(fn () => new ArrayIterator([$admin]));
        $sent = [];
        $email = $this->createMock(EmailService::class);
        $email->method('sendTemplate')->willReturnCallback(function ($to, $template, $data) use (&$sent) { $sent[] = [$data['provider'], $data['exhausted']]; });

        $alerts = new ProviderAlerts($db, $users, $email, new CanonicalPublicUrl('example.test'));

        $alerts->exhausted('fal', 'User is locked. Reason: Exhausted balance.');
        $alerts->exhausted('fal', 'User is locked. Reason: Exhausted balance.');
        self::assertSame([['fal.ai', true]], $sent, 'one e-mail for one crossing');
        self::assertSame('exhausted', $alerts->all()['fal']['status']);

        // Topped up and read above the threshold: the alert is rearmed, then low, then empty again.
        $alerts->balance('fal', 50, 'USD', 20);
        self::assertSame('ok', $alerts->all()['fal']['status']);
        $alerts->balance('fal', 12, 'USD', 20);
        $alerts->balance('fal', 11, 'USD', 20);
        $alerts->balance('fal', 0, 'USD', 20);
        self::assertSame([['fal.ai', true], ['fal.ai', false], ['fal.ai', true]], $sent);

        // A balance that cannot be read keeps the status; an admin's word clears it.
        $alerts->unreadable('fal', 'no admin key');
        self::assertSame('exhausted', $alerts->all()['fal']['status']);
        $alerts->recharged('fal');
        self::assertSame('ok', $alerts->all()['fal']['status']);

        // Unknown providers are ignored.
        $alerts->exhausted('nobody');
        self::assertArrayNotHasKey('nobody', $alerts->all());
        self::assertCount(3, $sent);
    }
}
