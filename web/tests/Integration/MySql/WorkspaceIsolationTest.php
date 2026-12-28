<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Application;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationFolderEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Doctrine\DBAL\ParameterType;
use Easy\Router\Mapper\AttributeMapper;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Criterion 10 of the brief, route by route, on MySQL. The owner of company A,
 * the highest right a customer has, goes after company B.
 *
 * Every route of the router must be in one of the lists below, or under /admin
 * where the rule is automatic: a new route fails
 * testEveryRouteIsClassified until someone says what it is.
 */
final class WorkspaceIsolationTest extends HttpTestCase
{
    /** A resource of B is named in the path. */
    private const IN_PATH = [
        'GET /api/workspaces/[uuid:id]',
        'PATCH /api/workspaces/[uuid:id]',
        'POST /api/workspaces/[uuid:id]',
        'DELETE /api/workspaces/[uuid:id]',
        'POST /api/workspaces/[uuid:id]/invitations',
        'DELETE /api/workspaces/[uuid:wid]/invitations/[uuid:id]',
        'PATCH /api/workspaces/[uuid:id]/users/[uuid:uid]',
        'DELETE /api/workspaces/[uuid:id]/users/[uuid:uid]',
        'GET /api/workspaces/[uuid:id]/teams',
        'POST /api/workspaces/[uuid:id]/teams',
        'PATCH /api/workspaces/[uuid:id]/teams/[uuid:tid]',
        'DELETE /api/workspaces/[uuid:id]/teams/[uuid:tid]',
        'POST /api/workspaces/[uuid:id]/teams/[uuid:tid]/members',
        'DELETE /api/workspaces/[uuid:id]/teams/[uuid:tid]/members/[uuid:uid]',
        'PUT /api/workspaces/[uuid:id]/teams/[uuid:tid]/members/[uuid:uid]/lead',
        'GET /api/workspaces/[uuid:id]/workstations',
        'POST /api/workspaces/[uuid:id]/workstations/pairing-codes',
        'DELETE /api/workspaces/[uuid:id]/workstations/[uuid:sid]',
        // Lot 12, PR 12.1 & 12.2: Cloud Capture Web encrypted browser sessions & capture engine.
        'GET /api/workspaces/[uuid:id]/cloud-sessions',
        'POST /api/workspaces/[uuid:id]/cloud-sessions',
        'POST /api/workspaces/[uuid:id]/cloud-sessions/import',
        'POST /api/workspaces/[uuid:id]/cloud-sessions/[uuid:csid]/action',
        'POST /api/workspaces/[uuid:id]/cloud-sessions/[uuid:csid]/capture',
        'POST /api/workspaces/[uuid:id]/cloud-sessions/[uuid:csid]/run',
        'GET /api/workspaces/[uuid:id]/cloud-sessions/[uuid:csid]/frame',
        'DELETE /api/workspaces/[uuid:id]/cloud-sessions/[uuid:csid]',
        // Local Chrome Agent bridge (grouped orange "DemoBox" tabs).
        'GET /api/workspaces/[uuid:id]/chrome-agent',
        'POST /api/workspaces/[uuid:id]/chrome-agent/commands',
        'GET /api/workspaces/[uuid:id]/training-requests',
        'POST /api/workspaces/[uuid:id]/training-requests',
        'PATCH /api/workspaces/[uuid:id]/training-requests/[uuid:rid]',
        'POST /api/workspaces/[uuid:id]/training-requests/[uuid:rid]/resume',
        'GET /api/workspaces/[uuid:id]/library',
        'PATCH /api/workspaces/[uuid:id]/library/[uuid:rid]',
        'GET /api/workspaces/[uuid:id]/software',
        'PATCH /api/workspaces/[uuid:id]/software/[uuid:hid]',
        'GET /api/workspaces/[uuid:id]/categories',
        'POST /api/workspaces/[uuid:id]/categories',
        'PATCH /api/workspaces/[uuid:id]/categories/[uuid:hid]',
        'DELETE /api/workspaces/[uuid:id]/categories/[uuid:hid]',
        'GET /api/workspaces/[uuid:id]/courses',
        'POST /api/workspaces/[uuid:id]/courses',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]',
        'PATCH /api/workspaces/[uuid:id]/courses/[uuid:kid]',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]',
        // Lot 14, PR 14.1: Course versioning & Minor/Major release publication.
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/versions',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/versions',
        // Lot 14, PR 14.2: Course review schedule, formal approvals, Value Dashboard & Audit Dossier exports.
        'PATCH /api/workspaces/[uuid:id]/courses/[uuid:kid]/review-schedule',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/approvals',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/approvals',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/approvals/[uuid:aid]/decide',
        'GET /api/workspaces/[uuid:id]/value-report',
        'GET /api/workspaces/[uuid:id]/audit-dossier.csv',
        'GET /api/workspaces/[uuid:id]/audit-dossier.pdf',
        // Lot 14, PR 14.3: Workspace SSO config, SCIM 2.0 tokens, and C3 automatic onboarding rules.
        'GET /api/workspaces/[uuid:id]/sso',
        'PUT /api/workspaces/[uuid:id]/sso',
        'GET /api/workspaces/[uuid:id]/scim/tokens',
        'POST /api/workspaces/[uuid:id]/scim/tokens',
        'DELETE /api/workspaces/[uuid:id]/scim/tokens/[uuid:tid]',
        'GET /api/workspaces/[uuid:id]/onboarding-rules',
        'POST /api/workspaces/[uuid:id]/onboarding-rules',
        'DELETE /api/workspaces/[uuid:id]/onboarding-rules/[uuid:rid]',
        // Lot 14, PR 14.4: Workspace privacy opt-in automatic PII blur.
        'GET /api/workspaces/[uuid:id]/privacy',
        'PUT /api/workspaces/[uuid:id]/privacy',
        // Lot 15, PR 15.1: Workspace MCP server token management.
        'GET /api/workspaces/[uuid:id]/mcp-tokens',
        'POST /api/workspaces/[uuid:id]/mcp-tokens',
        'DELETE /api/workspaces/[uuid:id]/mcp-tokens/[uuid:tid]',
        // Lot 16, PR 16.1, 16.2 & 16.3: Workspace Copilot C6 friction insights, gaps, domain allowlist & desktop settings.
        'GET /api/workspaces/[uuid:id]/copilot/insights',
        'GET /api/workspaces/[uuid:id]/copilot/domains',
        'PUT /api/workspaces/[uuid:id]/copilot/domains',
        'GET /api/workspaces/[uuid:id]/copilot/desktop-settings',
        'PUT /api/workspaces/[uuid:id]/copilot/desktop-settings',
        'POST /api/workspaces/[uuid:id]/copilot/gaps/[uuid:gid]/dismiss',
        'POST /api/workspaces/[uuid:id]/copilot/gaps/[uuid:gid]/convert-draft',
        'PUT /api/workspaces/[uuid:id]/courses/[uuid:kid]/programme',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/sections',
        'PATCH /api/workspaces/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]/lessons',
        'PATCH /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/quiz',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]/quiz-draft',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/quiz/check',
        // Lot 17, PR 17.1, PR 17.2 & PR 17.3: AI Oral Roleplay creator rubric, learner runtime & trainer review endpoints.
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/roleplay',
        'PUT /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/roleplay',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/roleplay-draft',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay/start',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay/attempts/[uuid:aid]/finish',
        'GET /api/workspaces/[uuid:id]/roleplay-attempts',
        'POST /api/workspaces/[uuid:id]/roleplay-attempts/[uuid:aid]/review',
        'GET /api/workspaces/[uuid:id]/paths',
        'POST /api/workspaces/[uuid:id]/paths',
        'GET /api/workspaces/[uuid:id]/paths/[uuid:pid]',
        'PATCH /api/workspaces/[uuid:id]/paths/[uuid:pid]',
        'DELETE /api/workspaces/[uuid:id]/paths/[uuid:pid]',
        'PUT /api/workspaces/[uuid:id]/paths/[uuid:pid]/courses',
        'GET /api/workspaces/[uuid:id]/catalogue/paths',
        'GET /api/workspaces/[uuid:id]/catalogue/paths/[uuid:pid]',
        'GET /api/workspaces/[uuid:id]/assignments',
        'POST /api/workspaces/[uuid:id]/assignments',
        'PATCH /api/workspaces/[uuid:id]/assignments/[uuid:aid]',
        'DELETE /api/workspaces/[uuid:id]/assignments/[uuid:aid]',
        'GET /api/workspaces/[uuid:id]/assignments/mine',
        'GET /api/workspaces/[uuid:id]/assignments/choices',
        'GET /api/workspaces/[uuid:id]/notifications',
        'POST /api/workspaces/[uuid:id]/notifications/read',
        'GET /api/workspaces/[uuid:id]/tracking',
        'GET /api/workspaces/[uuid:id]/tracking/export',
        'POST /api/workspaces/[uuid:id]/tracking/quiz-grants',
        'GET /api/workspaces/[uuid:id]/reminders',
        'PUT /api/workspaces/[uuid:id]/reminders',
        'GET /api/workspaces/[uuid:id]/certificates/mine',
        'GET /api/workspaces/[uuid:id]/certificates',
        'PUT /api/workspaces/[uuid:id]/certificates/template',
        'GET /api/workspaces/[uuid:id]/certificates/preview',
        'POST /api/workspaces/[uuid:id]/certificates/[uuid:cid]/[revoke|restore:action]',
        'GET /api/workspaces/[uuid:id]/certificates/[uuid:cid]/pdf',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/announcements',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/announcements',
        'PATCH /api/workspaces/[uuid:id]/courses/[uuid:kid]/announcements/[uuid:aid]',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]/announcements/[uuid:aid]',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/announcements',
        'GET /api/workspaces/[uuid:id]/questions',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]/answers',
        'PUT /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]/accepted',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/reports',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/listing',
        'PUT /api/workspaces/[uuid:id]/courses/[uuid:kid]/listing',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/listing/[submit|take-back:action]',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/listing/coupons',
        'GET /api/workspaces/[uuid:id]/sales',
        'GET /api/workspaces/[uuid:id]/payout-account/banks',
        'PUT /api/workspaces/[uuid:id]/payout-account',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/listing/coupons',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]/listing/coupons/[uuid:cid]',
        'GET /api/workspaces/[uuid:id]/moderation',
        'POST /api/workspaces/[uuid:id]/moderation/[review|question|answer:kind]/[uuid:iid]/[hide|restore|keep:action]',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/reviews',
        'PUT /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/reviews',
        'DELETE /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/reviews',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/reviews',
        'PUT /api/workspaces/[uuid:id]/courses/[uuid:kid]/reviews/[uuid:rid]/reply',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/resources',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/resources/[uuid:xid]',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/duplicate',
        'POST /api/workspaces/[uuid:id]/courses/[uuid:kid]/image',
        'DELETE /api/workspaces/[uuid:id]/courses/[uuid:kid]/image',
        'POST /api/workspaces/[uuid:id]/course-files',
        'PUT /api/workspaces/[uuid:id]/course-files/[uuid:zid]/parts/[i:part]',
        'POST /api/workspaces/[uuid:id]/course-files/[uuid:zid]/complete',
        'GET /api/workspaces/[uuid:id]/course-files/[uuid:zid]/content',
        'DELETE /api/workspaces/[uuid:id]/course-files/[uuid:zid]',
        'GET /api/workspaces/[uuid:id]/course-files/[uuid:zid]/hls/[:name]',
        'GET /api/workspaces/[uuid:id]/course-files/[uuid:zid]/key',
        'GET /api/workspaces/[uuid:id]/catalogue',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/enrollment',
        'PUT /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/progress',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/quiz',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/quiz/attempts',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/quiz/attempts/[uuid:aid]',
        // Lot 13, PR 13.2: DemoBox Mirror Niveau 1 interactive simulations.
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/simulation',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/simulation/attempts',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/simulation-frame/[i:step]',
        // Lot 13, PR 13.3: DemoBox Mirror Niveau 2 ephemeral sandbox sessions.
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]/frame',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]/action',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]/verify',
        'DELETE /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/mirror-n2/sessions/[uuid:sid]',
        // Lot 14, PR 14.1: Learner pending Delta Recertifications.
        'GET /api/workspaces/[uuid:id]/catalogue/deltas',
        'GET /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/notes',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/notes',
        'PATCH /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/notes/[uuid:nid]',
        'DELETE /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/notes/[uuid:nid]',
        'GET /api/workspaces/[uuid:id]/media/[uuid:mid]',
        'GET /api/workspaces/[uuid:id]/media/[uuid:mid]/hls/[:name]',
        'GET /api/workspaces/[uuid:id]/media/[uuid:mid]/preview/[:page]',
        'PUT /api/workspaces/[uuid:id]/media/[uuid:mid]/layouts',
        'PUT /api/workspaces/[uuid:id]/media/[uuid:mid]/audio-mode',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/video-jobs',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/video-jobs/[uuid:jid]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files/multipart',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files/url',
        'PUT /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files/multipart/[:token]/parts/[i:part]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files/multipart/[:token]/complete',
        'DELETE /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files/multipart/[:token]',
        'GET /api/workspaces/[uuid:id]/visuals/boards',
        'PUT /api/workspaces/[uuid:id]/visuals/boards',
        'POST /api/workspaces/[uuid:id]/visuals/generate',
        'GET /api/workspaces/[uuid:id]/usage/me',
        'PUT /api/workspaces/[uuid:id]/webinars/[uuid:wid]/access',
        // A film of the film studio: its creator validates its scenario or gives it up (FilmStudioTest).
        'POST /api/workspaces/[uuid:id]/media/[uuid:mid]/film/[validate|cancel|scenario|keep-style|drop-style|rgb:decision]',
        'DELETE /api/workspaces/[uuid:id]/film-styles/[:slug]',
        'GET /api/workspaces/[uuid:id]/guide-theme',
        'PUT /api/workspaces/[uuid:id]/guide-theme',
        'PUT /api/workspaces/[uuid:id]/appearance',
        'GET /api/workspaces/[uuid:id]/support-visits',
        'GET /api/workspaces/[uuid:id]/assistant/questions',
        'POST /api/workspaces/[uuid:id]/assistant/questions',
        'GET /api/workspaces/[uuid:id]/assistant/unanswered',
        'POST /api/workspaces/[uuid:id]/assistant/unanswered/[request|dismiss|reopen:action]',
        'PUT /api/workspaces/[uuid:id]/assistant/settings',
        'GET /api/workspaces/[uuid:id]/guide-theme/preview',
        'GET /api/workspaces/[uuid:id]/logo',
        'POST /api/workspaces/[uuid:id]/logo',
        'DELETE /api/workspaces/[uuid:id]/logo',
        // The Brand Kit of a company (PR 246): its colours, fonts and logos, the charter it is read from, its images.
        'GET /api/workspaces/[uuid:id]/brand-kit',
        'PATCH /api/workspaces/[uuid:id]/brand-kit',
        'POST /api/workspaces/[uuid:id]/brand-kit/extract',
        'POST /api/workspaces/[uuid:id]/brand-kit/assets',
        'GET /api/workspaces/[uuid:id]/brand-kit/assets/[*:key]',
        'GET /api/workspaces/[uuid:id]/training-requests/[uuid:rid]/journal',
        'GET /api/workspaces/[uuid:id]/training-requests/[uuid:rid]/previews/[i:version]/[i:step]',
        'GET /api/workspaces/[uuid:id]/forbidden-actions',
        'PUT /api/workspaces/[uuid:id]/forbidden-actions/[a:software]',
        'GET /api/workspaces/[uuid:id]/work',
        'GET /api/workspaces/[uuid:id]/agent-actions',
        'GET /api/workspaces/[uuid:id]/agent-settings',
        'PUT /api/workspaces/[uuid:id]/agent-settings',
        'GET /api/workspaces/[uuid:id]/conversations',
        'POST /api/workspaces/[uuid:id]/conversations',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/messages',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/events',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/request',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/request/versions',
        'PUT /api/workspaces/[uuid:id]/conversations/[uuid:cid]/request/scenario',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/documents/[uuid:did]',
        'PUT /api/workspaces/[uuid:id]/conversations/[uuid:cid]/documents/[uuid:did]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/documents',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/assist',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/tool-calls/[uuid:call]',
        'PATCH /api/workspaces/[uuid:id]/conversations/[uuid:cid]',
        'GET /api/workspaces/[uuid:id]/conversation-folders',
        'POST /api/workspaces/[uuid:id]/conversation-folders',
        'PATCH /api/workspaces/[uuid:id]/conversation-folders/[uuid:fid]',
        'DELETE /api/workspaces/[uuid:id]/conversation-folders/[uuid:fid]',
        'GET /api/workspaces/[uuid:id]/conversation-models',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files',
        'POST /api/workspaces/[uuid:id]/conversations/transcriptions',
        'DELETE /api/workspaces/[uuid:id]/conversations/[uuid:cid]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/[stop|pause|resume:action]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/seen',
        'DELETE /api/workspaces/[uuid:id]/schedules/[uuid:sid]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/regenerate',
        'PATCH /api/workspaces/[uuid:id]/conversations/[uuid:cid]/messages/[uuid:mid]',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/voice/session',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/voice/items',
        'POST /api/workspaces/[uuid:id]/conversations/[uuid:cid]/voice/tools',
        // Classified on 01/12/2026, after lots 7 to 10 and the SOP studio: the knowledge base, the memories, the webinars and
        // their rehearsal, the replays of a new version, the integrations, the voice of the assistant, the exports.
        'GET /api/workspaces/[uuid:id]/style-references',
        'GET /api/workspaces/[uuid:id]/courses/[uuid:kid]/export/scorm',
        'GET /api/workspaces/[uuid:id]/knowledge',
        'POST /api/workspaces/[uuid:id]/assistant/voice/tools',
        'GET /api/workspaces/[uuid:id]/integrations/composio',
        'GET /api/workspaces/[uuid:id]/integrations/composio/catalog',
        'POST /api/workspaces/[uuid:id]/integrations/composio/connect',
        'POST /api/workspaces/[uuid:id]/integrations/composio/sync',
        'GET /api/workspaces/[uuid:id]/integrations/composio/tools',
        'DELETE /api/workspaces/[uuid:id]/integrations/composio/[:toolkit]',
        'GET /api/workspaces/[uuid:id]/catalogue/onboarding-agents',
        'POST /api/workspaces/[uuid:id]/catalogue/onboarding-agents/[uuid:wid]/launch',
        'POST /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/webinar/register',
        'GET /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/state',
        'GET /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/deck.pdf',
        'GET /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/audio',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/sync',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/questions',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/questions/[uuid:qid]/upvote',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/questions/answer-next',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/session',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/tools',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/turns',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/component-polls/vote',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/browser/start',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/rehearsal/browser/close',
        'POST /api/workspaces/[uuid:id]/assistant/voice/items',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/files/[uuid:fid]',
        'POST /api/workspaces/[uuid:id]/knowledge/folders',
        'PATCH /api/workspaces/[uuid:id]/knowledge/folders/[uuid:fid]',
        'DELETE /api/workspaces/[uuid:id]/knowledge/folders/[uuid:fid]',
        'GET /api/workspaces/[uuid:id]/media/[uuid:mid]/assets/[*:asset]',
        'GET /api/workspaces/[uuid:id]/media/[uuid:mid]/[key|subtitles|guide|slides|steps|clips|download:part]',
        'POST /api/workspaces/[uuid:id]/assistant/transcriptions',
        'POST /api/workspaces/[uuid:id]/knowledge/sync',
        'POST /api/workspaces/[uuid:id]/knowledge/search',
        'GET /api/workspaces/[uuid:id]/conversations/[uuid:cid]/generated-files/[:fid]',
        'GET /api/workspaces/[uuid:id]/integrations/xapi',
        'PUT /api/workspaces/[uuid:id]/integrations/xapi',
        'POST /api/workspaces/[uuid:id]/integrations/xapi/test',
        'POST /api/workspaces/[uuid:id]/integrations/xapi/retry',
        'GET /api/workspaces/[uuid:id]/replays',
        'POST /api/workspaces/[uuid:id]/replays',
        'GET /api/workspaces/[uuid:id]/replays/[uuid:rid]',
        'GET /api/workspaces/[uuid:id]/replays/[uuid:rid]/compare',
        'POST /api/workspaces/[uuid:id]/replays/[uuid:rid]/record',
        'POST /api/workspaces/[uuid:id]/replays/[uuid:rid]/validate',
        'POST /api/workspaces/[uuid:id]/replays/[uuid:rid]/reject',
        'POST /api/workspaces/[uuid:id]/replays/[uuid:rid]/rollback',
        'POST /api/workspaces/[uuid:id]/replays/[uuid:rid]/cancel',
        'POST /api/workspaces/[uuid:id]/assistant/voice/session',
        'GET /api/workspaces/[uuid:id]/memories',
        'PUT /api/workspaces/[uuid:id]/memories',
        'DELETE /api/workspaces/[uuid:id]/memories',
        'GET /api/workspaces/[uuid:id]/knowledge/items/[uuid:kid]/file',
        'POST /api/workspaces/[uuid:id]/knowledge/text',
        'POST /api/workspaces/[uuid:id]/knowledge/url',
        'POST /api/workspaces/[uuid:id]/knowledge/files',
        'GET /api/workspaces/[uuid:id]/knowledge/items/[uuid:kid]',
        'PATCH /api/workspaces/[uuid:id]/knowledge/items/[uuid:kid]',
        'DELETE /api/workspaces/[uuid:id]/knowledge/items/[uuid:kid]',
        'POST /api/workspaces/[uuid:id]/dictation/session',
        'POST /api/workspaces/[uuid:id]/credits/request',
        'GET /api/workspaces/[uuid:id]/webinars',
        'POST /api/workspaces/[uuid:id]/webinars',
        'GET /api/workspaces/[uuid:id]/webinars/[uuid:wid]',
        'PATCH /api/workspaces/[uuid:id]/webinars/[uuid:wid]',
        'DELETE /api/workspaces/[uuid:id]/webinars/[uuid:wid]',
        'PUT /api/workspaces/[uuid:id]/webinars/[uuid:wid]/slides',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/deck/prepare',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/audio/render',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/duplicate',
        'POST /api/workspaces/[uuid:id]/webinars/[uuid:wid]/replay',
        'GET /api/workspaces/[uuid:id]/webinars/[uuid:wid]/analytics',
        'GET /api/workspaces/[uuid:id]/webinars/[uuid:wid]/registrants.csv',
        'PUT /api/workspaces/[uuid:id]/webinar-defaults',
        // The procedures (SOP), the roles of the organisation, and what can now be deleted (PR 216).
        'DELETE /api/workspaces/[uuid:id]/notifications',
        'DELETE /api/workspaces/[uuid:id]/notifications/[uuid:nid]',
        'DELETE /api/workspaces/[uuid:id]/software/[uuid:hid]',
        'DELETE /api/workspaces/[uuid:id]/library/[uuid:rid]',
        'DELETE /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]',
        'DELETE /api/workspaces/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]/answers/[uuid:aid]',
        'GET /api/workspaces/[uuid:id]/learner/sops',
        'GET /api/workspaces/[uuid:id]/learner/sops/[uuid:kid]',
        'GET /api/workspaces/[uuid:id]/roles',
        'POST /api/workspaces/[uuid:id]/roles',
        'PATCH /api/workspaces/[uuid:id]/roles/[uuid:rid]',
        'DELETE /api/workspaces/[uuid:id]/roles/[uuid:rid]',
        'GET /api/workspaces/[uuid:id]/knowledge/sop/templates',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/templates',
        'DELETE /api/workspaces/[uuid:id]/knowledge/sop/templates/[uuid:tid]',
        'POST /api/workspaces/[uuid:id]/knowledge/sop',
        'GET /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]',
        'PATCH /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]',
        'DELETE /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]',
        'GET /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/sync',
        'PUT /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/access',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/publish',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/versions/[i:ver]/restore',
        'GET /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/pdf',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/import',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/interview',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/interview/stream',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/confirm-action',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/assist',
        'GET /api/workspaces/[uuid:id]/knowledge/captures/[*:capture]',
        'GET /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/comments',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/comments',
        'PATCH /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/comments/[uuid:cid]',
        'DELETE /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/comments/[uuid:cid]',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/voice/session',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/voice/tools',
        'POST /api/workspaces/[uuid:id]/knowledge/sop/[uuid:kid]/voice/items',
        'DELETE /api/workspaces/[uuid:id]/conversations/[uuid:cid]/documents/[uuid:did]',
        'DELETE /api/workspaces/[uuid:id]/webinars/[uuid:wid]/registrations/[uuid:regId]',
    ];

    /**
     * Behind a workstation token, which names its company by itself. A run of
     * B in the path or a request of B in the body is someone else's.
     */
    private const AGENT = [
        'GET /api/agent/workstation',
        'GET /api/agent/requests/next',
        'GET /api/agent/requests/[uuid:id]/file',
        'POST /api/agent/runs',
        'PATCH /api/agent/runs/[uuid:id]',
        'PUT /api/agent/runs/[uuid:id]/scenario',
        'POST /api/agent/runs/[uuid:id]/events',
        'POST /api/agent/runs/[uuid:id]/claude/messages',
        'PUT /api/agent/runs/[uuid:id]/previews/[i:step]',
        'POST /api/agent/runs/[uuid:id]/video',
        'GET /api/agent/runs/[uuid:id]/video',
        'POST /api/agent/runs/[uuid:id]/video/complete',
        // The supervision of the workstations (lot 9) and the differences of a replay (lot 8).
        'POST /api/agent/heartbeat',
        'PUT /api/agent/runs/[uuid:id]/replay-diff',
        // Lot 11, PR 11.4: real-time SSE stream and C18 pause/resume.
        'GET /api/agent/stream',
        'POST /api/agent/runs/[uuid:id]/pause',
        'GET /api/agent/runs/[uuid:id]/pause',
    ];

    /** B is named by the X-Workspace-Id header. */
    private const IN_HEADER = [
        'GET /api/billing/orders',
        'GET /api/billing/orders/count',
        'GET /api/billing/orders/[uuid:id]',
        'GET /api/billing/overview',
        'POST /api/billing/checkout',
        'POST /api/billing/seats',
        'POST /api/billing/topup',
        'PUT /api/billing/caps',
        'DELETE /api/billing/subscription',
        // Lot 16, PR 16.1 & 16.2: Live In-The-Flow Copilot resolution, feedback & personal extension tokens.
        'POST /api/copilot/resolve',
        'POST /api/copilot/feedback',
        'GET /api/copilot/tokens',
        'POST /api/copilot/tokens',
        'DELETE /api/copilot/tokens/[uuid:tid]',
    ];

    /** B is named in the body. */
    private const IN_BODY = [
        'POST /api/account/workspace',
        'PUT /api/account/workspace',
        'POST /api/workspaces/invitations/accept',
    ];

    /** About the caller alone: they run with the B header and show nothing of B. */
    private const OWN = [
        // One's own purchases of the market place, and « Buy now » (PurchaseAccessTest, PurchasePaymentTest).
        'GET /api/market/purchases',
        'POST /api/market/purchases',
        'POST /api/market/purchases/refunds',
        // One's own basket (BasketTest).
        'GET /api/market/basket',
        'PUT /api/market/basket',
        'DELETE /api/market/basket/[uuid:lid]',
        'GET /api/account',
        'POST /api/account',
        'PUT /api/account',
        'DELETE /api/account',
        'GET /api/account/erasure',
        // Lot 15, PR 15.2: OAuth 2.1 consent endpoints (strictly scoped to caller's manageable workspaces; tested in McpOAuth21Test).
        'GET /api/oauth/mcp/consent',
        'POST /api/oauth/mcp/consent',
        'GET /api/account/export',
        'POST /api/account/email',
        'PUT /api/account/email',
        'POST /api/account/password',
        'PUT /api/account/password',
        'POST /api/account/rest-api-keys',
        'DELETE /api/account/rest-api-keys',
        'GET /api/account/two-factor',
        'POST /api/account/two-factor/setup',
        'POST /api/account/two-factor/confirm',
        'POST /api/account/two-factor/recovery-codes',
        'DELETE /api/account/two-factor',
        'POST /api/account/verification',
        'POST /api/workspaces',
        'GET /app',
        'GET /app/[**:path]',
    ];

    /** Nothing of a company behind them: catalog, health, login, callbacks. */
    private const OUTSIDE = [
        // Lot 14, PR 14.3: SCIM 2.0 Bearer-authenticated provisioning endpoints (cross-tenant isolation verified in SsoScimOnboardingTest).
        'GET /scim/v2/ServiceProviderConfig',
        'GET /scim/v2/Users',
        'POST /scim/v2/Users',
        'GET /scim/v2/Users/[uuid:uid]',
        'PUT /scim/v2/Users/[uuid:uid]',
        'PATCH /scim/v2/Users/[uuid:uid]',
        'DELETE /scim/v2/Users/[uuid:uid]',
        'GET /scim/v2/Groups',
        'POST /scim/v2/Groups',
        'GET /scim/v2/Groups/[uuid:gid]',
        'PUT /scim/v2/Groups/[uuid:gid]',
        'PATCH /scim/v2/Groups/[uuid:gid]',
        'DELETE /scim/v2/Groups/[uuid:gid]',
        // Lot 15, PR 15.1: External DemoBox MCP Server (Bearer-authenticated; cross-tenant isolation verified in McpServerTest).
        'GET /mcp',
        'POST /mcp',
        'DELETE /mcp',
        // Lot 16, PR 16.2: Chrome/Edge Copilot extension endpoints (Bearer-authenticated; verified in CopilotExtensionTest).
        'GET /api/copilot/ext/config',
        'POST /api/copilot/ext/resolve',
        'POST /api/copilot/ext/feedback',
        'POST /api/copilot/ext/cloud-session',
        'POST /api/copilot/ext/captures',
        'POST /api/copilot/ext/agent/heartbeat',
        'POST /api/copilot/ext/agent/commands/[uuid:cid]/result',
        // Lot 15, PR 15.2: Public OAuth 2.1 + PKCE discovery, RFC 7591 client registration & token exchange (verified in McpOAuth21Test).
        'GET /.well-known/oauth-protected-resource',
        'GET /.well-known/oauth-authorization-server',
        'POST /oauth/mcp/register',
        'POST /oauth/mcp/token',
        'GET /*',
        'GET /[locale:locale]?',
        'GET /[locale:locale]?/login',
        'GET /[locale:locale]?/recovery',
        'GET /[locale:locale]?/recovery/[uuid:id]',
        'GET /[locale:locale]?/recovery/[uuid:id]/[*:token]',
        'GET /[locale:locale]?/signup',
        'GET /api/billing/plans',
        'GET /api/billing/plans/[uuid:id]',
        'GET /api/billing/plans/[uuid:id]/tax-estimate',
        'GET /api/billing/plans/count',
        'GET /invitations/[a:token]',
        'GET /auth/[*:provider]',
        'GET /health',
        'GET /health/live',
        'GET /health/ready',
        'GET /health/version',
        'GET /healthz',
        'GET /oauth/start/[*:provider]',
        'GET /payment-callback/[uuid:oid]/[:gateway]',
        'GET /policies/[privacy|refund|terms|tos|legal|dpa:policy]',
        'GET /verification/email/[uuid:id]/[*:token]',
        'POST /api/agent/pair',
        // The media worker of the platform: its own token, 404 for anyone else (MediaWorkerJobsTest).
        'POST /api/media-worker/jobs/next',
        'POST /api/media-worker/jobs/[uuid:id]/uploads',
        'POST /api/media-worker/jobs/[uuid:id]/[complete|fail:result]',
        // The film studio of the platform: its own token, 404 for anyone else (FilmStudioTest).
        'POST /api/film-studio/jobs/[next|waiting:ask]',
        'POST /api/film-studio/jobs/[uuid:id]/[complete|fail:result]',
        'POST /api/film-studio/jobs/[uuid:id]/image',
        'POST /api/film-studio/jobs/[uuid:id]/[plan|progress:what]',
        // A page of a guide for the worker's Chromium: only by its signed link, 404 otherwise (GuideRenderTest).
        'GET /render/[uuid:id]/[:page]',
        // The public check of a certificate: valid or revoked, the name, the course, the date (CertificatesTest).
        'GET /verifier',
        'GET /verifier/[*:code]',
        // The product pages of the public site: no data, the page drawn by React (ProductPageRequestHandler).
        'GET /[locale:locale]?/produit/[agents-live|sop-studio|capsules|formations|apprenants:slug]',
        'GET /[locale:locale]?/solutions/[integration|rh-qualite|erp-comptabilite|ventes:slug]',
        'GET /[locale:locale]?/[aide|guides|nouveautes|webinaires:section]',
        'GET /[locale:locale]?/[aide|guides:section]/[:slug]',
        // The public shop window: only the courses put online, their lessons open to all (MarketTest).
        'GET /[locale:locale]?/formations',
        'GET /[locale:locale]?/formations/[uuid:id]',
        'GET /api/market',
        'GET /api/market/courses/[uuid:lid]',
        'GET /api/market/courses/[uuid:lid]/logo',
        'GET /api/market/courses/[uuid:lid]/reviews',
        'GET /api/market/cards',
        // « Signaler cette formation », open to every visitor: a course on sale only, 5 an hour (PlatformModerationTest).
        'POST /api/market/courses/[uuid:lid]/report',
        'GET /[locale:locale]?/formations/panier',
        'GET /[locale:locale]?/formations/inscription',
        'GET /[locale:locale]?/formations/mes-achats',
        'GET /[locale:locale]?/formations/mes-achats/[uuid:workspace]/[uuid:course]',
        // The way back from Paystack: the purchase read from Paystack, nothing from the URL (PurchasePaymentTest).
        'GET /purchase-callback/[uuid:id]',
        'GET /api/market/courses/[uuid:lid]/media/[uuid:mid]',
        'GET /api/market/courses/[uuid:lid]/media/[uuid:mid]/hls/[:name]',
        'GET /api/market/courses/[uuid:lid]/media/[uuid:mid]/[key|subtitles|guide:part]',
        'GET /api/market/courses/[uuid:lid]/course-files/[uuid:zid]/content',
        'GET /api/market/courses/[uuid:lid]/course-files/[uuid:zid]/hls/[:name]',
        'GET /api/market/courses/[uuid:lid]/course-files/[uuid:zid]/key',
        'POST /api/auth/basic',
        'POST /api/auth/two-factor',
        'POST /api/auth/invitation',
        'POST /api/auth/invitation/signup',
        'POST /api/auth/recovery',
        'POST /api/auth/recovery/[uuid:id]',
        'POST /api/auth/signup',
        'POST /logout',
        'POST /payment-callback/[uuid:oid]/[:gateway]',
        'POST /security/csp-report',
        'POST /webhooks/[:gateway]',
        // The public page of a webinar and its live room (lot 10): reached by the slug of a published webinar, with no account.
        // Cross-tenant isolation of all public webinar & live room routes is verified in PublicWebinarIsolationTest (lot 11, PR 11.1).
        'GET /w/[:slug]',
        'GET /w/[:slug]/live',
        'GET /api/public/webinars/[:slug]',
        'POST /api/public/webinars/[:slug]/register',
        'GET /api/public/webinars/[:slug]/ics',
        'POST /api/public/webinars/[:slug]/cta-click',
        'POST /api/public/webinars/[:slug]/event',
        'GET /api/public/webinars/[:slug]/logo',
        'GET /api/public/webinars/[:slug]/live/state',
        'GET /api/public/webinars/[:slug]/live/deck.pdf',
        'GET /api/public/webinars/[:slug]/live/audio',
        'POST /api/public/webinars/[:slug]/live/sync',
        'POST /api/public/webinars/[:slug]/live/questions',
        'POST /api/public/webinars/[:slug]/live/questions/[uuid:qid]/upvote',
        'POST /api/public/webinars/[:slug]/live/questions/answer-next',
        'POST /api/public/webinars/[:slug]/live/session',
        // Crédit unifié, PR 3d: a live voice's signal; its secret id names the call and its company.
        'POST /api/voice/[uuid:vid]',
        'POST /api/public/webinars/[:slug]/live/tools',
        'POST /api/public/webinars/[:slug]/live/turns',
        'POST /api/public/webinars/[:slug]/live/polls/[uuid:sid]/vote',
        'POST /api/public/webinars/[:slug]/live/component-polls/vote',
        'POST /api/public/webinars/[:slug]/live/browser/start',
        'POST /api/public/webinars/[:slug]/live/browser/close',
        'GET /embed/demo.js',
        // robots.txt and the sitemap of the public pages (SeoFilesRequestHandler).
        'GET /robots.txt',
        'GET /sitemap.xml',
        // The RSS feeds of the guides and of the news (#335): only the published articles of the site.
        'GET /guides/rss.xml',
        'GET /nouveautes/rss.xml',
        'GET /rss.xml',
        'GET /feed.xml',
        // The showcase between its pages (#339): the published articles and the listed webinars, no workspace.
        'GET /api/public/resources',
        // The contact page and its form: a message by e-mail, nothing of a company (ContactRequestHandler).
        'GET /[locale:locale]?/[contact|tarifs|securite:page]',
        // The prices of the active plans, for the public site (PublicPricingRequestHandler).
        'GET /api/public/pricing',
        'POST /api/contact',
        // The relay of the live rooms, a container of the platform: its own secret (X-Webinar-Relay-Secret), 403 for anyone else.
        'POST /api/internal/webinar-relay/room-config',
        'POST /api/internal/webinar-relay/session',
        'POST /api/internal/webinar-relay/tools',
        'POST /api/internal/webinar-relay/turn',
        'POST /api/internal/webinar-relay/moderate',
    ];

    private Company $a;
    private Company $b;
    private WorkstationEntity $stationB;
    private TrainingRequestEntity $requestB;
    private AgentRunEntity $runB;
    private ConversationEntity $conversationB;

    private ConversationToolCallEntity $callB;

    private ConversationFolderEntity $folderB;

    private ConversationMessageEntity $answerB;

    /** The token of a workstation of A. */
    private string $tokenA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->company('alpha');
        $this->b = $this->company('beta');

        $stationA = new WorkstationEntity($this->a->workspace, new Name('Poste alpha'));
        $this->tokenA = (string) $stationA->getToken();
        $this->stationB = new WorkstationEntity($this->b->workspace, new Name('Poste beta'));
        $this->requestB = new TrainingRequestEntity($this->b->workspace, $this->b->creator, 'Demande beta');
        $this->runB = new AgentRunEntity($this->stationB, $this->requestB, AgentRunKind::EXPLORATION);
        $this->em()->persist($stationA);
        $this->em()->persist($this->stationB);
        $this->em()->persist($this->requestB);
        $this->em()->persist($this->runB);
        // A thread of B with a call waiting for its click.
        $this->folderB = new ConversationFolderEntity($this->b->workspace, $this->b->creator, 'Dossier beta');
        $this->em()->persist($this->folderB);
        $this->conversationB = new ConversationEntity($this->b->workspace, $this->b->creator, 'Fil beta');
        $this->conversationB->moveTo($this->folderB);
        $this->answerB = $answerB = new ConversationMessageEntity($this->conversationB, 1, MessageRole::ASSISTANT, [
            ['type' => 'tool_use', 'id' => 'toolu_beta', 'name' => 'start_recording', 'input' => []],
        ]);
        $this->callB = new ConversationToolCallEntity($answerB, 'toolu_beta', 'start_recording', [], true);
        $this->em()->persist($this->conversationB);
        $this->em()->persist($answerB);
        $this->em()->persist($this->callB);
        // Pending work of B, what a request for the next one could show.
        $this->em()->persist(new TrainingRequestEntity($this->b->workspace, $this->b->creator, 'Demande beta en attente'));
        $this->em()->flush();

        $this->digestOfB = $this->digest();
    }

    public function testEveryRouteIsClassified(): void
    {
        $routes = self::routes();
        $listed = [
            ...self::IN_PATH,
            ...self::IN_HEADER,
            ...self::IN_BODY,
            ...self::OWN,
            ...self::OUTSIDE,
            ...self::AGENT,
        ];
        $open = array_filter($routes, static fn(string $route): bool => !self::isAdmin($route));

        self::assertSame([], array_values(array_diff($open, $listed)), 'New route: say what it is in this test.');
        self::assertSame([], array_values(array_diff($listed, $open)), 'Route gone: remove it from this test.');
        self::assertSame(count($listed), count(array_unique($listed)));
    }

    /** @dataProvider inPathRoutes */
    public function testAResourceOfAnotherCompanyInThePathIsRefused(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $this->assertRefusedAndUntouched($this->request(
            $method,
            $this->targetB($path),
            $this->a->owner,
            [
                'name' => 'Pris',
                'email' => 'pirate@alpha.test',
                'role' => 'learner',
                'user_id' => (string) $this->b->learner->getId(),
                'prompt' => 'Pris',
                'software' => 'word',
                'decision' => 'validated',
            ],
        ), $route);
    }

    /** @dataProvider agentRoutes */
    public function testTheTokenOfACompanyReachesNothingOfAnother(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $targetPath = str_replace(['[uuid:id]', '[i:step]'], [(string) $this->runB->getId(), '1'], $path);
        if ($targetPath === '/api/agent/stream') {
            $targetPath .= '?wait=0';
        }
        $response = $this->request(
            $method,
            $targetPath,
            null,
            [
                'request_id' => (string) $this->requestB->getId(),
                'status' => 'failed',
                'scenario' => ['pris' => true],
                'model' => 'claude-haiku-5-5',
                'messages' => [],
            ],
            ['Authorization' => "Bearer {$this->tokenA}", 'X-Workspace-Id' => $this->b->id()],
        );

        // The heartbeat says that the workstation of the token is alive: like a GET of the workstation itself, it answers for A only.
        if (str_starts_with($method, 'GET') || $route === 'POST /api/agent/heartbeat') {
            // A run of B in the path is not found; a route of the workstation itself answers for A only.
            self::assertContains($response->getStatusCode(), str_contains($path, '[uuid:id]') ? [404] : [200, 204], $route . ': ' . $response->getBody());
            $this->assertNothingOfB($response, $route);
            $this->assertBIsUntouched($route);

            return;
        }

        $this->assertRefusedAndUntouched($response, $route);
    }

    /** @dataProvider agentRoutes */
    public function testAUserReachesNoAgentRoute(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request($method, str_replace(['[uuid:id]', '[i:step]'], [(string) $this->runB->getId(), '1'], $path), $this->b->owner);

        self::assertSame(401, $response->getStatusCode(), $route);
        $this->assertBIsUntouched($route);
    }

    /** @dataProvider userRoutes */
    public function testAWorkstationTokenReachesNoUserRoute(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request(
            $method,
            self::fill($path, $this->a->id()),
            null,
            ['name' => 'Pris'],
            ['Authorization' => "Bearer {$this->tokenA}", 'X-Workspace-Id' => $this->a->id()],
        );

        self::assertContains($response->getStatusCode(), [302, 401], $route . ': ' . $response->getBody());
        if ($response->getStatusCode() === 302) {
            self::assertStringStartsWith('/login', $response->getHeaderLine('Location'), $route);
        }
    }

    public function testAWorkstationOfAnotherCompanyInsideOnesOwnPathIsRefused(): void
    {
        $path = "/api/workspaces/{$this->a->id()}/workstations/{$this->stationB->getId()}";

        $this->assertRefusedAndUntouched($this->request('DELETE', $path, $this->a->owner), $path);
    }

    public function testADecisionOnARequestOfAnotherCompanyInsideOnesOwnPathIsRefused(): void
    {
        $path = "/api/workspaces/{$this->a->id()}/training-requests/{$this->requestB->getId()}";

        $this->assertRefusedAndUntouched($this->request('PATCH', $path, $this->a->owner, ['decision' => 'validated']), $path);
    }

    public function testTheListsShowOnlyOnesOwnCompany(): void
    {
        $workstations = $this->request('GET', "/api/workspaces/{$this->a->id()}/workstations", $this->a->owner);
        $requests = $this->request('GET', "/api/workspaces/{$this->a->id()}/training-requests", $this->a->owner);

        self::assertSame(['Poste alpha'], array_column($this->json($workstations)['data'], 'name'));
        self::assertSame([], $this->json($requests)['data']);
    }

    /** @dataProvider inHeaderRoutes */
    public function testAnotherCompanyInTheHeaderIsRefused(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $this->assertRefusedAndUntouched(
            $this->request($method, $path, $this->a->owner, ['id' => Uuid::uuid4()->toString()], ['X-Workspace-Id' => $this->b->id()]),
            $route,
        );
    }

    /** @dataProvider inBodyRoutes */
    public function testAnotherCompanyInTheBodyIsRefused(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $this->assertRefusedAndUntouched(
            $this->request($method, $path, $this->a->owner, ['id' => $this->b->id(), 'token' => $this->b->invitationToken]),
            $route,
        );
    }

    /** @dataProvider ownRoutes */
    public function testARouteAboutTheCallerShowsNothingOfAnotherCompany(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request(
            $method,
            self::fill($path, Uuid::uuid4()->toString()),
            $this->a->owner,
            $method === 'GET' ? [] : ['name' => 'Autre', 'email' => 'nouvelle@alpha.test'],
            ['X-Workspace-Id' => $this->b->id()],
        );

        self::assertLessThan(500, $response->getStatusCode(), $route . ': ' . $response->getBody());
        $this->assertNothingOfB($response, $route);
        $this->assertBIsUntouched($route);
    }

    /** @dataProvider adminRoutes */
    public function testTheAdministrationIsClosedToACustomer(string $route): void
    {
        [$method, $path] = explode(' ', $route, 2);

        $response = $this->request($method, self::fill($path, $this->b->id()), $this->a->owner);

        self::assertContains($response->getStatusCode(), [302, 401, 403, 404], $route);
        if ($response->getStatusCode() === 302) {
            self::assertSame('/app', $response->getHeaderLine('Location'), $route);
        }
        $this->assertNothingOfB($response, $route);
        $this->assertBIsUntouched($route);
    }

    /**
     * The path is the attacker's own company, the object inside it is B's.
     *
     * @dataProvider crossedResources
     * @param callable(Company,Company):array{0:string,1:string,2:array<string,string>} $request
     */
    public function testAResourceOfAnotherCompanyInsideOnesOwnPathIsRefused(callable $request): void
    {
        [$method, $path, $body] = $request($this->a, $this->b);

        $this->assertRefusedAndUntouched($this->request($method, $path, $this->a->owner, $body), $path);
    }

    /** @return iterable<string,array{callable}> */
    public static function crossedResources(): iterable
    {
        yield 'invitation of B' => [static fn(Company $a, Company $b): array => [
            'DELETE', "/api/workspaces/{$a->id()}/invitations/{$b->invitation->getId()}", [],
        ]];
        yield 'renaming a team of B' => [static fn(Company $a, Company $b): array => [
            'PATCH', "/api/workspaces/{$a->id()}/teams/{$b->team->getId()}", ['name' => 'Prise'],
        ]];
        yield 'deleting a team of B' => [static fn(Company $a, Company $b): array => [
            'DELETE', "/api/workspaces/{$a->id()}/teams/{$b->team->getId()}", [],
        ]];
        yield 'adding to a team of B' => [static fn(Company $a, Company $b): array => [
            'POST', "/api/workspaces/{$a->id()}/teams/{$b->team->getId()}/members", ['user_id' => (string) $a->owner->getId()],
        ]];
        yield 'a member of B in a team of A' => [static fn(Company $a, Company $b): array => [
            'POST', "/api/workspaces/{$a->id()}/teams/{$a->team->getId()}/members", ['user_id' => (string) $b->learner->getId()],
        ]];
        yield 'removing a member of B' => [static fn(Company $a, Company $b): array => [
            'DELETE', "/api/workspaces/{$a->id()}/users/{$b->learner->getId()}", [],
        ]];
        yield 'changing the role of a member of B' => [static fn(Company $a, Company $b): array => [
            'PATCH', "/api/workspaces/{$a->id()}/users/{$b->learner->getId()}", ['role' => 'admin'],
        ]];
        yield 'giving A to a member of B' => [static fn(Company $a, Company $b): array => [
            'PATCH', "/api/workspaces/{$a->id()}", ['owner_id' => (string) $b->owner->getId()],
        ]];
    }

    public function testBelongingToTwoCompaniesGivesTheRightsOfEachInEach(): void
    {
        $this->b->workspace->addUser($this->a->owner, WorkspaceMembershipRole::LEARNER);
        $this->em()->flush();
        $inB = ['X-Workspace-Id' => $this->b->id()];

        self::assertSame(200, $this->request('GET', '/api/workspaces/' . $this->b->id(), $this->a->owner)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/billing/orders', $this->a->owner, headers: $inB)->getStatusCode());
        self::assertSame(403, $this->request('DELETE', '/api/workspaces/' . $this->b->id(), $this->a->owner)->getStatusCode());

        $orders = $this->json($this->request('GET', '/api/billing/orders', $this->a->owner))['data'];
        self::assertSame([(string) $this->a->order->getId()], array_column($orders, 'id'));
    }

    public function testADepartureClosesTheCompanyAtOnce(): void
    {
        $inB = ['X-Workspace-Id' => $this->b->id()];
        $learner = $this->b->learner;
        self::assertSame(200, $this->request('GET', '/api/workspaces/' . $this->b->id(), $learner)->getStatusCode());
        self::assertSame(200, $this->request('DELETE', "/api/workspaces/{$this->b->id()}/users/{$learner->getId()}", $this->b->owner)->getStatusCode());

        self::assertSame(404, $this->request('GET', '/api/workspaces/' . $this->b->id(), $learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', '/api/billing/orders', $learner, headers: $inB)->getStatusCode());

        $status = $this->connection()->fetchOne(
            'SELECT status FROM workspace_membership WHERE workspace_id = ? AND user_id = ?',
            [$this->b->workspace->getId()->getValue()->getBytes(), $learner->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        self::assertSame('revoked', $status, 'A departure keeps its history (C2).');
    }

    /** @return iterable<string,array{string}> */
    public static function inPathRoutes(): iterable
    {
        return self::cases(self::IN_PATH);
    }

    /** @return iterable<string,array{string}> */
    public static function inHeaderRoutes(): iterable
    {
        return self::cases(self::IN_HEADER);
    }

    /** @return iterable<string,array{string}> */
    public static function inBodyRoutes(): iterable
    {
        return self::cases(self::IN_BODY);
    }

    /** @return iterable<string,array{string}> */
    public static function ownRoutes(): iterable
    {
        return self::cases(self::OWN);
    }

    /** @return iterable<string,array{string}> */
    public static function agentRoutes(): iterable
    {
        return self::cases(self::AGENT);
    }

    /** @return iterable<string,array{string}> */
    public static function userRoutes(): iterable
    {
        return self::cases([
            ...self::IN_PATH,
            ...self::IN_HEADER,
            ...self::IN_BODY,
            ...self::OWN,
            ...array_filter(self::routes(), self::isAdmin(...)),
        ]);
    }

    /** @return iterable<string,array{string}> */
    public static function adminRoutes(): iterable
    {
        return self::cases(array_filter(self::routes(), self::isAdmin(...)));
    }

    /**
     * @param array<string> $routes
     * @return iterable<string,array{string}>
     */
    private static function cases(array $routes): iterable
    {
        foreach ($routes as $route) {
            yield $route => [$route];
        }
    }

    /** @return list<string> */
    private static function routes(): array
    {
        $routes = [];
        foreach (Application::make(AttributeMapper::class) as $map) {
            $routes[] = $map->method->value . ' ' . $map->path;
        }

        return $routes;
    }

    private static function isAdmin(string $route): bool
    {
        return preg_match('~\A[A-Z]+ /admin(/|\z)~', $route) === 1;
    }

    /** The first alternative of each parameter, any uuid for the uuids. */
    private static function fill(string $path, string $uuid): string
    {
        $path = str_replace('[uuid:id]', $uuid, $path);
        $path = (string) preg_replace('~\[uuid:\w+\]~', $uuid, $path);
        $path = (string) preg_replace('~/\[[^\]]*\]\?~', '', $path);
        $path = (string) preg_replace('~\[reject:\w+\]~', 'reject', $path);
        $path = (string) preg_replace('~\[a:\w+\]~', 'abc', $path);
        $path = (string) preg_replace('~\[i:\w+\]~', '1', $path);
        $path = (string) preg_replace_callback(
            '~\[([a-z-]+)(\|[^:\]]*)?(:\w+)?\]~',
            static fn(array $match): string => $match[1],
            $path,
        );

        return $path;
    }

    private function targetB(string $path): string
    {
        return strtr($path, [
            '[uuid:wid]/invitations/[uuid:id]' => $this->b->id() . '/invitations/' . $this->b->invitation->getId(),
            '[uuid:id]' => $this->b->id(),
            '[uuid:tid]' => (string) $this->b->team->getId(),
            '[uuid:uid]' => (string) $this->b->learner->getId(),
            '[uuid:sid]' => (string) $this->stationB->getId(),
            '[uuid:rid]' => (string) $this->requestB->getId(),
            // A software or a category: company B has none, the workspace answers before it is looked for.
            '[uuid:hid]' => (string) $this->b->team->getId(),
            // A course, a section, a lesson: the same, company B has none.
            '[uuid:kid]' => (string) $this->b->team->getId(),
            '[uuid:nid]' => (string) $this->b->team->getId(),
            '[uuid:lid]' => (string) $this->b->team->getId(),
            // A resource of a lesson, a file of a course, a piece of one: none in company B either.
            '[uuid:xid]' => (string) $this->b->team->getId(),
            '[uuid:zid]' => (string) $this->b->team->getId(),
            '[i:part]' => '1',
            '[a:software]' => 'word',
            '[uuid:cid]' => (string) $this->conversationB->getId(),
            '[uuid:call]' => (string) $this->callB->getId(),
            '[uuid:fid]' => (string) $this->folderB->getId(),
            '[uuid:mid]' => (string) $this->answerB->getId(),
            // A webinar, a question of its room: company B has none.
            '[uuid:wid]' => (string) $this->b->team->getId(),
            '[uuid:qid]' => (string) $this->b->team->getId(),
            '[:toolkit]' => 'gmail',
            '[*:asset]' => 'image.png',
            '[*:capture]' => 'capture.png',
            '[key|subtitles|guide|slides|steps|clips|download:part]' => 'key',
            '[:fid]' => 'file_1',
            // An answer, a document, a registration, a version: none in company B either.
            '[uuid:aid]' => (string) $this->b->team->getId(),
            '[uuid:did]' => (string) $this->b->team->getId(),
            '[uuid:regId]' => (string) $this->b->team->getId(),
            '[i:ver]' => '1',
        ]);
    }

    private function assertRefusedAndUntouched(ResponseInterface $response, string $route): void
    {
        self::assertContains($response->getStatusCode(), [403, 404], $route . ': ' . $response->getBody());
        $this->assertNothingOfB($response, $route);
        $this->assertBIsUntouched($route);
    }

    private function assertNothingOfB(ResponseInterface $response, string $route): void
    {
        $body = (string) $response->getBody();
        foreach (
            [
                $this->b->workspace->getName()->value,
                $this->b->team->getName()->value,
                $this->b->owner->getEmail()->value,
                $this->b->invitation->getEmail()->value,
                $this->b->id(),
                (string) $this->b->team->getId(),
                (string) $this->b->order->getId(),
                (string) $this->b->subscription->getId(),
                (string) $this->b->invitation->getId(),
                'Poste beta',
                'Demande beta',
                (string) $this->stationB->getId(),
                (string) $this->requestB->getId(),
                (string) $this->runB->getId(),
                'Fil beta',
                'toolu_beta',
                'Dossier beta',
            ] as $secret
        ) {
            self::assertStringNotContainsString($secret, $body, $route);
        }
    }

    private function assertBIsUntouched(string $route): void
    {
        self::assertSame($this->digestOfB, $this->digest(), $route);
    }

    private string $digestOfB;

    /** Every row of B, as MySQL holds it. */
    private function digest(): string
    {
        $id = $this->b->workspace->getId()->getValue()->getBytes();
        $rows = [];
        $tables = [
            'workspace_membership', 'workspace_invitation', 'team', 'team_membership', 'subscription', '`order`', 'workspace_usage', 'file',
            'workstation', 'workstation_pairing_code', 'training_request', 'agent_run', 'agent_forbidden_actions',
            'conversation_folder', 'conversation', 'conversation_message', 'conversation_tool_call', 'conversation_event', 'conversation_attachment', 'conversation_work',
            'conversation_document', 'conversation_document_version', 'media_asset', 'tutorial', 'software', 'category', 'course', 'course_section', 'lesson', 'course_file', 'lesson_resource', 'enrollment', 'lesson_progress', 'lesson_note', 'quiz', 'quiz_question', 'quiz_attempt', 'learning_path', 'learning_path_item', 'assignment', 'assignment_notice', 'notification', 'quiz_attempt_grant', 'reminder_rule', 'reminder_log', 'certificate_template', 'certificate', 'course_announcement', 'course_question', 'course_answer', 'course_review', 'content_report', 'moderation_log', 'listing', 'purchase_item', 'listing_coupon', 'payout', 'payout_account',
        ];
        foreach ($tables as $table) {
            $rows[$table] = $this->connection()->fetchAllAssociative(
                "SELECT * FROM $table WHERE workspace_id = ?" . match ($table) {
                    'workspace_usage', 'reminder_rule', 'certificate_template', 'payout_account' => '',
                    'conversation_event' => ' ORDER BY seq',
                    default => ' ORDER BY id',
                },
                [$id],
                [ParameterType::BINARY],
            );
        }
        $rows['workspace'] = $this->connection()->fetchAllAssociative(
            'SELECT * FROM workspace WHERE id = ?',
            [$id],
            [ParameterType::BINARY],
        );

        return md5(serialize($rows));
    }
}
