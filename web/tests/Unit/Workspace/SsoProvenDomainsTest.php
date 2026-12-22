<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email as UserEmail;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceSsoConfigEntity;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/** SSO and SCIM trust a domain only once the company proved it owns it; they take seats like an invitation. */
final class SsoProvenDomainsTest extends TestCase
{
    public function testADomainCountsOnlyAsAVerifiedManagerAddressThatIsNotPublicMail(): void
    {
        $owner = self::user('owner@acme.test', false);
        $ws = $owner->createWorkspace(new Name('Acme'));
        $sso = new WorkspaceSsoConfigEntity($ws);

        // Unverified owner: nothing is proven, enabling is refused, a disabled config saves inert.
        self::assertRefused($sso, ['acme.test'], $owner);
        $sso->configure('google', false, null, ['acme.test'], false, 'learner', $owner);
        self::assertSame([], $sso->provenDomains());

        $owner->verifyEmail($owner->getEmailVerificationToken());
        $sso->configure('google', true, null, ['acme.test'], true, 'learner', $owner);
        self::assertSame(['acme.test'], $sso->provenDomains());

        // Somebody else's domain, or a public mailbox, never counts.
        self::assertRefused($sso, ['acme.test', 'victim.test'], $owner);
        $gmailOwner = self::user('boss@gmail.com', true);
        $gmailSso = new WorkspaceSsoConfigEntity($gmailOwner->createWorkspace(new Name('Perso')));
        self::assertRefused($gmailSso, ['gmail.com'], $gmailOwner);
        $hotmailOwner = self::user('boss@hotmail.co.uk', true);
        self::assertRefused(new WorkspaceSsoConfigEntity($hotmailOwner->createWorkspace(new Name('Perso'))), ['hotmail.co.uk'], $hotmailOwner);

        // An active admin proves their domain, until they leave.
        $admin = self::user('it@filiale.test', true);
        $ws->addUser($admin, WorkspaceMembershipRole::ADMIN);
        $sso->configure('google', true, null, ['acme.test', 'filiale.test'], true, 'learner', $owner);
        self::assertSame(['acme.test', 'filiale.test'], $sso->provenDomains());
        $ws->removeUser($admin);
        self::assertSame(['acme.test'], $sso->provenDomains(), 'checked again at each use');

        // A learner's verified address proves nothing.
        $ws->addUser(self::user('anyone@other.test', true), WorkspaceMembershipRole::LEARNER);
        self::assertRefused($sso, ['other.test'], $owner);
    }

    public function testAJoinTakesASeatLikeAnInvitation(): void
    {
        $ws = self::workspaceWithSeats(learners: 1);
        self::assertTrue($ws->hasRoomForMember(WorkspaceMembershipRole::LEARNER));
        self::assertFalse($ws->hasRoomForMember(WorkspaceMembershipRole::CREATOR), 'no creator seat bought');

        $ws->addUser(self::user('first@acme.test', true), WorkspaceMembershipRole::LEARNER);
        self::assertFalse($ws->hasRoomForMember(WorkspaceMembershipRole::LEARNER), 'the only learner seat is taken');
    }

    /** @param list<string> $domains */
    private static function assertRefused(WorkspaceSsoConfigEntity $sso, array $domains, UserEntity $by): void
    {
        $before = $sso->getAllowedDomains();
        try {
            $sso->configure('google', true, null, $domains, true, 'learner', $by);
            self::fail('SSO enabled on an unproven domain: ' . implode(', ', $domains));
        } catch (InvalidArgumentException $refused) {
            self::assertStringContainsString('vérifiée', $refused->getMessage());
        }
        self::assertSame($before, $sso->getAllowedDomains(), 'a refusal changes nothing');
    }

    private static function workspaceWithSeats(int $learners): WorkspaceEntity
    {
        $ws = self::user('owner@acme.test', true)->createWorkspace(new Name('Acme'));
        $subscription = new SubscriptionEntity($ws, (new PlanEntity(new Title('Libre'), new Price(0), BillingCycle::MONTHLY))->getSnapshot());
        $subscription->addSeats(0, $learners);
        $ws->subscribe($subscription);

        return $ws;
    }

    private static function user(string $email, bool $verified): UserEntity
    {
        $user = new UserEntity(new UserEmail($email), new FirstName('Test'), new LastName('Person'));
        if ($verified) {
            $user->verifyEmail($user->getEmailVerificationToken());
        }

        return $user;
    }
}
