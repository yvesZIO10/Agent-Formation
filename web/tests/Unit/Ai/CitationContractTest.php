<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\Tools\GenerateImage;
use Ai\Infrastructure\Services\Tools\ToolCollection;
use Ai\Infrastructure\Services\Tools\ToolInterface;
use Ai\Infrastructure\Services\Tools\WebRead;
use Ai\Infrastructure\Services\Tools\WebSearch;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Tests\Support\Fixtures;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The model must be told how to cite, not merely that it should.
 *
 * The only guidance used to be « cite the returned sources », with no format.
 * Models complied in the most literal way: they wrote the source's *name*.
 *
 *     [^1]: Technology.org (18 juillet 2026) - Bilan critique des deploiements
 *
 * The answer therefore ended with a list of plain sentences and the reader had
 * nothing to click — the chat had no links at all. The URLs were sitting in the
 * tool results the whole time; nothing ever asked the model for them.
 */
class CitationContractTest extends TestCase
{
    public function testItIsStatedWhenAToolCanReturnUrls(): void
    {
        $instructions = $this->instructionsFor([
            WebSearch::LOOKUP_KEY => $this->tool(),
        ]);

        $this->assertStringContainsString('CITING SOURCES', $instructions);
    }

    public function testItPointsTheModelAtTheToolsOwnCitationIds(): void
    {
        $instructions = $this->instructionsFor([
            WebSearch::LOOKUP_KEY => $this->tool(),
        ]);

        // The interface renders the source list from the tool results, so the
        // model attributes by id and never types a URL.
        $this->assertStringContainsString('[S1]', $instructions);
        $this->assertStringContainsString('Do not write a bibliography', $instructions);
    }

    public function testItForbidsInventedAttribution(): void
    {
        $instructions = $this->instructionsFor([
            WebRead::LOOKUP_KEY => $this->tool(),
        ]);

        // An invented id points at nothing; a fabricated list of titles is the
        // shape that made the chat look like it had sources when it had none.
        $this->assertStringContainsString('only ids that appeared in a tool result', $instructions);
        $this->assertStringContainsString('rather than inventing', $instructions);
    }

    public function testItIsStatedOnceEvenWithSeveralUrlTools(): void
    {
        $instructions = $this->instructionsFor([
            WebSearch::LOOKUP_KEY => $this->tool(),
            WebRead::LOOKUP_KEY => $this->tool(),
        ]);

        $this->assertSame(
            1,
            substr_count($instructions, 'CITING SOURCES'),
            'Repeating the contract per tool would waste the prompt and let the '
                . 'copies drift apart.'
        );
    }

    public function testItIsSilentWhenNothingCanReturnAUrl(): void
    {
        $instructions = $this->instructionsFor([
            GenerateImage::LOOKUP_KEY => $this->tool(),
        ]);

        $this->assertStringNotContainsString('CITING SOURCES', $instructions);
    }

    /**
     * @param array<string,ToolInterface> $tools
     */
    private function instructionsFor(array $tools): string
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $this->attachSubscription($workspace);

        $conversation = Fixtures::conversation($workspace, $user);
        $message = MessageEntity::userMessage(
            $conversation,
            new Content('Hello'),
            $user,
            new Model('test-chat-model'),
            new CreditCount(0)
        );

        $collection = new ToolCollection($this->createMock(ContainerInterface::class));

        foreach ($tools as $key => $tool) {
            $collection->add($key, $tool);
        }

        return implode(
            "\n\n",
            $collection->getSystemInstructionsForMessage($message)
        );
    }

    private function tool(): ToolInterface
    {
        $tool = $this->createMock(ToolInterface::class);
        $tool->method('isEnabled')->willReturn(true);
        $tool->method('getSystemInstructions')->willReturn(null);
        $tool->method('getDescription')->willReturn('');
        $tool->method('getDefinitions')->willReturn([]);

        return $tool;
    }

    private function attachSubscription(WorkspaceEntity $workspace): void
    {
        $config = new PlanConfig([
            'tools' => [
                'web_search' => true,
                'web_read' => true,
                'generate_image' => true,
            ],
        ]);

        $plan = $this->createMock(PlanSnapshotEntity::class);
        $plan->method('getConfig')->willReturn($config);

        $subscription = $this->createMock(SubscriptionEntity::class);
        $subscription->method('getPlan')->willReturn($plan);

        $property = new ReflectionProperty($workspace, 'subscription');
        $property->setAccessible(true);
        $property->setValue($workspace, $subscription);
    }
}
