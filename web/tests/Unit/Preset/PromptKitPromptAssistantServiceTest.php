<?php

declare(strict_types=1);

namespace Tests\Unit\Preset;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\Services\WorkspaceCreditLedger;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Preset\Application\Services\PromptKitPromptAssistantService;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Tests\Support\Fixtures;

final class PromptKitPromptAssistantServiceTest extends TestCase
{
    public function testDraftGenerationAcceptsCurrentAndLegacyCompletionParts(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion
            ->expects(self::once())
            ->method('generateCompletion')
            ->willReturnCallback(fn (): \Generator => $this->completionStream());

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory
            ->expects(self::once())
            ->method('create')
            ->with(CompletionServiceInterface::class)
            ->willReturn($completion);

        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess
            ->expects(self::once())
            ->method('getAccessibleKeys')
            ->with($workspace, 'llm')
            ->willReturn(['test-promptkit-model']);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(
                static fn (object $event): bool => $event instanceof CreditUsageEvent
                    && $event->workspace === $workspace
                    && (float) $event->count->value === 2.0
            ));

        // A workspace never written to a database: the ledger applies the
        // debit directly, there is no row to lock (C2-31).
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('contains')->willReturn(false);
        $service = new PromptKitPromptAssistantService(
            $factory,
            $modelAccess,
            $dispatcher,
            ledger: new WorkspaceCreditLedger($entityManager),
        );

        $draft = $service->generateDraftFromIdea(
            $workspace,
            $user,
            'Créer une publication LinkedIn.'
        );

        self::assertSame('Publication LinkedIn', $draft['title']);
        self::assertSame('Génère une publication réutilisable.', $draft['description']);
        self::assertSame(
            'Rédige une publication sur { topic | label:Sujet }.',
            $draft['prompt']
        );
        self::assertSame(998.0, (float) $workspace->getCreditCount()->value);
    }

    public function testTheOutputTemplateVariablesAreImposedOnTheDraft(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $instruction = '';

        $completion = $this->createMock(CompletionServiceInterface::class);
        $completion
            ->method('generateCompletion')
            ->willReturnCallback(function ($model, array $params) use (&$instruction): \Generator {
                $instruction = $params['prompt'];
                return $this->completionStream();
            });

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($completion);

        $modelAccess = $this->createMock(WorkspaceModelAccessService::class);
        $modelAccess->method('getAccessibleKeys')->willReturn(['test-promptkit-model']);

        $service = new PromptKitPromptAssistantService(
            $factory,
            $modelAccess,
            $this->createMock(EventDispatcherInterface::class)
        );

        $service->generateDraftFromIdea($workspace, $user, 'Un contrat de prestation.', [
            'template_variables' => [
                (object) ['name' => 'client_name', 'columns' => null],
                ['name' => 'line_items', 'columns' => ['description', 'amount']],
                ['name' => 'document_title'],
                ['name' => 'not a name'],
            ],
        ]);

        self::assertStringContainsString('Output template variables:', $instruction);
        self::assertStringContainsString("- client_name\n", $instruction);
        self::assertStringContainsString('- line_items (table with columns: description, amount)', $instruction);

        // Filled by every export on its own, and never a name at all.
        self::assertStringNotContainsString('- document_title', $instruction);
        self::assertStringNotContainsString('not a name', $instruction);
    }

    /**
     * @return \Generator<int,TextDeltaPart|Chunk,null,CreditCount>
     */
    private function completionStream(): \Generator
    {
        yield new TextDeltaPart(
            '<TITLE>Publication LinkedIn</TITLE>'
            . '<DESCRIPTION>Génère une publication réutilisable.</DESCRIPTION>'
        );
        yield new Chunk(new Token(
            '<PROMPT>Rédige une publication sur { topic | label:Sujet }.</PROMPT>'
        ));

        return new CreditCount(2);
    }
}
