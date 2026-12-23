<?php

declare(strict_types=1);

namespace Ai\Application\Agent;

use Ai\Application\LlmGateway;

/**
 * Server-enforced capability profile per AI surface.
 * Controls which tools a surface may see/invoke, max tool rounds, model role,
 * and whether Anthropic server tools (web search / code execution) are enabled.
 * Never bypassable by prompts or model outputs.
 */
final readonly class CapabilityProfile
{
    /**
     * @param ?list<string> $allowedTools Null means all registered tools (except excludedTools).
     * @param list<string> $excludedTools
     * @param list<string> $extraConfirmedTools
     */
    public function __construct(
        public string $name,
        public string $modelRole = LlmGateway::ROLE_PRIMARY,
        public int $maxRounds = 12,
        public bool $allowAnthropicServerTools = false,
        public ?array $allowedTools = null,
        public array $excludedTools = [],
        public array $extraConfirmedTools = [],
    ) {
    }

    public static function creatorFull(): self
    {
        return new self(
            name: 'creator_full',
            modelRole: LlmGateway::ROLE_PRIMARY,
            maxRounds: 40,
            allowAnthropicServerTools: true,
            allowedTools: null,
            excludedTools: [
                'learner_search_knowledge',
                'learner_read_section',
                'learner_check_progress',
                'learner_find_onboarding_agent',
                'learner_record_gap',
                'update_sop_meta',
                'upsert_sop_section',
                'append_sop_step',
                'replace_sop_document',
                'insert_sop_visual',
                'insert_visual_diagram',
                'edit_slides',
                'search_company_knowledge',
            ],
        );
    }

    public static function sopStudio(): self
    {
        return new self(
            name: 'sop_studio',
            modelRole: LlmGateway::ROLE_PRIMARY,
            maxRounds: 12,
            allowAnthropicServerTools: false,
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
            allowAnthropicServerTools: false,
            allowedTools: [
                'learner_search_knowledge',
                'learner_read_section',
                'learner_check_progress',
                'learner_find_onboarding_agent',
                'learner_record_gap',
            ],
        );
    }

    public static function postprodDirector(): self
    {
        return new self(
            name: 'postprod_director',
            modelRole: LlmGateway::ROLE_PRIMARY,
            maxRounds: 10,
            allowAnthropicServerTools: false,
            allowedTools: [
                'inspect_recorded_video',
                'get_job_status',
                'edit_video',
                'mount_video',
                'retouch_in_openscreen',
                'generate_music',
                'use_knowledge_asset',
                'search_knowledge_base',
                'memory',
                'update_progress',
            ],
        );
    }

    public static function webinarPrep(): self
    {
        return new self(
            name: 'webinar_prep',
            modelRole: LlmGateway::ROLE_PRIMARY,
            maxRounds: 12,
            allowAnthropicServerTools: false,
            allowedTools: [
                'draft_webinar',
                'synthesize_webinar_insights',
                'search_knowledge_base',
                'use_knowledge_asset',
                'find_tutorials',
                'capture_product_visual',
                'memory',
                'update_progress',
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
            allowAnthropicServerTools: false,
            allowedTools: $tools,
        );
    }

    public function allows(string $toolName): bool
    {
        if (in_array($toolName, $this->excludedTools, true)) {
            return false;
        }
        if ($this->allowedTools === null) {
            return true;
        }

        return in_array($toolName, $this->allowedTools, true);
    }
}
