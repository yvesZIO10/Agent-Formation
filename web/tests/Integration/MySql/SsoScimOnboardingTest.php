<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Learning\Domain\Entities\AssignmentEntity;
use Learning\Domain\Entities\LessonEntity;
use User\Domain\Entities\UserEntity;
use Workspace\Application\WorkspaceSsoService;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipStatus;

/**
 * Lot 14, PR 14.3: Integration tests for Workspace SSO config (Pro+), SCIM 2.0 provisioning
 * (`/scim/v2/Users` & `/scim/v2/Groups`, Enterprise), SHA-256 hashed tokens, reversible deactivation
 * preserving compliance history, cross-tenant isolation, and idempotent C3 onboarding rules.
 */
final class SsoScimOnboardingTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $entCompany;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('scim-std-co');
        $this->proCompany = $this->company('scim-pro-co');
        $this->entCompany = $this->company('scim-ent-co');
        $this->otherCompany = $this->company('scim-other-co');

        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->entCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
        $this->subscribePlan($this->otherCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
    }

    public function testPlanTierGuardsForSsoAndScim(): void
    {
        // Standard blocks SSO update (403) and SCIM token creation (403).
        $stdSso = $this->api('PUT', "/api/workspaces/{$this->stdCompany->id()}/sso", $this->stdCompany->owner, [
            'provider' => 'microsoft',
            'enabled' => true,
            'allowed_domains' => ['standard.test'],
        ]);
        self::assertSame(403, $stdSso['status']);
        self::assertSame('feature_not_included', $stdSso['body']['code'] ?? null);

        $stdScim = $this->api('POST', "/api/workspaces/{$this->stdCompany->id()}/scim/tokens", $this->stdCompany->owner, [
            'label' => 'Entra Standard',
        ]);
        self::assertSame(403, $stdScim['status']);
        self::assertSame('feature_not_included', $stdScim['body']['code'] ?? null);

        // Pro allows SSO (200) but blocks SCIM (403). A domain counts only as the verified address of the
        // owner or of an admin, never a public mailbox: anyone else's is refused (422).
        foreach (['pro-corp.com', 'gmail.com'] as $unproven) {
            $refused = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/sso", $this->proCompany->owner, [
                'provider' => 'microsoft',
                'enabled' => true,
                'allowed_domains' => [$unproven],
            ]);
            self::assertSame(422, $refused['status'], json_encode($refused));
        }
        $proSso = $this->api('PUT', "/api/workspaces/{$this->proCompany->id()}/sso", $this->proCompany->owner, [
            'provider' => 'microsoft',
            'enabled' => true,
            'tenant_id' => '11111111-2222-3333-4444-555555555555',
            'allowed_domains' => ['scim-pro-co.test'],
            'enforce_sso' => true,
            'default_role' => 'learner',
        ]);
        self::assertSame(200, $proSso['status'], json_encode($proSso));
        self::assertTrue($proSso['body']['data']['enabled']);
        self::assertSame(['scim-pro-co.test'], $proSso['body']['data']['allowed_domains']);

        $proScim = $this->api('POST', "/api/workspaces/{$this->proCompany->id()}/scim/tokens", $this->proCompany->owner, [
            'label' => 'Entra Pro',
        ]);
        self::assertSame(403, $proScim['status']);
        self::assertSame('feature_not_included', $proScim['body']['code'] ?? null);

        // Learner cannot read or edit SSO/SCIM/Onboarding (403).
        $learnerSso = $this->api('GET', "/api/workspaces/{$this->proCompany->id()}/sso", $this->proCompany->learner);
        self::assertSame(403, $learnerSso['status']);
    }

    public function testScim20UsersGroupsReversibleDeactivationCrossTenantAndC3Onboarding(): void
    {
        [$courseId, $lessonId] = $this->createPublishedCourse($this->entCompany, 'Onboarding Sécurité SCIM');

        // 1. Enterprise owner creates a SCIM bearer token (raw token returned ONCE, hashed in DB).
        $tokRes = $this->api('POST', "/api/workspaces/{$this->entCompany->id()}/scim/tokens", $this->entCompany->owner, [
            'label' => 'Entra ID Prod',
        ]);
        self::assertSame(201, $tokRes['status'], json_encode($tokRes));
        $rawToken = (string) ($tokRes['body']['data']['token'] ?? '');
        $tokenId = (string) ($tokRes['body']['data']['id'] ?? '');
        self::assertStringStartsWith('dbx_scim_', $rawToken);

        // Verify raw token is NOT exposed in GET list.
        $tokList = $this->api('GET', "/api/workspaces/{$this->entCompany->id()}/scim/tokens", $this->entCompany->owner);
        self::assertSame(200, $tokList['status']);
        self::assertArrayNotHasKey('token', $tokList['body']['data']['tokens'][0] ?? []);

        // 2. Create SCIM Group "Finance" -> maps to workspace Team.
        $grpRes = $this->scim('POST', '/scim/v2/Groups', $rawToken, [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:Group'],
            'displayName' => 'Finance',
        ]);
        self::assertSame(201, $grpRes['status'], json_encode($grpRes));
        self::assertStringContainsString('application/scim+json', $grpRes['contentType']);
        $groupId = (string) $grpRes['body']['id'];

        // 3. Configure C3 Automatic Onboarding Rule: team "Finance" -> course "Onboarding Sécurité SCIM" (14 days).
        $ruleRes = $this->api('POST', "/api/workspaces/{$this->entCompany->id()}/onboarding-rules", $this->entCompany->owner, [
            'team_id' => $groupId,
            'item_kind' => 'course',
            'item_id' => $courseId,
            'due_days' => 14,
        ]);
        self::assertSame(201, $ruleRes['status'], json_encode($ruleRes));

        // 4. SCIM provisions only the addresses of a domain the company proved, listed in its SSO settings:
        //    another company's account is neither attached nor named (400), whatever exists.
        $domains = $this->api('PUT', "/api/workspaces/{$this->entCompany->id()}/sso", $this->entCompany->owner, [
            'provider' => 'microsoft',
            'enabled' => false,
            'allowed_domains' => ['scim-ent-co.test'],
        ]);
        self::assertSame(200, $domains['status'], json_encode($domains));
        $outside = $this->scim('POST', '/scim/v2/Users', $rawToken, [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
            'userName' => 'learner@scim-other-co.test',
            'active' => true,
        ]);
        self::assertSame(400, $outside['status'], json_encode($outside));
        self::assertStringNotContainsString('Person', json_encode($outside['body']) ?: '');

        // Provision new user via SCIM POST /scim/v2/Users.
        $userRes = $this->scim('POST', '/scim/v2/Users', $rawToken, [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
            'userName' => 'awa.scim@scim-ent-co.test',
            'name' => ['givenName' => 'Awa', 'familyName' => 'Diallo'],
            'active' => true,
        ]);
        self::assertSame(201, $userRes['status'], json_encode($userRes));
        $scimUserId = (string) $userRes['body']['id'];
        self::assertTrue($userRes['body']['active']);

        // 5. Add user to SCIM Group "Finance" via PATCH -> triggers C3 onboarding rule automatically!
        $patchGrp = $this->scim('PATCH', "/scim/v2/Groups/{$groupId}", $rawToken, [
            'Operations' => [
                ['op' => 'add', 'path' => 'members', 'value' => [['value' => $scimUserId]]],
            ],
        ]);
        self::assertSame(200, $patchGrp['status'], json_encode($patchGrp));
        self::assertCount(1, $patchGrp['body']['members'] ?? []);

        // Verify assignment was auto-created for Awa!
        $this->em()->clear();
        $assignments1 = $this->em()->getRepository(AssignmentEntity::class)->findBy([
            'workspace' => $this->entCompany->workspace->getId(),
        ]);
        self::assertCount(1, $assignments1, 'C3 onboarding rule must auto-assign the course');

        // Re-running PATCH add on same group is strictly IDEMPOTENT (still 1 assignment!).
        $patchGrpAgain = $this->scim('PATCH', "/scim/v2/Groups/{$groupId}", $rawToken, [
            'Operations' => [
                ['op' => 'add', 'path' => 'members', 'value' => [['value' => $scimUserId]]],
            ],
        ]);
        self::assertSame(200, $patchGrpAgain['status']);
        $this->em()->clear();
        $assignments2 = $this->em()->getRepository(AssignmentEntity::class)->findBy([
            'workspace' => $this->entCompany->workspace->getId(),
        ]);
        self::assertCount(1, $assignments2, 'C3 onboarding rule must be strictly idempotent');

        // 6. Filter /scim/v2/Users by userName eq "..." returns only Awa.
        $filtered = $this->scim('GET', '/scim/v2/Users?filter=' . rawurlencode('userName eq "awa.scim@scim-ent-co.test"'), $rawToken);
        self::assertSame(200, $filtered['status']);
        self::assertSame(1, $filtered['body']['totalResults']);

        // 7. Reversible deactivation via PATCH active=false -> membership SUSPENDED, assignment preserved!
        $deact = $this->scim('PATCH', "/scim/v2/Users/{$scimUserId}", $rawToken, [
            'Operations' => [
                ['op' => 'replace', 'path' => 'active', 'value' => false],
            ],
        ]);
        self::assertSame(200, $deact['status']);
        self::assertFalse($deact['body']['active']);

        $this->em()->clear();
        $m = $this->em()->getRepository(WorkspaceMembershipEntity::class)->findOneBy([
            'workspace' => $this->entCompany->workspace->getId(),
            'user' => $scimUserId,
        ]);
        self::assertNotNull($m);
        self::assertSame(WorkspaceMembershipStatus::SUSPENDED, $m->getStatus());
        // Compliance history (assignment) is preserved!
        $assignmentsAfterDeact = $this->em()->getRepository(AssignmentEntity::class)->findBy([
            'workspace' => $this->entCompany->workspace->getId(),
        ]);
        self::assertCount(1, $assignmentsAfterDeact);

        // Reactivate via PATCH active=true -> membership ACTIVE again!
        $react = $this->scim('PATCH', "/scim/v2/Users/{$scimUserId}", $rawToken, [
            'Operations' => [
                ['op' => 'replace', 'path' => 'active', 'value' => true],
            ],
        ]);
        self::assertSame(200, $react['status']);
        self::assertTrue($react['body']['active']);

        // 8. Cross-tenant isolation: token from otherCompany gets 404 on entCompany's user & group!
        $otherTokRes = $this->api('POST', "/api/workspaces/{$this->otherCompany->id()}/scim/tokens", $this->otherCompany->owner, [
            'label' => 'Other Entra',
        ]);
        $otherRawToken = (string) $otherTokRes['body']['data']['token'];
        $crossUser = $this->scim('GET', "/scim/v2/Users/{$scimUserId}", $otherRawToken);
        self::assertSame(404, $crossUser['status']);
        $crossGroup = $this->scim('GET', "/scim/v2/Groups/{$groupId}", $otherRawToken);
        self::assertSame(404, $crossGroup['status']);

        // 9. QA regression checks: ServiceProviderConfig, PUT Group, Entra string boolean "False", owner protection,
        //    SSO enforce_sso (blocks learner, allows owner break-glass), federated auto-provisioning & C3 manual team add.
        $spc = $this->scim('GET', '/scim/v2/ServiceProviderConfig', $rawToken);
        self::assertSame(200, $spc['status']);
        self::assertTrue($spc['body']['patch']['supported'] ?? false);

        $putGrp = $this->scim('PUT', "/scim/v2/Groups/{$groupId}", $rawToken, [
            'displayName' => 'Finance & Audit',
            'members' => [['value' => $scimUserId]],
        ]);
        self::assertSame(200, $putGrp['status']);
        self::assertSame('Finance & Audit', $putGrp['body']['displayName']);

        // Entra ID sends string "False" on PUT -> must suspend (not coerce to true!).
        $strFalse = $this->scim('PUT', "/scim/v2/Users/{$scimUserId}", $rawToken, ['active' => 'False']);
        self::assertSame(200, $strFalse['status']);
        self::assertFalse($strFalse['body']['active'], 'String "False" must suspend user, never coerce to true');

        // Owner cannot be suspended via SCIM (400).
        $ownerSuspend = $this->scim('DELETE', "/scim/v2/Users/{$this->entCompany->owner->getId()}", $rawToken);
        self::assertSame(400, $ownerSuspend['status']);

        // Configure SSO on entCompany with enforce_sso=true and test password block + owner break-glass + federated join.
        $entSso = $this->api('PUT', "/api/workspaces/{$this->entCompany->id()}/sso", $this->entCompany->owner, [
            'provider' => 'microsoft',
            'enabled' => true,
            'tenant_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'allowed_domains' => ['scim-ent-co.test'],
            'enforce_sso' => true,
            'default_role' => 'creator',
        ]);
        self::assertSame(200, $entSso['status']);

        $ssoSvc = $this->service(WorkspaceSsoService::class);
        $entLearner = $this->em()->find(UserEntity::class, $this->entCompany->learner->getId());
        $entOwner = $this->em()->find(UserEntity::class, $this->entCompany->owner->getId());
        self::assertNotNull($entLearner);
        self::assertNotNull($entOwner);
        self::assertNotNull($ssoSvc->isPasswordLoginBlocked($entLearner), 'Learner must be blocked when enforce_sso=true');
        self::assertNull($ssoSvc->isPasswordLoginBlocked($entOwner), 'Workspace owner retains break-glass password access');

        // Federated login auto-provisions domain user with default_role='creator' when tenant_id matches.
        $fedUser = $this->user('koffi@scim-ent-co.test');
        $this->em()->flush();
        self::assertSame(0, $ssoSvc->applyOnFederatedLogin($fedUser, 'microsoft', '99999999-0000-0000-0000-000000000000'), 'Wrong tenant_id must not join');
        self::assertSame(1, $ssoSvc->applyOnFederatedLogin($fedUser, 'microsoft', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'), 'Matching domain+tenant must join');

        // Manual team add triggers C3 onboarding rule for the added member.
        $addTeam = $this->api(
            'POST',
            "/api/workspaces/{$this->entCompany->id()}/teams/{$groupId}/members",
            $this->entCompany->owner,
            ['user_id' => (string) $fedUser->getId()],
        );
        self::assertSame(200, $addTeam['status'], json_encode($addTeam));
        $this->em()->clear();
        $fedAssignments = $this->em()->getRepository(AssignmentEntity::class)->findBy([
            'workspace' => $this->entCompany->workspace->getId(),
            'user' => $fedUser->getId(),
        ]);
        self::assertCount(1, $fedAssignments, 'Manual team add must trigger C3 onboarding rule');

        // 10. Revoking the SCIM token immediately invalidates it (401).
        $rev = $this->api('DELETE', "/api/workspaces/{$this->entCompany->id()}/scim/tokens/{$tokenId}", $this->entCompany->owner);
        self::assertSame(200, $rev['status']);

        $afterRev = $this->scim('GET', '/scim/v2/Users', $rawToken);
        self::assertSame(401, $afterRev['status']);
        self::assertNotEmpty($lessonId);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int,body:array<string,mixed>}
     */
    private function api(string $method, string $path, UserEntity $user, array $body = []): array
    {
        $response = $this->request($method, $path, $user, $body);
        $decoded = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * @param array<string,mixed> $body
     * @return array{status:int,contentType:string,body:array<string,mixed>}
     */
    private function scim(string $method, string $path, string $bearerToken, array $body = []): array
    {
        $response = $this->request($method, $path, null, $body, ['Authorization' => 'Bearer ' . $bearerToken]);
        $decoded = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'contentType' => $response->getHeaderLine('Content-Type'),
            'body' => is_array($decoded) ? $decoded : [],
        ];
    }

    private function subscribePlan(WorkspaceEntity $workspace, string $tier): void
    {
        $ws = $this->em()->find(WorkspaceEntity::class, $workspace->getId());
        self::assertNotNull($ws);

        $plan = new PlanEntity(new Title('Plan ' . $tier), new Price(10000), BillingCycle::MONTHLY);
        $plan->setTier($tier);
        $this->em()->persist($plan);

        $snapshot = $plan->getSnapshot();
        $sub = new SubscriptionEntity($ws, $snapshot);
        $sub->grantPeriod(30);
        $this->em()->persist($sub);
        $ws->subscribe($sub);
        $this->em()->flush();

        $this->connection()->executeStatement(
            'UPDATE plan_snapshot SET tier = ? WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($snapshot);
    }

    /** @return array{0:string,1:string} */
    private function createPublishedCourse(Company $company, string $title): array
    {
        $created = $this->api('POST', "/api/workspaces/{$company->id()}/courses", $company->creator, ['title' => $title]);
        self::assertSame(201, $created['status'], json_encode($created));
        $courseId = (string) $created['body']['data']['id'];
        $sectionId = (string) $created['body']['data']['sections'][0]['id'];

        $add1 = $this->api('POST', "/api/workspaces/{$company->id()}/courses/{$courseId}/sections/{$sectionId}/lessons", $company->creator, [
            'type' => LessonEntity::TEXT,
            'title' => 'Leçon 1 — Accueil',
            'body' => 'Bienvenue dans l’équipe.',
        ]);
        self::assertSame(201, $add1['status'], json_encode($add1));
        $lessonId = (string) $add1['body']['data']['sections'][0]['lessons'][0]['id'];

        $pub = $this->api('PATCH', "/api/workspaces/{$company->id()}/courses/{$courseId}", $company->creator, ['status' => 'published']);
        self::assertSame(200, $pub['status'], json_encode($pub));

        return [$courseId, $lessonId];
    }
}
