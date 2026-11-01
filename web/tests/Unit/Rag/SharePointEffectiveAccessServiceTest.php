<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Dataset\Domain\Entities\FileUnitEntity;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\SharePoint\SharePointItem;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\Entities\DelegatedCredentialEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\MicrosoftWorkspaceIdentityEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDocumentProvenanceEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\Repositories\DelegatedCredentialRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\MicrosoftClientId;
use Microsoft\Domain\ValueObjects\MicrosoftObjectId;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use PHPUnit\Framework\TestCase;
use Rag\Application\Security\SharePointEffectiveAccessService;
use Rag\Domain\Entities\RagAssistantBindingEntity;
use Rag\Domain\Entities\RagRemoteDocumentEntity;
use Rag\Domain\Entities\RagWorkspaceConnectionEntity;
use Rag\Domain\Entities\SharePointDocumentUserAccessEntity;
use Rag\Domain\Repositories\SharePointDocumentUserAccessRepositoryInterface;
use Rag\Domain\ValueObjects\RagClassification;
use Rag\Domain\ValueObjects\SharePointAccessDecision;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class SharePointEffectiveAccessServiceTest extends TestCase
{
    public function testBulkStatusPreservesExpirationAndSourceVersionChecks(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $decision = new SharePointDocumentUserAccessEntity($workspace, $document, $user, SharePointAccessDecision::ALLOW, 'GRAPH_READ_CONFIRMED');
        $repository = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
        $repository->expects(self::never())->method('find');
        $repository->expects(self::exactly(4))->method('findForDocuments')
            ->with($workspace->getId(), [$document], $user->getId())->willReturn([$decision]);
        $service = new SharePointEffectiveAccessService(
            $this->createStub(MicrosoftWorkspaceIdentityRepositoryInterface::class),
            $this->createStub(DelegatedCredentialRepositoryInterface::class), $repository,
            $this->createStub(SharePointBrowserInterface::class), $this->createStub(EntityManagerInterface::class));
        $id = (string) $document->getId();
        self::assertSame([$id => SharePointAccessDecision::ALLOW], $service->currentDecisions($user, $workspace, [$document]));
        (new ReflectionProperty($decision, 'checkedAt'))->setValue($decision, new \DateTimeImmutable('@0'));
        self::assertSame([], $service->currentDecisions($user, $workspace, [$document]));
        $decision->record(SharePointAccessDecision::ALLOW, $document->getVersion() + 1, 'GRAPH_READ_CONFIRMED');
        self::assertSame([], $service->currentDecisions($user, $workspace, [$document]));
        $decision->record(SharePointAccessDecision::DENY, $document->getVersion(), 'GRAPH_READ_DENIED');
        self::assertSame([$id => SharePointAccessDecision::DENY], $service->currentDecisions($user, $workspace, [$document]));
    }

    public function testOwnerReceivesPassageOnlyAfterPositiveDelegatedGraphRead(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->expects(self::once())->method('itemWithinRoot')->with(
            self::isInstanceOf(\Microsoft\Application\Graph\GraphSecurityContext::class),
            $document->getBinding()->getDrive(), $document->getItemId(), $document->getBinding()->getFolderItemId(),
        )->willReturn(new SharePointItem(
            $document->getItemId(), 'Policy.pdf', false, 100, 'e1', 'c1', null,
            'https://tenant.sharepoint.com/sites/team/Policy.pdf', 'root', 'application/pdf',
        ));
        [$service, $recorded] = $this->service($identity, $credential, $browser);

        self::assertTrue($service->verify($user, $workspace, $document));
        self::assertSame(SharePointAccessDecision::ALLOW, $recorded()->getDecision());
        self::assertSame('GRAPH_READ_CONFIRMED', $recorded()->getReasonCode());
    }

    public function testGraphForbiddenFailsClosedWithoutExposingDocument(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willThrowException(new GraphClientException(
            'GRAPH_PERMISSION_DENIED', 'Access denied.', 403,
        ));
        [$service, $recorded] = $this->service($identity, $credential, $browser);

        self::assertFalse($service->verify($user, $workspace, $document));
        self::assertSame(SharePointAccessDecision::DENY, $recorded()->getDecision());
        self::assertSame('GRAPH_READ_DENIED', $recorded()->getReasonCode());
    }

    public function testTimeoutAndMissingCredentialAreUnknownAndFailClosed(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willThrowException(new \RuntimeException('timeout'));
        [$service, $recorded] = $this->service($identity, $credential, $browser);
        self::assertFalse($service->verify($user, $workspace, $document));
        self::assertSame(SharePointAccessDecision::UNKNOWN, $recorded()->getDecision());

        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->expects(self::never())->method('itemWithinRoot');
        [$service, $recorded] = $this->service($identity, null, $browser);
        self::assertFalse($service->verify($user, $workspace, $document));
        self::assertSame('MICROSOFT_RECONNECT_REQUIRED', $recorded()->getReasonCode());
    }

    public function testTechnicalFailureKeepsAFreshAllowButARefusalStillWins(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $decision = new SharePointDocumentUserAccessEntity($workspace, $document, $user, SharePointAccessDecision::ALLOW, 'GRAPH_READ_CONFIRMED');
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);
        $decisions = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
        $decisions->method('find')->willReturn($decision);
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willReturnOnConsecutiveCalls(
            self::throwException(new \DomainException('Encrypted token integrity validation failed.')),
            self::throwException(new GraphClientException('GRAPH_FORBIDDEN', 'Forbidden.', 403)),
        );
        $service = new SharePointEffectiveAccessService($identities, $credentials, $decisions, $browser, $this->createMock(EntityManagerInterface::class));

        self::assertTrue($service->verify($user, $workspace, $document));
        self::assertSame(SharePointAccessDecision::ALLOW, $decision->getDecision());

        self::assertFalse($service->verify($user, $workspace, $document));
        self::assertSame(SharePointAccessDecision::DENY, $decision->getDecision());
    }

    /**
     * The real access rule used in production. Retrieval tests replace it with
     * one that allows everything, so a regression here would have passed CI.
     *
     * @return iterable<string,array{\Closure(RagRemoteDocumentEntity):void}>
     */
    public static function withdrawnDocuments(): iterable
    {
        yield 'site disconnected' => [static fn (RagRemoteDocumentEntity $d) => $d->getBinding()->getSite()->revoke()];
        yield 'Microsoft connection suspended' => [static fn (RagRemoteDocumentEntity $d) => $d->getBinding()->getSite()->getConnection()->suspend()];
        yield 'library no longer valid' => [static fn (RagRemoteDocumentEntity $d) => $d->getBinding()->getDrive()->markStale()];
        yield 'folder unbound' => [static fn (RagRemoteDocumentEntity $d) => $d->getBinding()->revoke()];
        yield 'file gone from SharePoint' => [static fn (RagRemoteDocumentEntity $d) => $d->getProvenance()->markSourceMissing()];
    }

    /** @dataProvider withdrawnDocuments */
    public function testTheRealAccessPolicyRefusesAWithdrawnDocumentWithoutAskingMicrosoft(\Closure $withdraw): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->expects(self::never())->method('itemWithinRoot');
        $policy = $this->policy($identity, $credential, $browser);
        $withdraw($document);

        self::assertFalse($policy->canRead($user, $workspace, $document));
    }

    public function testTheRealAccessPolicyRefusesAnotherWorkspaceAndOtherwiseAsksMicrosoft(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $other = $user->createWorkspace(new Name('Other'));
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->expects(self::exactly(2))->method('itemWithinRoot')->willReturnOnConsecutiveCalls(
            new SharePointItem('item-id', 'Policy.pdf', false, 100, 'e1', null, null,
                'https://tenant.sharepoint.com/sites/team/Documents/Policy.pdf', 'root', 'application/pdf'),
            self::throwException(new GraphClientException('GRAPH_FORBIDDEN', 'Forbidden.', 403)),
        );
        $policy = $this->policy($identity, $credential, $browser);

        self::assertFalse($policy->canRead($user, $other, $document));
        self::assertTrue($policy->canRead($user, $workspace, $document), 'Microsoft confirms the member can read it');
        self::assertFalse($policy->canRead($user, $workspace, $document), 'Microsoft refuses it');
    }

    /** « Suspendre » a source used to stop its sync but not its answers. */
    public function testASuspendedSourceOrADocumentWithoutSourceIsNotSearchable(): void
    {
        [, $workspace, , , $document] = $this->fixture();
        $document->markReady();
        $assistant = $document->getAssistant();
        $source = new \Microsoft\Domain\Entities\SharePointSourceScopeEntity($document->getBinding(), 'Documents');
        $eligibility = \Rag\Application\Services\KnowledgeEligibility::class;

        self::assertTrue($eligibility::isSearchable($document, $workspace, $assistant, $eligibility::searchableBindings([$source])));
        self::assertFalse($eligibility::isSearchable($document, $workspace, $assistant, $eligibility::searchableBindings([])), 'no source');
        $source->suspend();
        self::assertFalse($eligibility::isSearchable($document, $workspace, $assistant, $eligibility::searchableBindings([$source])), 'suspended');
    }

    /** An Agent must not be the way around the allowed-models list of the chat. */
    public function testAnAgentWithAModelOutsideTheAllowedListCannotReadInternalDocuments(): void
    {
        $previous = [getenv('ENVIRONMENT'), getenv('INTERNAL_KNOWLEDGE_MODELS')];
        $previousEnv = array_intersect_key($_ENV, ['ENVIRONMENT' => 1, 'INTERNAL_KNOWLEDGE_MODELS' => 1]);
        putenv('ENVIRONMENT=prod');
        putenv('INTERNAL_KNOWLEDGE_MODELS=openrouter/~google/gemini-flash-latest');
        $_ENV['ENVIRONMENT'] = 'prod';
        $_ENV['INTERNAL_KNOWLEDGE_MODELS'] = 'openrouter/~google/gemini-flash-latest';
        try {
            $knowledge = (new \ReflectionClass(\AgentWork\Application\MissionKnowledge::class))->newInstanceWithoutConstructor();
            $this->expectException(\AgentWork\Domain\MissionException::class);
            $this->expectExceptionMessage('knowledge_model_not_approved');
            $knowledge->search(['payload' => ['configuration' => ['model' => 'gpt-5.5']]], 'policy', new Id());
        } finally {
            foreach (['ENVIRONMENT', 'INTERNAL_KNOWLEDGE_MODELS'] as $i => $key) {
                putenv($previous[$i] === false ? $key : $key . '=' . $previous[$i]);
                unset($_ENV[$key]);
            }
            $_ENV += $previousEnv;
        }
    }

    private function policy(
        MicrosoftWorkspaceIdentityEntity $identity,
        DelegatedCredentialEntity $credential,
        SharePointBrowserInterface $browser,
    ): \Rag\Application\Security\AvataworkRagDocumentAccessPolicy {
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);

        return new \Rag\Application\Security\AvataworkRagDocumentAccessPolicy(
            (new \ReflectionClass(\Access\Domain\Services\AccessDecisionService::class))->newInstanceWithoutConstructor(),
            new SharePointEffectiveAccessService(
                $identities,
                $credentials,
                $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class),
                $browser,
                $this->createMock(EntityManagerInterface::class),
            ),
        );
    }

    public function testOnlyAFreshAllowForTheCurrentVersionCanPrefilterRetrieval(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $decision = new SharePointDocumentUserAccessEntity(
            $workspace,
            $document,
            $user,
            SharePointAccessDecision::ALLOW,
            'GRAPH_READ_CONFIRMED',
        );
        $decisions = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
        $decisions->method('find')->willReturn($decision);
        $service = new SharePointEffectiveAccessService(
            $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class),
            $this->createMock(DelegatedCredentialRepositoryInterface::class),
            $decisions,
            $this->createMock(SharePointBrowserInterface::class),
            $this->createMock(EntityManagerInterface::class),
        );

        self::assertTrue($service->hasCurrentAllow($user, $workspace, $document));
        self::assertFalse($service->needsRefresh($user, $workspace, $document));

        (new ReflectionProperty($decision, 'checkedAt'))->setValue(
            $decision,
            new \DateTimeImmutable('-1 day'),
        );
        self::assertFalse($service->hasCurrentAllow($user, $workspace, $document));
        self::assertTrue($service->needsRefresh($user, $workspace, $document));

        (new ReflectionProperty($decision, 'checkedAt'))->setValue($decision, new \DateTimeImmutable());
        (new ReflectionProperty($decision, 'sourceVersion'))->setValue($decision, $document->getVersion() + 1);
        self::assertFalse($service->hasCurrentAllow($user, $workspace, $document));
        self::assertTrue($service->needsRefresh($user, $workspace, $document));
    }

    public function testUnknownProofIsRetriedQuicklyAndNeverBecomesACachedDenial(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $decision = new SharePointDocumentUserAccessEntity($workspace, $document, $user, SharePointAccessDecision::UNKNOWN, 'GRAPH_READ_UNCERTAIN');
        $decisions = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
        $decisions->method('find')->willReturn($decision);
        $service = new SharePointEffectiveAccessService(
            $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class),
            $this->createMock(DelegatedCredentialRepositoryInterface::class),
            $decisions, $this->createMock(SharePointBrowserInterface::class), $this->createMock(EntityManagerInterface::class),
        );
        self::assertFalse($service->hasCurrentAllow($user, $workspace, $document));
        self::assertFalse($service->hasCurrentDeny($user, $workspace, $document));
        self::assertFalse($service->needsRefresh($user, $workspace, $document));
        (new ReflectionProperty($decision, 'checkedAt'))->setValue($decision, new \DateTimeImmutable('-31 seconds'));
        self::assertTrue($service->needsRefresh($user, $workspace, $document));
    }

    public function testWarmupBudgetServesNeverCheckedAndOldestUsersBeforeEarlierLoopEntries(): void
    {
        [$owner, $workspace, $ownerIdentity, $credential, $document] = $this->fixture();
        $member = new UserEntity(new Email('member@example.test'), new FirstName('Member'), new LastName('Test'));
        $workspace->addUser($member);
        $tenant = $document->getBinding()->getSite()->getConnection();
        $memberIdentity = new MicrosoftWorkspaceIdentityEntity($workspace, $tenant, $member, new MicrosoftObjectId('66666666-6666-4666-8666-666666666666'));
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('listForWorkspaceConnection')->willReturn([$ownerIdentity, $memberIdentity]);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturnCallback(static fn ($workspaceId, $connection, $user) => $user === $owner ? $ownerIdentity : $memberIdentity);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturnCallback(static fn ($workspaceId, $connection, $identity, $clientId) => new DelegatedCredentialEntity($workspace, $connection, $identity, $clientId));
        $cache = [(string) $owner->getId() => new SharePointDocumentUserAccessEntity($workspace, $document, $owner, SharePointAccessDecision::ALLOW, 'GRAPH_READ_CONFIRMED')];
        (new ReflectionProperty($cache[(string) $owner->getId()], 'checkedAt'))->setValue($cache[(string) $owner->getId()], new \DateTimeImmutable('-20 minutes'));
        $decisions = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
        $decisions->method('find')->willReturnCallback(static function ($workspaceId, $source, $userId) use (&$cache) { return $cache[(string) $userId] ?? null; });
        $decisions->method('add')->willReturnCallback(static function ($decision) use (&$cache) { $cache[(string) $decision->getUser()->getId()] = $decision; });
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->method('itemWithinRoot')->willReturn(new SharePointItem($document->getItemId(), 'Policy.pdf', false, 100, 'e1', 'c1', null, 'https://tenant.sharepoint.com/sites/team/Policy.pdf', 'root', 'application/pdf'));
        $access = new SharePointEffectiveAccessService($identities, $credentials, $decisions, $browser, $this->createMock(EntityManagerInterface::class));
        $connections = $this->createMock(\Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface::class);
        $connections->method('listActiveAfter')->willReturn([$tenant]);
        $documents = $this->createMock(\Rag\Domain\Repositories\RagRemoteDocumentRepositoryInterface::class);
        $documents->method('findReadyForWorkspace')->willReturn([$document]);
        $warmup = new \Rag\Application\Security\SharePointAccessWarmupService($connections, $identities, $documents, $access, $this->createMock(\Rag\Domain\Repositories\RagMaintenanceCursorRepositoryInterface::class));

        self::assertSame(1, $warmup->warm(1));
        self::assertArrayHasKey((string) $member->getId(), $cache, 'Never-checked later member must precede expired owner.');
        self::assertTrue($access->needsRefresh($owner, $workspace, $document));
        (new ReflectionProperty($cache[(string) $member->getId()], 'checkedAt'))->setValue($cache[(string) $member->getId()], new \DateTimeImmutable('-30 minutes'));
        self::assertSame(1, $warmup->warm(1));
        self::assertFalse($access->needsRefresh($member, $workspace, $document), 'Oldest member must still win after an entire TTL cycle.');
        self::assertTrue($access->needsRefresh($owner, $workspace, $document));
        self::assertSame(1, $warmup->warm(1));
        self::assertFalse($access->needsRefresh($owner, $workspace, $document));
    }

    public function testDocumentOutsideConfiguredFolderFailsClosedWithoutChangingSharedSource(): void
    {
        [$user, $workspace, $identity, $credential, $document] = $this->fixture();
        $before = $document->getProvenance()->getState();
        $browser = $this->createMock(SharePointBrowserInterface::class);
        $browser->expects(self::never())->method('item');
        $browser->expects(self::once())->method('itemWithinRoot')->with(
            self::anything(), $document->getBinding()->getDrive(), $document->getItemId(), $document->getBinding()->getFolderItemId(),
        )->willThrowException(new GraphClientException('SHAREPOINT_ITEM_OUTSIDE_ROOT', 'Outside configured source.', 403));
        [$service, $recorded] = $this->service($identity, $credential, $browser);
        self::assertFalse($service->verify($user, $workspace, $document));
        self::assertSame(SharePointAccessDecision::DENY, $recorded()->getDecision());
        self::assertSame(\Rag\Domain\ValueObjects\RagDocumentStatus::READY, $document->getStatus());
        self::assertSame($before, $document->getProvenance()->getState());
    }

    public function testChangedOrUnconfirmedVersionNeverAuthorizesIndexedContent(): void
    {
        foreach (['e2', null, ''] as $etag) {
            [$user, $workspace, $identity, $credential, $document] = $this->fixture();
            $before = $document->getProvenance()->getState();
            $browser = $this->createMock(SharePointBrowserInterface::class);
            $browser->method('itemWithinRoot')->willReturn(new SharePointItem(
                $document->getItemId(), 'Policy.pdf', false, 100, $etag, 'c1', null,
                'https://tenant.sharepoint.com/sites/team/Policy.pdf', 'root', 'application/pdf',
            ));
            [$service, $recorded] = $this->service($identity, $credential, $browser);
            self::assertFalse($service->verify($user, $workspace, $document));
            self::assertSame(SharePointAccessDecision::UNKNOWN, $recorded()->getDecision());
            self::assertSame($etag === 'e2' ? 'SOURCE_VERSION_CHANGED' : 'SOURCE_VERSION_UNCONFIRMED', $recorded()->getReasonCode());
            self::assertSame(\Rag\Domain\ValueObjects\RagDocumentStatus::READY, $document->getStatus());
            self::assertSame($before, $document->getProvenance()->getState());
        }
    }

    public function testDotenvTtlIsUsedWithoutAProcessVariable(): void
    {
        $key = 'SHAREPOINT_ACCESS_CACHE_TTL_SECONDS';
        $process = getenv($key);
        $existed = array_key_exists($key, $_ENV);
        $previous = $_ENV[$key] ?? null;
        try {
            putenv($key);
            $_ENV[$key] = '60';
            [$user, $workspace, $identity, $credential, $document] = $this->fixture();
            $decision = new SharePointDocumentUserAccessEntity($workspace, $document, $user, SharePointAccessDecision::ALLOW, 'GRAPH_READ_CONFIRMED');
            (new ReflectionProperty($decision, 'checkedAt'))->setValue($decision, new \DateTimeImmutable('-90 seconds'));
            $decisions = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
            $decisions->method('find')->willReturn($decision);
            $service = new SharePointEffectiveAccessService(
                $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class),
                $this->createMock(DelegatedCredentialRepositoryInterface::class), $decisions,
                $this->createMock(SharePointBrowserInterface::class), $this->createMock(EntityManagerInterface::class),
            );
            self::assertFalse($service->hasCurrentAllow($user, $workspace, $document));
            self::assertTrue($service->needsRefresh($user, $workspace, $document));
            putenv($key . '=300');
            self::assertTrue($service->hasCurrentAllow($user, $workspace, $document));
            self::assertFalse($service->needsRefresh($user, $workspace, $document));
        } finally {
            putenv($process === false ? $key : $key . '=' . $process);
            if ($existed) { $_ENV[$key] = $previous; } else { unset($_ENV[$key]); }
        }
    }

    /** @return array{SharePointEffectiveAccessService,\Closure():SharePointDocumentUserAccessEntity} */
    private function service(
        MicrosoftWorkspaceIdentityEntity $identity,
        ?DelegatedCredentialEntity $credential,
        SharePointBrowserInterface $browser,
    ): array {
        $identities = $this->createMock(MicrosoftWorkspaceIdentityRepositoryInterface::class);
        $identities->method('findForWorkspaceConnectionAndUser')->willReturn($identity);
        $credentials = $this->createMock(DelegatedCredentialRepositoryInterface::class);
        $credentials->method('findForWorkspaceIdentityAndApplication')->willReturn($credential);
        $decisions = $this->createMock(SharePointDocumentUserAccessRepositoryInterface::class);
        $decisions->method('find')->willReturn(null);
        $recorded = null;
        $decisions->method('add')->willReturnCallback(static function ($decision) use (&$recorded): void {
            $recorded = $decision;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        return [
            new SharePointEffectiveAccessService($identities, $credentials, $decisions, $browser, $em),
            static function () use (&$recorded): SharePointDocumentUserAccessEntity {
                self::assertInstanceOf(SharePointDocumentUserAccessEntity::class, $recorded);
                return $recorded;
            },
        ];
    }

    /** @return array{UserEntity,WorkspaceEntity,MicrosoftWorkspaceIdentityEntity,DelegatedCredentialEntity,RagRemoteDocumentEntity} */
    private function fixture(): array
    {
        $owner = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('Test'));
        $workspace = $owner->createWorkspace(new Name('Portia-Pilot'));
        $tenant = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $tenant->activate();
        $tenant->configureGraphApplications(
            new MicrosoftClientId('22222222-2222-4222-8222-222222222222'),
            new MicrosoftClientId('33333333-3333-4333-8333-333333333333'),
            new MicrosoftClientId('44444444-4444-4444-8444-444444444444'),
        );
        $identity = new MicrosoftWorkspaceIdentityEntity(
            $workspace, $tenant, $owner,
            new MicrosoftObjectId('55555555-5555-4555-8555-555555555555'), 'Owner',
        );
        $credential = new DelegatedCredentialEntity($workspace, $tenant, $identity, $tenant->getDelegatedClientId());
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity(
            $workspace, $tenant, 'tenant.sharepoint.com,site,web',
            'https://tenant.sharepoint.com/sites/team', $urls,
        );
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity(
            $site, 'drive-id', 'Documents',
            'https://tenant.sharepoint.com/sites/team/Documents', $urls,
        );
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $owner);
        $binding = new SharePointBindingEntity($folder, $site, $drive, 'root', '/');
        $unit = new FileUnitEntity(new FileEntity(
            new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey('sources/policy.pdf'),
            new Url(), new Size(100),
        ), new Id());
        $unit->setOwner($workspace, $owner);
        $provenance = new SharePointDocumentProvenanceEntity(
            $binding, $unit, $owner, 'item-id',
            'https://tenant.sharepoint.com/sites/team/Documents/Policy.pdf',
            'e1', 'c1', hash('sha256', 'content'), 100, 'application/pdf', null,
            $tenant->getTenantId()->value, 1,
        );
        $ragConnection = new RagWorkspaceConnectionEntity($workspace);
        $ragConnection->configure(true, ['context_api' => true, 'sharepoint_effective_access_v2' => true]);
        $ragConnection->markReady();
        $assistant = new RagAssistantBindingEntity(
            $ragConnection, 'avw-assistant-test', 'https://prod-test-data.ke.pinecone.io',
        );
        $assistant->markReady();
        $document = new RagRemoteDocumentEntity(
            $assistant, $provenance, 'provider-file', $tenant->getTenantId()->value,
            'site-id', 'drive-id', RagClassification::INTERNAL,
        );
        $document->markReady();

        return [$owner, $workspace, $identity, $credential, $document];
    }
}
