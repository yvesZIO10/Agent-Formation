<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseStatus;
use Learning\Domain\Entities\LearningPathEntity;

/**
 * Server-side security & confirmation policy for the general app API tool (PR 5, criterion 14).
 *
 * Neither Claude nor any text read from a screen or document can weaken these rules:
 * 1. Hard-blocked routes (auth, machine agents, credentials, self-confirmation, HLS keys, other workspaces)
 *    are ALWAYS refused.
 * 2. Read-only GET requests run directly without a click.
 * 3. Every DELETE and every irreversible or outbound mutation (delete, publish, list for sale,
 *    send to learners, invite, pay, refund, admin writes, security settings) requires a creator click.
 * 4. Fail-safe default: any write route NOT explicitly listed as safe & reversible requires a click.
 */
final class AppApiPolicy
{
    public const ALLOWED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * @return array{method: string, path: string, query: array<string,mixed>, error: ?string}
     */
    public static function normalize(string $method, string $rawPath, string $workspaceId, array $query = []): array
    {
        $method = strtoupper(trim($method));
        if (!in_array($method, self::ALLOWED_METHODS, true)) {
            return [
                'method' => $method,
                'path' => '',
                'query' => [],
                'error' => 'Méthode HTTP non supportée. Utilise GET, POST, PUT, PATCH ou DELETE.',
            ];
        }

        $rawPath = trim($rawPath);
        if ($rawPath === '' || str_contains($rawPath, "\0") || str_contains($rawPath, '\\')) {
            return ['method' => $method, 'path' => '', 'query' => [], 'error' => 'Chemin d\'API invalide.'];
        }
        if (str_contains($rawPath, '://')) {
            return ['method' => $method, 'path' => '', 'query' => [], 'error' => 'Seuls les chemins relatifs de l\'application (/api/... ou /admin/api/...) sont autorisés.'];
        }

        // Split inline query string cleanly if Claude appended ?foo=bar to path.
        $qPos = strpos($rawPath, '?');
        if ($qPos !== false) {
            $inlineQuery = substr($rawPath, $qPos + 1);
            $rawPath = substr($rawPath, 0, $qPos);
            if ($inlineQuery !== '') {
                parse_str($inlineQuery, $parsedInline);
                $query = $parsedInline + $query;
            }
        }

        // Expand ergonomic {workspace} placeholder to the current conversation's workspace UUID.
        $rawPath = str_replace(['{workspace}', '{workspace_id}', '[uuid:id]'], $workspaceId, $rawPath);

        // Reject encoded traversal or encoded slashes before checking segments.
        if (preg_match('/%(2e|2f|5c|00)/i', $rawPath) === 1 || str_contains($rawPath, '//') || str_contains($rawPath, '..')) {
            return ['method' => $method, 'path' => '', 'query' => [], 'error' => 'Chemin d\'API invalide.'];
        }

        if (!str_starts_with($rawPath, '/')) {
            $rawPath = '/' . $rawPath;
        }
        $normalized = rtrim($rawPath, '/');
        if ($normalized === '') {
            return ['method' => $method, 'path' => '', 'query' => [], 'error' => 'Chemin d\'API invalide.'];
        }

        if (
            $normalized !== '/api' && !str_starts_with($normalized, '/api/')
            && $normalized !== '/admin/api' && !str_starts_with($normalized, '/admin/api/')
        ) {
            return ['method' => $method, 'path' => '', 'query' => [], 'error' => 'Seules les routes /api/... et /admin/api/... peuvent être appelées.'];
        }

        return ['method' => $method, 'path' => $normalized, 'query' => $query, 'error' => null];
    }

