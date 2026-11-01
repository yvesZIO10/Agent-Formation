<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\{MissionMembership, MissionPrivacyGuard, MissionPrivacyReviews};
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;
use User\Infrastructure\Privacy\{PrivacyGovernance, PrivacySubjectHasher};
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

final class PrivacyReviewsTest extends TestCase
{
    private function fixture(): array
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema(); AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        foreach (['privacy_erasure_request', 'privacy_erasure_outbox', 'privacy_erasure_asset'] as $table) { $db->executeStatement("CREATE TABLE $table (id INT)"); }
        $db->executeStatement('CREATE TABLE privacy_legal_hold (subject_digest TEXT, is_active INT, expires_at TEXT)');
        [$user, $workspace] = Fixtures::userAndWorkspace();
        [$admin] = Fixtures::userAndWorkspace(); $admin->setRole(Role::ADMIN);
        $document = Fixtures::document($workspace, $user, 'Version à examiner');
        $document->addMeta('agent_privacy_review', ['required' => true]);
        $document->addMeta('agent_mission_id', 'mission');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($db);
        $replacement = Fixtures::document($workspace, $user, 'Version corrigée');
        $em->method('find')->willReturnCallback(fn ($class, $id) => (string) $id === (string) $replacement->getId() ? $replacement : $document);
        $store = new MissionStore($db);
        $hasher = new PrivacySubjectHasher('isolated-test-key');
        $guard = new MissionPrivacyGuard($db, new PrivacyGovernance($em), $hasher);
        $membership = new MissionMembership($em, $this->createMock(WorkspaceMembershipRepositoryInterface::class));
        $library = $this->createMock(LibraryItemAccessControl::class); $library->method('isGranted')->willReturn(true);
        $reviews = new MissionPrivacyReviews($store, $em, $guard, $membership, $library);
        return [$reviews, $store, $document, $workspace, $user, $admin, $db, $hasher, $replacement];
    }
    public function testKeepIsVersionBoundAndDoesNotShareAndReplayRequiresAdmin(): void
    {
        [$reviews, $store, $doc, $ws, $owner, $admin] = $this->fixture();
        $opinion = $reviews->opinion($ws, $owner, ['document_id' => (string) $doc->getId(), 'fingerprint' => $doc->missionShareFingerprint(), 'decision' => 'keep', 'reason' => 'Document examiné'], 'opinion-1');
        $input = ['review_id' => $opinion['id'], 'approve' => true, 'reason' => 'Examen plateforme'];
        $decision = $reviews->decide($admin, $input, 'decision-1');
        self::assertSame($decision['id'], $reviews->decide($admin, $input, 'decision-1')['id']);
        self::assertFalse($doc->hasMeta('agent_privacy_review'));
        self::assertFalse($doc->hasMeta('agent_share_validation'));
        self::assertSame(\Ai\Domain\ValueObjects\Visibility::PRIVATE, $doc->getVisibility());
        $doc->setContent(new \Ai\Domain\ValueObjects\Content('Nouvelle version'));
        self::assertTrue($doc->hasMeta('agent_privacy_review'));
        self::assertNotEmpty($doc->getMeta('agent_privacy_review')['subject_digests']);
        $this->expectExceptionMessage('platform_administrator_required');
        $reviews->decide($owner, $input, 'decision-1');
    }
    public function testEditedVersionCannotReceiveAnOldApproval(): void
    {
        [$reviews, , $doc, $ws, $owner, $admin] = $this->fixture();
        $opinion = $reviews->opinion($ws, $owner, ['document_id' => (string) $doc->getId(), 'fingerprint' => $doc->missionShareFingerprint(), 'decision' => 'delete', 'reason' => 'Retirer'], 'opinion-1');
        $doc->setTitle(new \Ai\Domain\ValueObjects\Title('Version modifiée'));
        $this->expectExceptionMessage('privacy_review_stale');
        $reviews->decide($admin, ['review_id' => $opinion['id'], 'approve' => true, 'reason' => 'Accord'], 'decision-1');
    }
    public function testReplacementNeverKeepsTheOriginalPrivateDownloadReference(): void
    {
        [$reviews, $store, $doc, $ws, $owner, $admin, , , $replacement] = $this->fixture();
        $artifact = $store->create('artifact', (string) $ws->getId(), (string) $owner->getId(), 'artifact', ['document_id' => (string) $doc->getId(), 'url' => '/old-private-file', 'file_id' => 'old-file', 'object_key' => 'old-private-path'], 'mission', 'done');
        $opinion = $reviews->opinion($ws, $owner, ['document_id' => (string) $doc->getId(), 'fingerprint' => $doc->missionShareFingerprint(), 'decision' => 'replace', 'reason' => 'Texte corrigé examiné',
            'replacement_id' => (string) $replacement->getId(), 'replacement_fingerprint' => $replacement->missionShareFingerprint()], 'opinion-replace');
        $reviews->decide($admin, ['review_id' => $opinion['id'], 'approve' => true, 'reason' => 'Version corrigée validée'], 'decision-replace');
        $saved = $store->get($artifact['id']);
        self::assertSame((string) $replacement->getId(), $saved['payload']['document_id']);
        self::assertArrayNotHasKey('url', $saved['payload']); self::assertArrayNotHasKey('file_id', $saved['payload']); self::assertArrayNotHasKey('object_key', $saved['payload']);
        self::assertFalse($saved['payload']['validated_share']);
        self::assertSame(\Ai\Domain\ValueObjects\Visibility::PRIVATE, $replacement->getVisibility());
        self::assertCount(1, $store->list('privacy_document_delete', (string) $ws->getId()));
    }
    public function testLegalHoldPreventsDeletionAndLeavesOpinionPending(): void
    {
        [$reviews, $store, $doc, $ws, $owner, $admin, $db, $hasher] = $this->fixture();
        $opinion = $reviews->opinion($ws, $owner, ['document_id' => (string) $doc->getId(), 'fingerprint' => $doc->missionShareFingerprint(), 'decision' => 'delete', 'reason' => 'Retirer'], 'opinion-1');
        $db->insert('privacy_legal_hold', ['subject_digest' => $hasher->forUser($owner), 'is_active' => 1]);
        try { $reviews->decide($admin, ['review_id' => $opinion['id'], 'approve' => true, 'reason' => 'Accord'], 'decision-1'); self::fail('Hold must block'); }
        catch (\AgentWork\Domain\MissionException $e) { self::assertSame('privacy_legal_hold', $e->reason); }
        self::assertSame('awaiting_platform', $store->get($opinion['id'])['status']);
        self::assertSame([], $store->list('privacy_document_delete', (string) $ws->getId()));
        $db->executeStatement('UPDATE privacy_legal_hold SET is_active = 0');
        $reviews->decide($admin, ['review_id' => $opinion['id'], 'approve' => true, 'reason' => 'Accord'], 'decision-1');
        self::assertCount(1, $store->list('privacy_document_delete', (string) $ws->getId()));
    }
}
