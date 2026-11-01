<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Generator;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The inline AI of the editors (documents, client presentations): the model,
 * the prompt, the billed completion, streamed as server-sent events.
 *
 * The class declares $factory, $streamer, $em, $events, $modelAccess, $billing
 * and $negativeBalance.
 */
trait InlineAiGeneration
{
    /**
     * @param Generator<int,Chunk> $generator
     */
    private function eventStream(Generator $generator): ResponseInterface
    {
        return (new Response())
            ->withHeader('Content-Type', 'text/event-stream')
            ->withHeader('Cache-Control', 'no-cache')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader('X-Accel-Buffering', 'no')
            ->withBody(new CallbackStream($this->callback(...), $generator));
    }

    private function resolveModel(string $preferred, WorkspaceEntity $workspace): Model
    {
        $preferred = trim($preferred);

        if (
            $preferred !== ''
            && $this->modelAccess->isAccessible($workspace, $preferred, 'llm')
        ) {
            return new Model($preferred);
        }

        $models = $this->modelAccess->getAccessibleKeys($workspace, 'llm');
        foreach ($models as $model) {
            if (is_string($model) && trim($model) !== '') {
                return new Model(trim($model));
            }
        }

        return new Model('openrouter/openai/gpt-6-luna');
    }

    /**
     * The balance is checked before the stream opens: an empty one is then a
     * plain refusal the editor shows, not an error event it would print raw.
     *
     * @return Generator<int,Chunk>
     */
    private function generate(Model $model, array $context, WorkspaceEntity $workspace): Generator
    {
        $this->billing?->assertCanConsume($workspace, $model);

        return $this->completion($model, $context, $workspace);
    }

    /**
     * @return Generator<int,Chunk>
     */
    private function completion(Model $model, array $context, WorkspaceEntity $workspace): Generator
    {
        $prompt = $this->buildPrompt($context);
        $service = $this->factory->create(CompletionServiceInterface::class, $model);

        $generator = $service->generateCompletion($model, [
            'prompt' => $prompt,
            'temperature' => 0.4,
            'reasoning' => false,
        ]);

        $cost = yield from $generator;

        if ($cost instanceof CreditCount) {
            // Sous le verrou de l'espace : deux débits simultanés ne s'écrasent plus (C2-31).
            (new \Billing\Domain\Services\WorkspaceCreditLedger($this->em))->apply(
                $workspace,
                fn () => $workspace->deductCredit($cost, $this->negativeBalance),
            );
            $this->events->dispatch(new CreditUsageEvent($workspace, $cost));
            $this->em->flush();
        }
    }

    /**
     * @param Generator<int,Chunk> $generator
     */
    private function callback(Generator $generator): void
    {
        $this->streamer->stream($generator);
    }

    private function buildPrompt(array $context): string
    {
        $action = (string) $context['action'];
        $selection = trim((string) $context['selection']);
        $block = trim((string) $context['block']);
        $target = $selection !== '' ? $selection : $block;
        $task = $this->taskForAction($action);
        // A document's instructions (e13), followed before the rest; not the Presenter's.
        $guidance = trim((string) ($context['guidance'] ?? ''));

        return trim(($guidance !== '' ? "Instructions to follow in this document:\n" . $guidance . "\n\n" : '') . sprintf(
            "You are Avatawork's inline document editor. Your response is inserted directly into the document.\n\nOutput contract:\n- Return only the final Markdown text.\n- Do not add labels, prefixes, titles, explanations, quotes, or code fences.\n- Never start with words like \"Content:\", \"Contenu :\", \"Result:\", \"Resultat :\", \"Texte :\", or \"Voici\".\n- Keep the same language as the target text unless the instruction explicitly asks for translation.\n- Preserve the meaning and formatting style unless the action requires a change.\n\nAction: %s\nTask: %s\nCustom instruction: %s\nDocument title: %s\n\nTarget text to edit:\n<<<TARGET\n%s\nTARGET>>>\n\nCurrent block Markdown:\n<<<BLOCK\n%s\nBLOCK>>>\n\nDocument Markdown context, for reference only:\n<<<DOCUMENT\n%s\nDOCUMENT>>>",
            $action,
            $task,
            $context['instruction'],
            $context['title'],
            $target,
            $block,
            $context['document']
        ));
    }

    private function taskForAction(string $action): string
    {
        return match ($action) {
            'improve' => 'Improve the target text for clarity, flow, and style without changing its meaning.',
            'longer' => 'Expand the target text with useful detail while keeping it coherent.',
            'shorter' => 'Make the target text shorter and sharper while preserving the core meaning.',
            'fix' => 'Fix spelling, grammar, punctuation, and awkward phrasing only.',
            'simplify' => 'Simplify the target text so it is easier to understand.',
            'translate' => 'Translate the target text according to the custom instruction. If no target language is provided, translate it to French.',
            'continue' => 'Continue writing after the target text. Do not repeat the target text.',
            default =>'Follow the custom instruction for the target text.',
        };
    }
}