    /**
     * Returns a French refusal message if the route is hard-blocked, or null if callable.
     */
    public static function blockReason(string $method, string $path, string $workspaceId): ?string
    {
        $lower = strtolower($path);

        // 1. Anonymous auth, desktop agent protocol, media-worker protocol.
        if (
            self::under($lower, '/api/auth')
            || self::under($lower, '/api/agent')
            || self::under($lower, '/api/media-worker')
        ) {
            return 'Cette route interne ou d\'authentification n\'est pas accessible à l\'assistant.';
        }

        // 2. Credential takeover / permanent API key exfiltration.
        if (
            self::under($lower, '/api/account/password')
            || self::under($lower, '/api/account/email')
            || self::under($lower, '/api/account/rest-api-keys')
        ) {
            return 'Les identifiants, mots de passe et clés API ne peuvent pas être modifiés ou lus par l\'assistant.';
        }

        // 3. Criterion 14 & recursion guard: never self-confirm a tool call, never inject messages/turns/SSE.
        if (preg_match('#^/api/workspaces/' . self::UUID . '/conversations/' . self::UUID . '/(tool-calls|messages|regenerate|stop|assist|events|voice)(/|$)#i', $lower) === 1) {
            return 'L\'assistant ne peut pas manipuler directement les tours, les messages ni confirmer ses propres cartes d\'action.';
        }
        if (preg_match('#^/api/workspaces/' . self::UUID . '/conversations/transcriptions(/|$)#i', $lower) === 1) {
            return 'La transcription audio brute passe par le micro de l\'interface.';
        }

        // 4. HLS encryption keys & raw video segment streams (avoid secret/binary leakage).
        if (preg_match('#/(hls/[^/]+|key)$#i', $lower) === 1) {
            return 'Les flux vidéo chiffrés et clés de lecture ne sont pas accessibles via cet outil.';
        }

        // 5. Cross-workspace guard: a thread acts strictly inside its own workspace.
        if (preg_match('#^/api/workspaces/(' . self::UUID . ')(/|$)#i', $lower, $m) === 1) {
            if (strtolower($m[1]) !== strtolower($workspaceId)) {
                return 'L\'assistant ne peut agir que dans l\'entreprise de cette conversation.';
            }
        }

        return null;
    }

