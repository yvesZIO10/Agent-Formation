<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use Avatawork\AxBrain\KnowledgeGuidance;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

require_once dirname(__DIR__, 3) . '/packages/avatawork/ax-brain/src/KnowledgeGuidance.php';

final class AxBrainKnowledgeGuidanceTest extends TestCase
{
    private function instruction(array $status): ?string
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $message = Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, 'Que dit la checklist design ?');

        return (new KnowledgeGuidance(static fn(): array => $status + ['workspace_name' => 'Recette']))
            ->instructionsFor($message);
    }

    public function testMemberWithoutMicrosoftLinkIsSentToTheAxBrainPanelNotToConnectedTools(): void
    {
        $instruction = $this->instruction(['status' => 'action_required', 'reason' => 'MICROSOFT_LINK_REQUIRED', 'action' => 'link_microsoft']);

        self::assertNotNull($instruction);
        // A button that exists where the member is, not an owner-only card.
        self::assertStringContainsString('Link my Microsoft account', $instruction);
        self::assertStringContainsString('above the message box', $instruction);
        self::assertStringContainsString('/app/sources)', $instruction);
        self::assertStringContainsString('Never send them to « Outils connectés »', $instruction);
    }

    public function testReadyKnowledgeAndForbiddenWorkspacesAddNothing(): void
    {
        self::assertNull($this->instruction(['status' => 'ready', 'reason' => 'KNOWLEDGE_READY']));
        self::assertNull($this->instruction(['status' => 'forbidden', 'reason' => 'WORKSPACE_ACCESS_FORBIDDEN']));
        self::assertNull($this->instruction(['status' => 'disabled', 'reason' => 'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE']));
    }

    public function testOwnerSideBlockersPointToTheOwner(): void
    {
        $instruction = $this->instruction(['status' => 'action_required', 'reason' => 'KNOWLEDGE_SOURCE_ACCESS_REQUIRED', 'action' => 'contact_owner']);

        self::assertStringContainsString('ask the workspace owner', (string) $instruction);
        self::assertStringContainsString('KNOWLEDGE_SOURCE_ACCESS_REQUIRED', (string) $instruction);
    }

    public function testAReadyWorkspaceNamesTheReadableDocumentsAQuestionMatches(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $ask = static fn (string $text): ?string => (new KnowledgeGuidance(
            static fn (): array => ['status' => 'ready', 'reason' => 'KNOWLEDGE_READY'],
            // Only what this person may open is ever handed over.
            static fn (): array => ['1. Procédure_Activation influenceurs_Reco à faire_0125.pdf', 'Fiche d’émargement.docx'],
        ))->instructionsFor(Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, $text));

        $hint = $ask('Pour une activation influenceurs, sur quoi s’appuyer pour choisir selon le budget ?');

        self::assertStringContainsString('Procédure_Activation influenceurs', (string) $hint);
        self::assertStringNotContainsString('émargement', (string) $hint);
        // No matching title: no document named, only the general-practice rule.
        $other = (string) $ask('Écris-moi un poème sur la mer.');
        self::assertStringNotContainsString('Procédure', $other);
        self::assertStringContainsString('general practice', $other);
    }

    public function testAvailabilityFailureStaysSilentAndNoToolIsOffered(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $message = Fixtures::userMessage(Fixtures::conversation($workspace, $user), $user, 'Bonjour');
        $guidance = new KnowledgeGuidance(static function (): array {
            throw new \RuntimeException('graph down');
        });

        self::assertNull($guidance->instructionsFor($message));
        self::assertSame([], iterator_to_array($guidance->getToolsForMessage($message)));
    }
}
