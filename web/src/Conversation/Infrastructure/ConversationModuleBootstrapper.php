<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Ai\Application\Agent\AgentToolInterface;
use Ai\Application\Agent\CapabilityRegistry;
use Assistant\Application\SopStudio;
use Assistant\Application\Tools\LearnerCheckProgressTool;
use Assistant\Application\Tools\LearnerFindOnboardingAgentTool;
use Assistant\Application\Tools\LearnerReadSectionTool;
use Assistant\Application\Tools\LearnerRecordGapTool;
use Assistant\Application\Tools\LearnerSearchKnowledgeTool;
use Assistant\Application\Tools\SopAgentTool;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\AskQuestionsTool;
use Conversation\Application\Tools\AssignCourseTool;
use Conversation\Application\Tools\PostAnnouncementTool;
use Conversation\Application\Tools\OpenQuestionsTool;
use Conversation\Application\Tools\BuildCourseTool;
use Conversation\Application\Tools\BuildPathTool;
use Conversation\Application\Tools\CallAppApiTool;
use Conversation\Application\Tools\CaptureProductVisualTool;
use Conversation\Application\Tools\CheckSoftwareUpdatesTool;
use Conversation\Application\Tools\ChromeBrowserTool;
use Conversation\Application\Tools\CreateTrainingRequestTool;
use Conversation\Application\Tools\FindTutorialsTool;
use Conversation\Application\Tools\GetReplayDiffTool;
use Conversation\Application\Tools\ImportMediaToProjectTool;
use Conversation\Application\Tools\ImportVideoUrlTool;
use Conversation\Application\Tools\InspectRecordedVideoTool;
use Conversation\Application\Tools\ListAppEndpointsTool;
use Conversation\Application\Tools\PublishCourseTool;
use Conversation\Application\Tools\ReadCourseTool;
use Conversation\Application\Tools\SetCourseRulesTool;
use Conversation\Application\Tools\GetJobStatusTool;
use Conversation\Application\Tools\ReadDocumentTool;
use Conversation\Application\Tools\StartChapterReplayTool;
use Conversation\Application\Tools\StartRecordingTool;
use Conversation\Application\Tools\StartRehearsalTool;
use Conversation\Application\Tools\EditPresentationTool;
use Conversation\Application\Tools\EditVideoTool;
use Conversation\Application\Tools\Draft2dSceneTool;
use Conversation\Application\Tools\Draft2dVideoTool;
use Conversation\Application\Tools\DraftRoleplayFromSopTool;
use Conversation\Application\Tools\DraftWebinarTool;
use Conversation\Application\Tools\FetchStockMediaTool;
use Conversation\Application\Tools\GenerateMusicTool;
use Conversation\Application\Tools\GenerateSimulationTool;
use Conversation\Application\Tools\GetValueReportTool;
use Conversation\Application\Tools\GenerateSceneImagesTool;
use Conversation\Application\Tools\GenerateSceneVideosTool;
use Conversation\Application\Tools\GenerateVisualTool;
use Conversation\Application\Tools\MakeFilmTool;
use Conversation\Application\Tools\ManageCourseLessonsTool;
use Conversation\Application\Tools\MemoryTool;
use Conversation\Application\Tools\MountVideoTool;
use Conversation\Application\Tools\NavigateAppTool;
use Conversation\Application\Tools\PrepareVoiceoverTool;
use Conversation\Application\Tools\Render2dVideoTool;
use Conversation\Application\Tools\RetouchInOpenScreenTool;
use Conversation\Application\Tools\SearchKnowledgeBaseTool;
use Conversation\Application\Tools\SearchStyleReferencesTool;
use Conversation\Application\Tools\SynthesizeWebinarInsightsTool;
use Conversation\Application\Tools\UpdateProgressTool;
use Conversation\Application\Tools\UpdateScenarioTool;
use Conversation\Application\Tools\FindConnectedToolsTool;
use Conversation\Application\Tools\UseKnowledgeAssetTool;
use Conversation\Application\Tools\UseConnectedToolTool;
use Conversation\Application\Tools\ValidateScenarioTool;
use Conversation\Application\Tools\WatchVideoTool;
use Conversation\Application\Tools\WriteDocumentTool;
use Conversation\Application\Tools\LearnerQuestionsTool;
use Conversation\Application\Tools\WhoIsLateTool;
use Conversation\Application\Tools\WriteQuizTool;
use Override;
use Psr\Container\ContainerInterface;
use Shared\Infrastructure\BootstrapperInterface;

