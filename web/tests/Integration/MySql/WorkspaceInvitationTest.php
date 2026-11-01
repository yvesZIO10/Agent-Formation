<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Domain\ValueObjects\MemberCap;
use Psr\Http\Message\ResponseInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceInvitationEntity;
use Workspace\Domain\ValueObjects\Email;

final class WorkspaceInvitationTest extends HttpTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('delta');
    }

    public function testOnlyTheHashOfTheTokenIsStored(): void
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT token_hash, expires_at FROM workspace_invitation WHERE email = ?',
            ['guest@delta.test'],
        );

        self::assertSame(hash('sha256', $this->c->invitationToken), $row['token_hash']);
        self::assertSame(64, strlen($this->c->invitationToken));
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $row['expires_at']);
        self::assertNotContains($this->c->invitationToken, $row);
    }

    public function testOpeningTheLinkDoesNotAccept(): void
    {
        $guest = $this->guest();

        $this->request('GET', '/app/workspace/invitations/' . $this->c->invitationToken, $guest);

        self::assertFalse($this->workspace()->hasUser($guest));
    }

    public function testNoGetRouteAccepts(): void
    {
        self::assertSame(
            404,
            $this->request('GET', '/api/workspaces/invitations/accept', $this->guest())->getStatusCode()
        );
    }

    public function testAcceptingJoinsOnceWithTheRoleOfTheInvitation(): void
    {
        $guest = $this->guest();
        $this->c->invitation->renew(\Workspace\Domain\ValueObjects\WorkspaceMembershipRole::CREATOR);
        $token = $this->c->invitation->getToken();
        $this->em()->flush();

        self::assertSame(200, $this->accept($guest, $token)->getStatusCode());
        self::assertSame('creator', $this->workspace()->roleOf($guest)?->value);
        self::assertSame(
            (string) $this->c->workspace->getId(),
            (string) $this->em()->find(UserEntity::class, $guest->getId())->getCurrentWorkspace()->getId(),
        );

        self::assertSame(404, $this->accept($guest, $token)->getStatusCode(), 'A token works once.');
    }

    public function testAnExpiredInvitationIsRefused(): void
    {
        $this->connection()->executeStatement(
            "UPDATE workspace_invitation SET expires_at = '2020-01-01 00:00:00' WHERE email = ?",
            ['guest@delta.test'],
        );
        $this->em()->clear();

        self::assertSame(404, $this->accept($this->guest(), $this->c->invitationToken)->getStatusCode());
    }

    public function testAnUnknownTokenIsRefused(): void
    {
        self::assertSame(404, $this->accept($this->guest(), str_repeat('a', 64))->getStatusCode());
    }

    public function testTheAddressIsComparedWithoutItsCase(): void
    {
        $guest = $this->user('GUEST@Delta.Test');
        $this->em()->flush();

        self::assertSame(200, $this->accept($guest, $this->c->invitationToken)->getStatusCode());
    }

    public function testAnotherAddressIsRefusedAndTheInvitationStays(): void
    {
        $other = $this->user('other@delta.test');
        $this->em()->flush();

        $response = $this->accept($other, $this->c->invitationToken);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('invitation_email_mismatch', $this->json($response)['code']);
        self::assertSame(200, $this->accept($this->guest(), $this->c->invitationToken)->getStatusCode());
    }

    public function testAnUnverifiedAddressIsRefused(): void
    {
        $guest = new UserEntity(
            new \User\Domain\ValueObjects\Email('guest@delta.test'),
            new \User\Domain\ValueObjects\FirstName('Guest'),
            new \User\Domain\ValueObjects\LastName('Test'),
        );
        $this->em()->persist($guest);
        $this->em()->flush();

        $response = $this->accept($guest, $this->c->invitationToken);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('invitation_email_unverified', $this->json($response)['code']);
    }

    public function testTheMemberCapHoldsAtAcceptanceToo(): void
    {
        $this->setCap(3); // Reached by the three members since the invitation left.

        $response = $this->accept($this->guest(), $this->c->invitationToken);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('member_cap_reached', $this->json($response)['code']);
        self::assertFalse($this->workspace()->hasUser($this->c->learner->getId()) === false);
        self::assertSame(3, iterator_count($this->workspace()->getUsers()));
    }

    public function testTheMemberCapHoldsAtInvitation(): void
    {
        $this->setCap(4); // Three members and the pending invitation.

        $response = $this->invite('another@delta.test');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('member_cap_reached', $this->json($response)['code']);
    }

    public function testAnExpiredInvitationNoLongerCountsAgainstTheCap(): void
    {
        $this->setCap(4);
        $this->connection()->executeStatement(
            "UPDATE workspace_invitation SET expires_at = '2020-01-01 00:00:00' WHERE email = ?",
            ['guest@delta.test'],
        );
        $this->em()->clear();

        self::assertSame(200, $this->invite('another@delta.test')->getStatusCode());
    }

    public function testInvitingAMemberWhateverTheCaseIsRefused(): void
    {
        self::assertSame(409, $this->invite('Learner@DELTA.test')->getStatusCode());
        self::assertSame(409, $this->invite('OWNER@delta.test')->getStatusCode());
    }

    public function testASameAddressInAnotherCaseIsTheSameInvitation(): void
    {
        self::assertSame(200, $this->invite('Guest@Delta.TEST')->getStatusCode());

        $emails = array_column(
            $this->json($this->request('GET', '/api/workspaces/' . $this->c->id(), $this->c->owner))['invitations'],
            'email',
        );
        self::assertSame(['guest@delta.test'], $emails);
    }

    public function testInvitingAgainKillsTheOldLink(): void
    {
        $old = $this->c->invitationToken;

        self::assertSame(200, $this->invite('guest@delta.test')->getStatusCode());

        self::assertSame(404, $this->accept($this->guest(), $old)->getStatusCode());
    }

    public function testSomeoneWhoLeftCanBeInvitedBack(): void
    {
        $learner = $this->c->learner;
        $path = "/api/workspaces/{$this->c->id()}/users/{$learner->getId()}";
        self::assertSame(200, $this->request('DELETE', $path, $this->c->owner)->getStatusCode());

        $invitation = $this->workspace()->invite(new Email('learner@delta.test'));
        $this->em()->flush();

        self::assertSame(200, $this->accept($learner, $invitation->getToken())->getStatusCode());
        self::assertTrue($this->workspace()->hasUser($learner));
    }

    public function testRevokingAnInvitationKillsItsLink(): void
    {
        $path = "/api/workspaces/{$this->c->id()}/invitations/{$this->c->invitation->getId()}";

        self::assertSame(200, $this->request('DELETE', $path, $this->c->owner)->getStatusCode());

        self::assertSame(404, $this->accept($this->guest(), $this->c->invitationToken)->getStatusCode());
    }

    private function guest(): UserEntity
    {
        $existing = $this->em()->getRepository(UserEntity::class)->findOneBy(['email.value' => 'guest@delta.test']);
        if ($existing instanceof UserEntity) {
            return $existing;
        }

        $guest = $this->user('guest@delta.test');
        $this->em()->flush();

        return $guest;
    }

    private function workspace(): WorkspaceEntity
    {
        $this->em()->clear();

        return $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
    }

    private function accept(UserEntity $user, string $token): ResponseInterface
    {
        return $this->request('POST', '/api/workspaces/invitations/accept', $user, ['token' => $token]);
    }

    private function invite(string $email): ResponseInterface
    {
        return $this->request('POST', "/api/workspaces/{$this->c->id()}/invitations", $this->c->owner, ['email' => $email]);
    }

    private function setCap(int $cap): void
    {
        $this->connection()->executeStatement('UPDATE plan_snapshot SET member_cap = ?', [$cap]);
        $this->em()->clear();
    }
}
