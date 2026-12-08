<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\CopilotResolver;
use Assistant\Domain\Entities\CopilotStepSignatureEntity;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use Shared\Domain\PiiRedactor;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 16, PR 16.1: Integration tests for `CopilotResolver` (`POST /api/copilot/resolve`),
 * `copilot_step_signature`, C6 per-step friction metrics, unanswered gap capture & conversion,
 * strict plan gating (Standard 403, Pro web-only, Enterprise web + desktop), and multi-tenant isolation.
 */
final class CopilotResolverTest extends HttpTestCase
{
    private Company $stdCompany;
    private Company $proCompany;
    private Company $entCompany;
    private Company $otherEntCompany;

    protected function setUp(): void
    {
        parent::setUp();
        $this->stdCompany = $this->company('cop-std-co');
        $this->proCompany = $this->company('cop-pro-co');
        $this->entCompany = $this->company('cop-ent-co');
        $this->otherEntCompany = $this->company('cop-other-co');

        $this->subscribePlan($this->stdCompany->workspace, PlanEntitlements::TIER_STANDARD);
        $this->subscribePlan($this->proCompany->workspace, PlanEntitlements::TIER_PRO);
        $this->subscribePlan($this->entCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
        $this->subscribePlan($this->otherEntCompany->workspace, PlanEntitlements::TIER_ENTERPRISE);
    }

    public function testPlanGatingDeterministicStepMatchingC6StatsAndGapWorkflow(): void
    {
        // 1. Standard tier is refused (403 feature_not_included)
        $stdRes = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->stdCompany->learner,
            ['channel' => 'web', 'url' => 'https://erp.acme.com/invoices/12345/edit'],
            ['X-Workspace-Id' => $this->stdCompany->id()],
        );
        self::assertSame(403, $stdRes->getStatusCode());
        self::assertSame('no-store, private', $stdRes->getHeaderLine('Cache-Control'));
        $stdBody = json_decode((string) $stdRes->getBody(), true);
        self::assertSame('feature_not_included', $stdBody['code'] ?? null);

        // 2. Pro tier: desktop channel is refused (Enterprise only), web channel is allowed
        $proDesktop = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->proCompany->learner,
            ['channel' => 'desktop', 'process_name' => 'EXCEL.EXE', 'window_title' => 'Budget.xlsx'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(403, $proDesktop->getStatusCode());

        // 3. Seed web step signature in proCompany (with provider name to verify ProviderNames::hide)
        // and another signature in otherEntCompany to verify strict cross-tenant isolation
        $proWs = $this->em()->find(WorkspaceEntity::class, $this->proCompany->workspace->getId());
        $otherWs = $this->em()->find(WorkspaceEntity::class, $this->otherEntCompany->workspace->getId());
        self::assertNotNull($proWs);
        self::assertNotNull($otherWs);

        $proSig = new CopilotStepSignatureEntity(
            $proWs,
            1,
            'Valider la facture client OpenAI',
            'Cliquez sur le bouton Valider en haut à droite après vérification de la TVA.',
            CopilotStepSignatureEntity::CHANNEL_WEB,
            'erp.acme.com',
            '/invoices/:id/edit',
            null,
            null,
            'button[data-action="validate-invoice"]',
        );
        $otherSig = new CopilotStepSignatureEntity(
            $otherWs,
            1,
            'Confidentiel Autre Entreprise',
            'Instruction confidentielle autre locataire.',
            CopilotStepSignatureEntity::CHANNEL_WEB,
            'erp.acme.com',
            '/invoices/:id/edit',
            null,
            null,
            'button.secret',
        );
        $this->em()->persist($proSig);
        $this->em()->persist($otherSig);
        $this->em()->flush();

        // 4. Live web resolve with raw numeric ID + query string (no screenshot required) matches normalized `/invoices/:id/edit`
        $resolve = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->proCompany->learner,
            [
                'channel' => 'web',
                'url' => 'https://erp.acme.com/invoices/98421/edit?token=secret_should_be_stripped',
                'stuck' => true,
            ],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(200, $resolve->getStatusCode());
        self::assertSame('no-store, private', $resolve->getHeaderLine('Cache-Control'));
        $resolveData = json_decode((string) $resolve->getBody(), true)['data'] ?? [];
        self::assertTrue($resolveData['resolved'] ?? false);
        self::assertSame('step_signature', $resolveData['source'] ?? null);
        self::assertCount(1, $resolveData['steps'] ?? []);
        self::assertStringNotContainsString('OpenAI', (string) ($resolveData['steps'][0]['step_label'] ?? ''));
        self::assertSame('button[data-action="validate-invoice"]', $resolveData['steps'][0]['dom_selector'] ?? null);

        // 5. Cross-tenant feedback on otherCompany's signature is refused (404)
        $crossFb = $this->request(
            'POST',
            '/api/copilot/feedback',
            $this->proCompany->learner,
            ['signature_id' => (string) $otherSig->getId()->getValue(), 'stuck' => true],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(404, $crossFb->getStatusCode());

        // 6. Unanswered query is captured in `copilot_unanswered_gap` and deduplicated on repeat
        $unanswered1 = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->proCompany->learner,
            ['channel' => 'web', 'url' => 'https://erp.acme.com/custom-export', 'query' => 'Comment exporter le grand livre FEC ?'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(200, $unanswered1->getStatusCode());
        $u1Data = json_decode((string) $unanswered1->getBody(), true)['data'] ?? [];
        self::assertFalse($u1Data['resolved'] ?? true);
        self::assertSame('unanswered', $u1Data['source'] ?? null);
        $gapId = (string) ($u1Data['gap_id'] ?? '');
        self::assertNotEmpty($gapId);

        $unanswered2 = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->proCompany->learner,
            ['channel' => 'web', 'url' => 'https://erp.acme.com/custom-export', 'query' => 'Comment exporter le grand livre FEC ?'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(200, $unanswered2->getStatusCode());

        // 7. Learner is strictly forbidden from /copilot/insights (403); Creator sees C6 stats + deduplicated gap (occurrences = 2)
        $learnerInsights = $this->request('GET', "/api/workspaces/{$this->proCompany->id()}/copilot/insights", $this->proCompany->learner);
        self::assertSame(403, $learnerInsights->getStatusCode());

        $creatorInsights = $this->request('GET', "/api/workspaces/{$this->proCompany->id()}/copilot/insights", $this->proCompany->creator);
        self::assertSame(200, $creatorInsights->getStatusCode());
        $ins = json_decode((string) $creatorInsights->getBody(), true)['data'] ?? [];
        self::assertTrue($ins['entitled_web'] ?? false);
        self::assertFalse($ins['entitled_desktop'] ?? true);
        self::assertSame(1, $ins['kpis']['total_hits'] ?? null);
        self::assertSame(1, $ins['kpis']['total_frictions'] ?? null);
        self::assertSame(1, $ins['kpis']['open_gaps_count'] ?? null);
        self::assertSame(2, $ins['unanswered_gaps'][0]['occurrences'] ?? null);

        // 8. Creator converts unanswered gap into a TrainingRequestStatus::DRAFT tutorial request (and double-conversion is refused 409)
        $convert = $this->request(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/copilot/gaps/{$gapId}/convert-draft",
            $this->proCompany->creator,
        );
        self::assertSame(201, $convert->getStatusCode());
        $convData = json_decode((string) $convert->getBody(), true)['data'] ?? [];
        self::assertSame('draft', $convData['status'] ?? null);
        self::assertNotEmpty($convData['training_request_id'] ?? null);

        $convertAgain = $this->request(
            'POST',
            "/api/workspaces/{$this->proCompany->id()}/copilot/gaps/{$gapId}/convert-draft",
            $this->proCompany->creator,
        );
        self::assertSame(409, $convertAgain->getStatusCode());

        // 9. POST /api/copilot/feedback is plan-gated (403 on Standard tier)
        $stdFeedback = $this->request(
            'POST',
            '/api/copilot/feedback',
            $this->stdCompany->learner,
            ['signature_id' => (string) $proSig->getId()->getValue(), 'stuck' => true],
            ['X-Workspace-Id' => $this->stdCompany->id()],
        );
        self::assertSame(403, $stdFeedback->getStatusCode());

        // 10. Auto-indexing a guide via CopilotResolver::indexFromGuide() is idempotent and immediately resolvable
        $resolver = $this->service(CopilotResolver::class);
        $reqId = Uuid::uuid7()->toString();
        $guide = [
            'url' => 'https://crm.acme.com/deals/44812/pipeline?utm=1',
            'steps' => [
                [
                    'step_index' => 0,
                    'label' => 'Cliquer sur Clôturer affaire pour awa@corp.ci',
                    'selector' => 'button[data-test="close-deal"]',
                    'url' => 'https://crm.acme.com/deals/44812/pipeline?token=secret',
                ],
            ],
        ];
        self::assertSame(1, $resolver->indexFromGuide($proWs, $guide, $reqId));
        self::assertSame(1, $resolver->indexFromGuide($proWs, $guide, $reqId)); // idempotent re-index

        $indexedResolve = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->proCompany->learner,
            ['channel' => 'web', 'url' => 'https://crm.acme.com/deals/99999/pipeline'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(200, $indexedResolve->getStatusCode());
        $idxData = json_decode((string) $indexedResolve->getBody(), true)['data'] ?? [];
        self::assertTrue($idxData['resolved'] ?? false);
        self::assertCount(1, $idxData['steps'] ?? []);
        self::assertStringNotContainsString('awa@corp.ci', (string) ($idxData['steps'][0]['step_label'] ?? ''));
        self::assertStringContainsString(PiiRedactor::MASK, (string) ($idxData['steps'][0]['step_label'] ?? ''));

        // 11. Private KB items (learner_visible = 0) are NEVER leaked to learners via /api/copilot/resolve
        $privItemId = Uuid::uuid7()->getBytes();
        $privChunkId = Uuid::uuid7()->getBytes();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection()->executeStatement(
            "INSERT INTO kb_item (id, workspace_id, kind, title, active, learner_visible, published_version, rag_status, chunk_count, pinned, created_at, updated_at) VALUES (?, ?, 'text', 'Grille Salaires Direction Confidentielle', 1, 0, 1, 'ready', 1, 0, ?, ?)",
            [$privItemId, $proWs->getId()->getValue()->getBytes(), $now, $now],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
        );
        $body = 'Salaire confidentiel ZXQ-9918 direction générale.';
        $this->connection()->executeStatement(
            'INSERT INTO kb_chunk (id, workspace_id, item_id, position, label, body, hash, indexed, created_at) VALUES (?, ?, ?, 0, ?, ?, ?, 1, ?)',
            [$privChunkId, $proWs->getId()->getValue()->getBytes(), $privItemId, 'Grille Salaires', $body, hash('sha256', $body), $now],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );

        $privResolve = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->proCompany->learner,
            ['channel' => 'web', 'url' => 'https://hr.acme.com/unknown', 'query' => 'Salaire confidentiel ZXQ-9918 pour jean@corp.ci'],
            ['X-Workspace-Id' => $this->proCompany->id()],
        );
        self::assertSame(200, $privResolve->getStatusCode());
        $privData = json_decode((string) $privResolve->getBody(), true)['data'] ?? [];
        self::assertFalse($privData['resolved'] ?? true, 'learner_visible=0 KB items must NEVER be returned to learners');

        // Verify PII in the recorded unanswered gap was redacted
        $privGapId = (string) ($privData['gap_id'] ?? '');
        self::assertNotSame('', $privGapId);
        $storedGap = (string) $this->connection()->fetchOne(
            'SELECT query_text FROM copilot_unanswered_gap WHERE id = ?',
            [Uuid::fromString($privGapId)->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertStringNotContainsString('jean@corp.ci', $storedGap);
        self::assertStringContainsString(PiiRedactor::MASK, $storedGap);

        // 12. Enterprise desktop channel works cleanly
        $entDesktop = $this->request(
            'POST',
            '/api/copilot/resolve',
            $this->entCompany->learner,
            ['channel' => 'desktop', 'process_name' => 'EXCEL.EXE', 'window_title' => 'Clôture mensuelle'],
            ['X-Workspace-Id' => $this->entCompany->id()],
        );
        self::assertSame(200, $entDesktop->getStatusCode());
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
            'UPDATE plan_snapshot SET tier = ?, creator_credits = 500 WHERE id = ?',
            [$tier, $snapshot->getId()->getValue()->getBytes()],
            [ParameterType::STRING, ParameterType::BINARY],
        );
        $this->em()->refresh($snapshot);
    }
}
