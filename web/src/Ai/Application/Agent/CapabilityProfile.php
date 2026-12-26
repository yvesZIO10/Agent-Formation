<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

use Ai\Application\LlmGateway;

/**
 * Server-enforced capability profile per AI surface.
 * Controls which tools a surface may see/invoke, max tool rounds and model role.
 * The chat of the creators has a loop of its own (ConversationTurns).
 * Never bypassable by prompts or model outputs.
 */
final readonly class CapabilityProfile
{
    /**
     * @param ?list<string> $allowedTools Null means all registered tools.
     * @param list<string> $extraConfirmedTools
     */
    public function __construct(
        public string $name,
        public string $modelRole = LlmGateway::ROLE_PRIMARY,
        public int $maxRounds = 12,
        public ?array $allowedTools = null,
        public array $extraConfirmedTools = [],
    ) {
    }

    public static function sopStudio(): self
    {
        return new self(
            name: 'sop_studio',
            modelRole: LlmGateway::ROLE_PRIMARY,
            maxRounds: 12,
            allowedTools: [
                // Native SOP editing tools
                'update_sop_meta',
                'upsert_sop_section',
                'append_sop_step',
                'replace_sop_document',
                'insert_sop_visual',
                'insert_visual_diagram',
                'edit_slides',
                'search_company_knowledge',
                // Cross-module composable superpowers
                'memory',
                'search_knowledge_base',
                'use_knowledge_asset',
                'capture_product_visual',
                'find_tutorials',
                'create_training_request',
                'build_course',
                'write_quiz',
                'draft_webinar',
                'update_progress',
            ],
            extraConfirmedTools: [
                'create_training_request',
                'draft_webinar',
            ],
        );
    }

    public static function learnerSafe(bool $complex = false): self
    {
        return new self(
            name: 'learner_safe',
            modelRole: $complex ? LlmGateway::ROLE_COMPLEX : LlmGateway::ROLE_FAST,
            maxRounds: 6,
            allowedTools: [
                'learner_search_knowledge',
                'learner_read_section',
                'learner_check_progress',
                'learner_find_onboarding_agent',
                'learner_record_gap',
            ],
        );
    }

    /**
     * Lot 15, PR 15.1 (Critère 14): External MCP server capability profile.
     * Strictly limited to verified read-only workspace tools and optional `draft_training_request`
     * (never executes recordings, never publishes courses, never bypasses human confirmation).
     *
     * @param list<string> $scopes
     */
    public static function mcpExternal(array $scopes = ['read']): self
    {
        $tools = [
            'search_knowledge',
            'list_courses',
            'read_course',
            'find_tutorials',
            'get_value_report',
        ];
        if (in_array('draft', $scopes, true)) {
            $tools[] = 'draft_training_request';
        }

        return new self(
            name: 'mcp_external',
            modelRole: LlmGateway::ROLE_FAST,
            maxRounds: 1,
            allowedTools: $tools,
        );
    }

    public function allows(string $toolName): bool
    {
        return $this->allowedTools === null || in_array($toolName, $this->allowedTools, true);
    }
}
