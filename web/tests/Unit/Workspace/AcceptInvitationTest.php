<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email as UserEmail;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Exceptions\InvitationEmailMismatchException;
use Workspace\Domain\ValueObjects\Email;
use Workspace\Domain\ValueObjects\Name;

final class AcceptInvitationTest extends TestCase
{
    public function testAnUnverifiedOrOtherAddressIsToldWhyAndTheInvitationStays(): void
    {
        $owner = new UserEntity(new UserEmail('owner@example.test'), new FirstName('Owner'), new LastName('Test'));
        $ws = $owner->createWorkspace(new Name("l'Agence X"));
        $plan = new PlanEntity(new Title('Libre'), new Price(0), BillingCycle::MONTHLY);
        $ws->subscribe(new SubscriptionEntity($ws, $plan->getSnapshot()));
        $invitation = $ws->invite(new Email('yann.n@example.test'));

        $yann = new UserEntity(new UserEmail('Yann.N@example.test'), new FirstName('Yann'), new LastName('N'));
        $this->assertRefused($ws, $invitation, $yann, true);

        $other = new UserEntity(new UserEmail('other@example.test'), new FirstName('Other'), new LastName('Test'));
        $this->assertRefused($ws, $invitation, $other, false);

        $yann->verifyEmail($yann->getEmailVerificationToken());
        $ws->acceptInvitation($invitation, $yann);
        self::assertTrue($ws->hasUser($yann), 'once verified, the same link works, whatever the case');
        self::assertCount(0, $ws->getInvitations());
    }

    private function assertRefused($ws, $invitation, UserEntity $user, bool $unverified): void
    {
        try {
            $ws->acceptInvitation($invitation, $user);
            self::fail('accepted');
        } catch (InvitationEmailMismatchException $th) {
            self::assertSame($unverified, $th->unverified);
            self::assertSame('yann.n@example.test', $th->invitedEmail);
        }
        self::assertFalse($ws->hasUser($user));
        self::assertCount(1, $ws->getInvitations());
    }
}
