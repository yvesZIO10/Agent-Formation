<?php

declare(strict_types=1);

namespace Tests\Ai;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Ai\Application\Agent\CapabilityProfile;
use Ai\Application\Agent\CapabilityRegistry;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

final class UnifiedAgenticCoreTest extends TestCase
{
    public function testLearnerProfileStrictlyBlocksCreatorTools(): void
    {
        $learnerProfile = CapabilityProfile::learnerSafe();

        self::assertTrue($learnerProfile->allows('learner_search_knowledge'));
        self::assertTrue($learnerProfile->allows('learner_read_section'));
        self::assertTrue($learnerProfile->allows('learner_check_progress'));
        self::assertTrue($learnerProfile->allows('learner_find_onboarding_agent'));
        self::assertTrue($learnerProfile->allows('learner_record_gap'));

        foreach (['call_app_api', 'publish_course', 'start_recording', 'mount_video', 'memory', 'build_course'] as $forbidden) {
            self::assertFalse($learnerProfile->allows($forbidden), "Learner profile must block {$forbidden}");
        }
    }

    public function testSopStudioProfileEnablesCrossModulePowersWithConfirmations(): void
    {
        $sopProfile = CapabilityProfile::sopStudio();

        self::assertTrue($sopProfile->allows('upsert_sop_section'));
        self::assertTrue($sopProfile->allows('memory'));
        self::assertTrue($sopProfile->allows('search_knowledge_base'));
        self::assertTrue($sopProfile->allows('capture_product_visual'));
        self::assertTrue($sopProfile->allows('build_course'));
        self::assertTrue($sopProfile->allows('draft_webinar'));
        self::assertFalse($sopProfile->allows('call_app_api'));

        $ws = $this->createMock(WorkspaceEntity::class);
        $ctx = new AgentContext($ws, null, WorkspaceMembershipRole::ADMIN, AgentContext::SURFACE_SOP, 'sop-1');
        $registry = new CapabilityRegistry();

        self::assertTrue($registry->needsConfirmation('build_course', $ctx, $sopProfile));
        self::assertTrue($registry->needsConfirmation('create_training_request', $ctx, $sopProfile));
        self::assertTrue($registry->needsConfirmation('draft_webinar', $ctx, $sopProfile));
        self::assertFalse($registry->needsConfirmation('search_knowledge_base', $ctx, $sopProfile));
    }

    public function testRegistryExecutesNativeAgentToolsWithoutConversationAndBlocksDisallowed(): void
    {
        $nativeTool = new class implements AgentToolInterface {
            public function name(): string { return 'learner_search_knowledge'; }
            public function definition(): array { return ['name' => 'learner_search_knowledge', 'description' => 'test', 'input_schema' => ['type' => 'object']]; }
            public function execute(AgentContext $context, array $input): array { return ['surface' => $context->surface, 'q' => $input['q'] ?? '']; }
        };

        $legacyTool = new class implements ConversationTool {
            public function name(): string { return 'publish_course'; }
            public function definition(): array { return ['name' => 'publish_course', 'description' => 'test', 'input_schema' => ['type' => 'object']]; }
            public function call(ConversationEntity $conversation, UserEntity $user, array $input): array { return ['ok' => true]; }
        };

        $registry = new CapabilityRegistry([$nativeTool, $legacyTool]);
        $ws = $this->createMock(WorkspaceEntity::class);
        $ctx = new AgentContext($ws, null, WorkspaceMembershipRole::LEARNER, AgentContext::SURFACE_LEARNER);
        $profile = CapabilityProfile::learnerSafe();

        // Allowed native tool works without ConversationEntity.
        [$res, $failed] = $registry->call('learner_search_knowledge', $ctx, $profile, ['q' => 'Odoo']);
        self::assertFalse($failed);
        self::assertSame(['surface' => 'learner', 'q' => 'Odoo'], $res);

        // Forbidden creator tool is blocked strictly server-side.
        [$blocked, $blockedFailed] = $registry->call('publish_course', $ctx, $profile, []);
        self::assertTrue($blockedFailed);
        self::assertStringContainsString("n'est pas autorisé", (string) ($blocked['error'] ?? ''));

        // Adapted conversation tool called without a conversation refuses cleanly even if allowed by profile.
        [$noConv, $noConvFailed] = $registry->call('publish_course', $ctx, new CapabilityProfile('every_tool'), []);
        self::assertTrue($noConvFailed);
        self::assertStringContainsString('fil de conversation', (string) ($noConv['error'] ?? ''));
    }
}