/** The tools Claude has in the thread of a creator (brief, lot 3). Which ones wait for a click: ConversationToolbox::CONFIRMED. */
class ConversationModuleBootstrapper implements BootstrapperInterface
{
    /**
     * Since 03/12/2026 a film that does not film a software is made by the film studio (`make_film`), and by it alone:
     * the server 2D engine (draft_2d_video, draft_2d_scene, render_2d_video, prepare_voiceover, search_style_references)
     * is no longer given to the agent. Its code and its videos stay; putting the classes back here brings it back.
     */
    public const TOOLS = [
        AskQuestionsTool::class,
        CreateTrainingRequestTool::class,
        GetJobStatusTool::class,
        UpdateScenarioTool::class,
        StartRehearsalTool::class,
        ValidateScenarioTool::class,
        StartRecordingTool::class,
        WriteDocumentTool::class,
        ReadDocumentTool::class,
        EditPresentationTool::class,
        GenerateVisualTool::class,
        InspectRecordedVideoTool::class,
        EditVideoTool::class,
        MountVideoTool::class,
        RetouchInOpenScreenTool::class,
        FetchStockMediaTool::class,
        GenerateMusicTool::class,
        GenerateSceneImagesTool::class,
        GenerateSceneVideosTool::class,
        MemoryTool::class,
        MakeFilmTool::class,
        FindTutorialsTool::class,
        GenerateSimulationTool::class,
        DraftRoleplayFromSopTool::class,
        BuildCourseTool::class,
        ManageCourseLessonsTool::class,
        PublishCourseTool::class,
        ReadCourseTool::class,
        WriteQuizTool::class,
        SetCourseRulesTool::class,
        BuildPathTool::class,
        AssignCourseTool::class,
        WhoIsLateTool::class,
        GetValueReportTool::class,
        PostAnnouncementTool::class,
        OpenQuestionsTool::class,
        // The questions the assistant of the learners could not answer (lot 7, PR 3).
        LearnerQuestionsTool::class,
        // General access to the application's API with the creator's exact permissions (PR 5).
        ListAppEndpointsTool::class,
        CallAppApiTool::class,
        // Live Antigravity-style checklist & focus progress updates in the thread.
        UpdateProgressTool::class,
        // Safe read-only in-app navigation (keeps live voice calls active across screens).
        NavigateAppTool::class,
        // Chapter-level software update checks & selective chapter replays (Lot 8, PR 3).
        CheckSoftwareUpdatesTool::class,
        GetReplayDiffTool::class,
        StartChapterReplayTool::class,
        // Interactive AI-hosted Webinar & Funnel studio drafting (Lot 10, PR 1).
        DraftWebinarTool::class,
        // Enterprise Knowledge Base RAG search & company visual/media asset importer.
        SearchKnowledgeBaseTool::class,
        UseKnowledgeAssetTool::class,
        // The apps the company connected, from the chat (05/12).
        FindConnectedToolsTool::class,
        UseConnectedToolTool::class,
        // Bidirectional product visual capture & workspace media importer (Chantier 3).
        CaptureProductVisualTool::class,
        ImportMediaToProjectTool::class,
        // Closed-loop Live Agent & Webinar insights synthesizer (Chantier 6).
        SynthesizeWebinarInsightsTool::class,
        // Modular Video Vision Engine (Astra 6.3 / OpenRouter / Claude — native audio, temporal zoom, persistent mode).
        WatchVideoTool::class,
        // Video-by-URL importer (Direct/Cloud links, best-effort YouTube/Vimeo download, or chaptered embed).
        ImportVideoUrlTool::class,
        // Local Chrome Agent (grouped orange "DemoBox" tabs — zero Cloudflare/SSO friction).
        ChromeBrowserTool::class,
    ];

    public function __construct(
        private ContainerInterface $container,
    ) {
    }

    #[Override]
    public function bootstrap(): void
    {
        $toolbox = $this->container->get(ConversationToolbox::class);
        $registry = $this->container->get(CapabilityRegistry::class);
        foreach (self::TOOLS as $tool) {
            $instance = $this->container->get($tool);
            $toolbox->register($instance);
            if ($instance instanceof AgentToolInterface) {
                $registry->register($instance);
            } else {
                $registry->registerConversationTool($instance);
            }
        }

        // Register native SOP Studio editing tools into the unified CapabilityRegistry (Chantier 4).
        $sopStudio = $this->container->get(SopStudio::class);
        foreach (SopStudio::toolDefinitions() as $sopToolDef) {
            $registry->register(new SopAgentTool($sopStudio, $sopToolDef));
        }

        // Register strictly read-only Learner Assistant tools (excluded from creatorFull, allowed only in learnerSafe — Chantier 5).
        $learnerToolClasses = [
            LearnerSearchKnowledgeTool::class,
            LearnerReadSectionTool::class,
            LearnerCheckProgressTool::class,
            LearnerFindOnboardingAgentTool::class,
            LearnerRecordGapTool::class,
        ];
        foreach ($learnerToolClasses as $learnerToolClass) {
            $registry->register($this->container->get($learnerToolClass));
        }
    }
}