    /**
     * Criterion 14: whether this API call MUST wait for an explicit creator click on a confirmation card.
     *
     * @param array<string,mixed> $body
     */
    public static function needsConfirmation(
        string $method,
        string $path,
        array $body = [],
        ?CourseEntity $course = null,
        ?LearningPathEntity $learningPath = null,
    ): bool {
        $method = strtoupper($method);
        $lower = strtolower($path);

        // Read-only calls never require a click.
        if ($method === 'GET' || $method === 'HEAD') {
            return false;
        }

        // Every DELETE is destructive/irreversible -> always click.
        if ($method === 'DELETE') {
            return true;
        }

        // Every platform admin write affects the whole platform -> always click.
        if (self::under($lower, '/admin/api')) {
            return true;
        }

        // Strict allowlist of internal, reversible, non-outbound write routes.
        // Everything not explicitly allowed below defaults to TRUE (click required).
        $w = self::UUID;

        // Account profile (name, language) & workspace switcher.
        if (in_array($method, ['PUT', 'POST'], true) && in_array($lower, ['/api/account', '/api/account/workspace'], true)) {
            return false;
        }

        // Market basket (reversible draft before checkout; checkout/purchases is NOT allowed here).
        if ($method === 'PUT' && $lower === '/api/market/basket') {
            return false;
        }

        // Workspace-scoped safe & reversible writes.
        if (!preg_match('#^/api/workspaces/' . $w . '(/.*)?$#i', $lower, $wm)) {
            return true;
        }
        $sub = $wm[1] ?? '';

        // Update workspace name/profile.
        if ($sub === '' && in_array($method, ['PATCH', 'POST'], true)) {
            return false;
        }

        // Teams: create, rename, add existing member, mark team lead (DELETE member/team requires click).
        if ($method === 'POST' && $sub === '/teams') {
            return false;
        }
        if ($method === 'PATCH' && preg_match('#^/teams/' . $w . '$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'POST' && preg_match('#^/teams/' . $w . '/members$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'PUT' && preg_match('#^/teams/' . $w . '/members/' . $w . '/lead$#i', $sub) === 1) {
            return false;
        }

        // Library headings, categories, software tags, media layouts.
        if ($method === 'POST' && $sub === '/categories') {
            return false;
        }
        if ($method === 'PATCH' && preg_match('#^/(categories|software|library)/' . $w . '$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'PUT' && preg_match('#^/media/' . $w . '/layouts$#i', $sub) === 1) {
            return false;
        }

        // Conversation organization (folders, title, folder assignment, documents).
        if ($method === 'POST' && $sub === '/conversation-folders') {
            return false;
        }
        if ($method === 'PATCH' && preg_match('#^/(conversation-folders|conversations)/' . $w . '$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'POST' && preg_match('#^/conversations/' . $w . '/documents$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'PUT' && preg_match('#^/conversations/' . $w . '/documents/' . $w . '$#i', $sub) === 1) {
            return false;
        }

        // Workspace appearance, guide theme, assistant settings, certificate template (all reversible & internal).
        if ($method === 'PUT' && in_array($sub, ['/appearance', '/guide-theme', '/assistant/settings', '/certificates/template'], true)) {
            return false;
        }

        // Notifications read, unanswered learner questions triage, quiz extra attempt grants.
        if ($method === 'POST' && $sub === '/notifications/read') {
            return false;
        }
        if ($method === 'POST' && preg_match('#^/assistant/unanswered/(request|dismiss|reopen)$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'POST' && $sub === '/tracking/quiz-grants') {
            return false;
        }

        // Creating a draft training request (validation/recording via PATCH /training-requests/{rid} requires click).
        if ($method === 'POST' && $sub === '/training-requests') {
            return false;
        }

        // Learner personal notes & lesson progress.
        if ($method === 'POST' && preg_match('#^/catalogue/' . $w . '/lessons/' . $w . '/notes$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'PATCH' && preg_match('#^/catalogue/' . $w . '/notes/' . $w . '$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'PUT' && preg_match('#^/catalogue/' . $w . '/lessons/' . $w . '/progress$#i', $sub) === 1) {
            return false;
        }

        // Draft course authoring (publishing, archiving, or editing an ALREADY published course requires click!).
        if ($method === 'POST' && $sub === '/courses') {
            return false;
        }
        if ($method === 'POST' && preg_match('#^/courses/' . $w . '/duplicate$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'POST' && preg_match('#^/courses/' . $w . '/lessons/' . $w . '/quiz/check$#i', $sub) === 1) {
            return false;
        }
        if (
            ($method === 'PATCH' && preg_match('#^/courses/' . $w . '$#i', $sub) === 1)
            || ($method === 'PUT' && preg_match('#^/courses/' . $w . '/programme$#i', $sub) === 1)
            || ($method === 'POST' && preg_match('#^/courses/' . $w . '/sections$#i', $sub) === 1)
            || ($method === 'PATCH' && preg_match('#^/courses/' . $w . '/sections/' . $w . '$#i', $sub) === 1)
            || ($method === 'POST' && preg_match('#^/courses/' . $w . '/sections/' . $w . '/(lessons|quiz-draft)$#i', $sub) === 1)
            || ($method === 'PATCH' && preg_match('#^/courses/' . $w . '/lessons/' . $w . '$#i', $sub) === 1)
            || ($method === 'POST' && preg_match('#^/courses/' . $w . '/lessons/' . $w . '/resources$#i', $sub) === 1)
        ) {
            // Attempting to publish or archive via PATCH always requires a click.
            if (isset($body['status']) && is_string($body['status']) && in_array(strtolower($body['status']), ['published', 'archived'], true)) {
                return true;
            }
            // Modifying a course that is already published (or unknown) requires a click.
            if ($course === null || $course->getStatus() === CourseStatus::PUBLISHED) {
                return true;
            }

            return false;
        }

        // Draft learning paths (publishing, archiving, or editing a published path requires click!).
        if ($method === 'POST' && $sub === '/paths') {
            return false;
        }
        if (
            ($method === 'PATCH' && preg_match('#^/paths/' . $w . '$#i', $sub) === 1)
            || ($method === 'PUT' && preg_match('#^/paths/' . $w . '/courses$#i', $sub) === 1)
        ) {
            if (isset($body['status']) && is_string($body['status']) && in_array(strtolower($body['status']), ['published', 'archived'], true)) {
                return true;
            }
            if ($learningPath === null || $learningPath->getStatus() === CourseStatus::PUBLISHED) {
                return true;
            }

            return false;
        }

        // Fail-safe default: every other write requires a click (publish, sell, assign, announce, remind, invite, pay, refund, etc.).
        return true;
    }

    /**
     * Extracts course UUID if the path targets a specific workspace course.
     */
    public static function extractCourseId(string $path): ?string
    {
        if (preg_match('#^/api/workspaces/' . self::UUID . '/courses/(' . self::UUID . ')(/|$)#i', $path, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Extracts learning path UUID if the path targets a specific workspace path.
     */
    public static function extractLearningPathId(string $path): ?string
    {
        if (preg_match('#^/api/workspaces/' . self::UUID . '/paths/(' . self::UUID . ')(/|$)#i', $path, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Server-computed description for the confirmation card UI (never blindly trusts Claude's summary).
     *
     * @param array<string,mixed> $input
     * @return array{method: string, path: string, category: string, label: string, summary: ?string}
     */
    public static function describeFromInput(ConversationEntity $conversation, array $input): array
    {
        $wsId = (string) $conversation->getWorkspace()->getId();
        $norm = self::normalize((string) ($input['method'] ?? ''), (string) ($input['path'] ?? ''), $wsId);
        $method = $norm['method'];
        $path = $norm['path'] !== '' ? $norm['path'] : (string) ($input['path'] ?? '');
        $lower = strtolower($path);
        $body = is_array($input['body'] ?? null) ? $input['body'] : [];

        [$category, $label] = match (true) {
            $method === 'DELETE' => ['suppression', 'Suppression irréversible'],
            str_contains($lower, '/refunds') => ['remboursement', 'Remboursement'],
            str_contains($lower, '/billing/') || str_contains($lower, '/purchases') || str_contains($lower, '/payout') => ['paiement', 'Paiement ou facturation'],
            str_contains($lower, '/listing') => ['vente', 'Mise en vente / Marketplace'],
            str_contains($lower, '/invitations') => ['invitation', 'Invitation d\'un membre'],
            str_contains($lower, '/assignments') || str_contains($lower, '/announcements') || str_contains($lower, '/reminders') => ['envoi', 'Envoi aux salariés'],
            str_contains($lower, '/courses/') && (strtolower((string) ($body['status'] ?? '')) === 'published') => ['publication', 'Publication de formation'],
            str_contains($lower, '/paths/') && (strtolower((string) ($body['status'] ?? '')) === 'published') => ['publication', 'Publication de parcours'],
            str_contains($lower, '/courses/') || str_contains($lower, '/paths/') => ['publication', 'Modification d\'un contenu publié'],
            str_contains($lower, '/users/') => ['invitation', 'Modification des droits d\'un membre'],
            str_contains($lower, '/certificates/') => ['envoi', 'Modification d\'un certificat délivré'],
            str_contains($lower, '/training-requests/') => ['publication', 'Validation ou lancement de tournage'],
            self::under($lower, '/admin/api') => ['administration', 'Action d\'administration plateforme'],
            default => ['action', 'Action sensible dans l\'application'],
        };

        $summary = is_string($input['summary'] ?? null) && trim($input['summary']) !== ''
            ? mb_substr(trim($input['summary']), 0, 240)
            : null;

        return [
            'method' => $method,
            'path' => str_replace($wsId, '{workspace}', $path),
            'category' => $category,
            'label' => $label,
            'summary' => $summary,
        ];
    }

    /**
     * Checks if an AttributeMapper template path is exposed in list_app_endpoints.
     */
    public static function isDiscoverableTemplate(string $method, string $templatePath, bool $isAdmin): bool
    {
        $lower = strtolower($templatePath);
        if (!str_starts_with($lower, '/api/') && !str_starts_with($lower, '/admin/api/')) {
            return false;
        }
        if (str_starts_with($lower, '/admin/api/') && !$isAdmin) {
            return false;
        }

        // Replace router placeholders with a dummy UUID to test against blockReason().
        $sample = preg_replace('/\[[^\]]+\]/', '00000000-0000-0000-0000-000000000000', $templatePath) ?? $templatePath;

        return self::blockReason($method, $sample, '00000000-0000-0000-0000-000000000000') === null;
    }

    private static function under(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
