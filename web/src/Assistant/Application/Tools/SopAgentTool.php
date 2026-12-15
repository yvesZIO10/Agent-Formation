<?php

declare(strict_types=1);

namespace Assistant\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Assistant\Application\SopStudio;
use RuntimeException;

/**
 * Surface-agnostic `AgentToolInterface` wrapper for native SOP Studio tools
 * (`update_sop_meta`, `upsert_sop_section`, `append_sop_step`, `insert_visual_diagram`,
 * `replace_sop_document`, `insert_sop_visual`, `search_company_knowledge`).
 *
 * Registered into `CapabilityRegistry` so `AgentRuntime` executes SOP tools with
 * full streaming, audit logging, and optimistic revision locking alongside all
 * cross-module platform tools (`capture_product_visual`, `memory`, `find_tutorials`, etc.).
 */
final class SopAgentTool implements AgentToolInterface
{
    /** @param array<string,mixed> $schemaDefinition */
    public function __construct(
        private SopStudio $studio,
        private array $schemaDefinition,
    ) {
    }

    public function name(): string
    {
        return (string) ($this->schemaDefinition['name'] ?? '');
    }

    public function definition(): array
    {
        return $this->schemaDefinition;
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Authentification requise pour modifier un SOP.');
        }
        $itemId = is_string($input['sop_id'] ?? null) && trim($input['sop_id']) !== ''
            ? trim($input['sop_id'])
            : ($context->subjectId ?? '');
        if ($itemId === '') {
            throw new RuntimeException('Aucun identifiant de document SOP dans le contexte courant.');
        }

        $exec = $this->studio->executeTool($context->workspace, $context->user, $itemId, $this->name(), $input);

        return [
            'ok' => $exec['ok'],
            'summary' => $exec['summary'],
            'changed_sections' => $exec['changed_sections'],
            'result' => $exec['result'],
        ];
    }
}
