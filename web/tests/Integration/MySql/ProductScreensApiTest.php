<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What the React screens added to the API, on MySQL and through the real router. */
final class ProductScreensApiTest extends HttpTestCase
{
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('screens');
    }

    public function testSigningUpNamesTheCompany(): void
    {
        $response = $this->request('POST', '/api/auth/signup', null, [
            'company' => 'Banque Atlantique',
            'first_name' => 'Awa',
            'last_name' => 'Kone',
            'email' => 'awa@screens.test',
            'password' => 'Un-Mot-De-Passe-Solide-42',
        ]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $user = $this->em()->getRepository(UserEntity::class)->findOneBy(['email.value' => 'awa@screens.test']);
        $workspace = $user->getCurrentWorkspace();
        self::assertSame('Banque Atlantique', $workspace->getName()->value);
        self::assertFalse($workspace->isPersonal());
    }

    public function testSigningUpWithoutACompanyIsRefused(): void
    {
        $response = $this->request('POST', '/api/auth/signup', null, [
            'first_name' => 'Awa',
            'last_name' => 'Kone',
            'email' => 'sans@screens.test',
            'password' => 'Un-Mot-De-Passe-Solide-42',
        ]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('company', $this->json($response)['param']);
    }

    public function testTheLinkTellsWhatItIsForWithoutASession(): void
    {
        $response = $this->request('POST', '/api/auth/invitation', null, ['token' => $this->c->invitationToken]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([
            'email' => 'guest@screens.test',
            'role' => 'learner',
            'workspace' => 'Societe screens',
            'has_account' => false,
        ], $this->json($response));
    }

    public function testAnUnknownOrExpiredLinkSaysNothing(): void
    {
        self::assertSame(404, $this->request('POST', '/api/auth/invitation', null, ['token' => str_repeat('a', 64)])->getStatusCode());

        $this->connection()->executeStatement("UPDATE workspace_invitation SET expires_at = '2020-01-01 00:00:00'");
        $this->em()->clear();
        self::assertSame(404, $this->request('POST', '/api/auth/invitation', null, ['token' => $this->c->invitationToken])->getStatusCode());
        self::assertSame(404, $this->signUp($this->c->invitationToken)->getStatusCode());
    }

    public function testTheLinkCreatesTheAccountOfTheInvitedAddressOnly(): void
    {
        $response = $this->signUp($this->c->invitationToken, ['email' => 'autre@screens.test']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNull($this->em()->getRepository(UserEntity::class)->findOneBy(['email.value' => 'autre@screens.test']));
        $user = $this->em()->getRepository(UserEntity::class)->findOneBy(['email.value' => 'guest@screens.test']);
        self::assertTrue($user->isEmailVerified()->value, 'The link went to this mailbox.');
        self::assertFalse($this->workspace()->hasUser($user), 'Joining stays a separate POST.');

        $accepted = $this->request('POST', '/api/workspaces/invitations/accept', $user, ['token' => $this->c->invitationToken]);
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getBody());
        self::assertSame('learner', $this->workspace()->roleOf($user)?->value);
        self::assertSame(404, $this->signUp($this->c->invitationToken)->getStatusCode(), 'A link works once.');
    }

    public function testTheLinkWorksForAnAddressTheDisposableFilterRefuses(): void
    {
        $this->connection()->executeStatement("UPDATE workspace_invitation SET email = 'binta@example.com'");
        $this->em()->clear();

        $response = $this->signUp($this->c->invitationToken);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertNotNull($this->em()->getRepository(UserEntity::class)->findOneBy(['email.value' => 'binta@example.com']));
    }

    public function testAnExistingAccountCannotBeCreatedAgain(): void
    {
        $this->user('guest@screens.test');
        $this->em()->flush();

        self::assertTrue($this->json($this->request('POST', '/api/auth/invitation', null, ['token' => $this->c->invitationToken]))['has_account']);
        self::assertSame(409, $this->signUp($this->c->invitationToken)->getStatusCode());
    }

    public function testAddressesOfMembersGoToThoseWhoManage(): void
    {
        $path = '/api/workspaces/' . $this->c->id();

        $managed = $this->json($this->request('GET', $path, $this->c->admin));
        self::assertContains('learner@screens.test', array_column($managed['users'], 'email'));
        self::assertSame('owner@screens.test', $managed['owner']['email']);

        $creator = $this->json($this->request('GET', $path, $this->c->creator));
        self::assertNotEmpty($creator['users']);
        self::assertArrayNotHasKey('email', $creator['users'][0]);
        self::assertArrayNotHasKey('email', $creator['owner']);

        $learner = $this->json($this->request('GET', $path, $this->c->learner));
        self::assertArrayNotHasKey('users', $learner, 'A learner does not list colleagues.');
    }

    public function testTheAccountSaysTheRoleInTheCurrentCompany(): void
    {
        self::assertSame('owner', $this->json($this->request('GET', '/api/account', $this->c->owner))['workspace_role']);
        self::assertSame('learner', $this->json($this->request('GET', '/api/account', $this->c->learner))['workspace_role']);
    }

    public function testTheOverviewIsForTheOwnerAndCountsWhatIsUsed(): void
    {
        self::assertSame(403, $this->request('GET', '/api/billing/overview', $this->c->admin)->getStatusCode());

        $overview = $this->json($this->request('GET', '/api/billing/overview', $this->c->owner));

        self::assertSame(3, $overview['usage']['members']['used']);
        self::assertTrue($overview['subscription']['is_entitled']);
        self::assertSame('active', $overview['subscription']['status']);
    }

    public function testAnOrderReadsFromItsOwnCompanyOnly(): void
    {
        $other = $this->company('other');
        $path = '/api/billing/orders/' . $this->c->order->getId();

        self::assertSame(200, $this->request('GET', $path, $this->c->owner)->getStatusCode());
        self::assertSame(404, $this->request('GET', $path, $other->owner)->getStatusCode());
        self::assertSame(403, $this->request('GET', $path, $this->c->admin)->getStatusCode());
    }

    /** @param array<string,string> $extra */
    private function signUp(string $token, array $extra = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('POST', '/api/auth/invitation/signup', null, [
            'token' => $token,
            'first_name' => 'Moussa',
            'last_name' => 'Traore',
            'password' => 'Un-Mot-De-Passe-Solide-42',
        ] + $extra);
    }

    private function workspace(): WorkspaceEntity
    {
        $this->em()->clear();

        return $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
    }
}
