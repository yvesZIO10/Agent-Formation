<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;
use Learning\Domain\Entities\CourseEntity;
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

    /** What an action is about, in the words of the creator: the last part of its path that is here. The cards say it, and list_app_endpoints is searched by it. */
    private const LABELS = [
        'access' => 'Accès à un contenu',
        'account' => 'Votre compte',
        'agent-actions' => 'Journal de l\'agent',
        'agent-settings' => 'Réglages de l\'agent',
        'announcements' => 'Annonce',
        'answers' => 'Réponse à une question',
        'appearance' => 'Apparence et couleurs de l\'entreprise',
        'approvals' => 'Validation d\'une formation',
        'assignments' => 'Attribution',
        'assistant' => 'Assistant des apprenants',
        'audio-mode' => 'Son d\'un tutoriel',
        'audit-dossier.csv' => 'Dossier d\'audit',
        'audit-dossier.pdf' => 'Dossier d\'audit',
        'basket' => 'Panier',
        'billing' => 'Facturation, crédits et abonnement',
        'brand-kit' => 'Charte de l\'entreprise',
        'catalogue' => 'Formation suivie',
        'categories' => 'Catégorie',
        'certificates' => 'Attestation',
        'chrome-agent' => 'Chrome du créateur',
        'cloud-sessions' => 'Connexion d\'un site au navigateur cloud',
        'comments' => 'Commentaire',
        'composio' => 'Application branchée',
        'contact' => 'Message à l\'équipe DemoBox',
        'conversation-folders' => 'Dossier de conversations',
        'conversation-models' => 'Modèle de la discussion',
        'conversations' => 'Conversation',
        'copilot' => 'Copilote',
        'coupons' => 'Code promo',
        'credits' => 'Demande de crédits au propriétaire',
        'course-files' => 'Fichier d\'une formation',
        'courses' => 'Formation',
        'desktop-settings' => 'Réglages du copilote',
        'documents' => 'Document d\'une conversation',
        'domains' => 'Sites suivis par le copilote',
        'enrollment' => 'Inscription à une formation',
        'files' => 'Fichier',
        'film-styles' => 'Style de film',
        'folders' => 'Dossier de la base de connaissances',
        'forbidden-actions' => 'Gestes interdits à l\'agent',
        'gaps' => 'Question restée sans réponse',
        'guide-theme' => 'Thème et couleurs des guides',
        'image' => 'Image d\'une formation',
        'integrations' => 'Intégration',
        'invitations' => 'Invitation',
        'items' => 'Ressource de la base de connaissances',
        'knowledge' => 'Base de connaissances',
        'lead' => 'Responsable d\'une équipe',
        'lessons' => 'Leçon',
        'library' => 'Tutoriel',
        'logo' => 'Logo de l\'entreprise',
        'market' => 'Marketplace',
        'mcp-tokens' => 'Clé d\'accès',
        'media' => 'Tutoriel',
        'members' => 'Membre d\'une équipe',
        'memories' => 'Mémoire de l\'entreprise',
        'moderation' => 'Modération',
        'notes' => 'Note personnelle',
        'notifications' => 'Notification',
        'onboarding-rules' => 'Attribution automatique aux nouveaux salariés',
        'orders' => 'Commande',
        'pairing-codes' => 'Code pour relier un poste',
        'paths' => 'Parcours',
        'payout-account' => 'Compte de reversement des ventes',
        'plans' => 'Forfait',
        'pricing' => 'Tarifs',
        'privacy' => 'Confidentialité des vidéos',
        'purchases' => 'Achat',
        'questions' => 'Question',
        'registrations' => 'Inscription à un agent live',
        'reminders' => 'Relances aux salariés',
        'replays' => 'Contrôle d\'un tutoriel après une mise à jour',
        'report' => 'Signalement',
        'reports' => 'Signalement',
        'resources' => 'Fichier d\'une leçon',
        'reviews' => 'Avis sur une formation',
        'roleplay-attempts' => 'Mise en situation d\'un apprenant',
        'roles' => 'Rôle dans l\'entreprise',
        'sales' => 'Ventes',
        'scenario' => 'Scénario d\'un tutoriel',
        'schedules' => 'Rappel ou tâche',
        'scim' => 'Connexion des salariés à l\'entreprise',
        'seats' => 'Places de créateurs',
        'sections' => 'Section d\'une formation',
        'software' => 'Logiciel',
        'sop' => 'Procédure de l\'entreprise',
        'sops' => 'Procédure de l\'entreprise',
        'sso' => 'Connexion des salariés à l\'entreprise',
        'style-references' => 'Style de référence',
        'subscription' => 'Abonnement',
        'support-visits' => 'Visites du support',
        'teams' => 'Équipe',
        'templates' => 'Modèle de procédure',
        'tokens' => 'Clé d\'accès',
        'topup' => 'Achat de crédits',
        'tracking' => 'Suivi des apprenants et des équipes',
        'training-requests' => 'Demande de tutoriel',
        'two-factor' => 'Connexion en deux étapes',
        'unanswered' => 'Question restée sans réponse',
        'usage' => 'Crédits consommés',
        'users' => 'Membre de l\'entreprise',
        'value-report' => 'Rapport de valeur',
        'versions' => 'Version d\'un contenu',
        'visuals' => 'Visuels',
        'webinar-defaults' => 'Réglages des agents live',
        'webinars' => 'Agent live',
        'work' => 'Travaux en cours',
        'workstations' => 'Poste de l\'entreprise',
    ];

    /** What is read there, where the path does not say it. */
    private const READS = [
        'choices' => 'Personnes et équipes à qui attribuer, formations et parcours publiés, avec leurs identifiants',
        'roles' => 'Membres de l\'entreprise, équipes et rôles, avec leurs identifiants',
    ];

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
            || self::under($lower, '/api/oauth')
            || self::under($lower, '/api/agent')
            || self::under($lower, '/api/media-worker')
            || self::under($lower, '/api/film-studio')
            || self::under($lower, '/api/internal')
            || self::under($lower, '/api/copilot/ext')
        ) {
            return 'Cette route interne ou d\'authentification n\'est pas accessible à l\'assistant.';
        }

        // 2. Credential takeover / permanent API key exfiltration: a key made here would be read by the model and kept in the thread.
        if (
            self::under($lower, '/api/account/password')
            || self::under($lower, '/api/account/email')
            || self::under($lower, '/api/account/rest-api-keys')
            || (strtoupper($method) !== 'GET' && self::under($lower, '/api/account/two-factor'))
            || (strtoupper($method) === 'POST' && preg_match('#^/api/(copilot/tokens|workspaces/' . self::UUID . '/(mcp-tokens|scim/tokens))$#', $lower) === 1)
        ) {
            return 'Les identifiants, mots de passe et clés API ne peuvent pas être modifiés ou lus par l\'assistant.';
        }

        // 3. Criterion 14 & recursion guard: never self-confirm a tool call, never inject messages/turns/SSE.
        if (preg_match('#^/api/workspaces/' . self::UUID . '/conversations/' . self::UUID . '/(tool-calls|messages|regenerate|stop|pause|resume|seen|assist|events|voice)(/|$)#i', $lower) === 1) {
            return 'L\'assistant ne peut pas manipuler directement les tours, les messages ni confirmer ses propres cartes d\'action.';
        }
        if (preg_match('#^/api/(voice|workspaces/' . self::UUID . '/(conversations/transcriptions|assistant/transcriptions|assistant/voice|dictation))(/|$)#i', $lower) === 1) {
            return 'La voix passe par le micro de l\'interface.';
        }

        // What holds the agent is set by a person, never by the agent itself.
        if (strtoupper($method) !== 'GET' && preg_match('#^(/api/workspaces/' . self::UUID . '/agent-settings|/admin/api/agents/.+)$#i', $lower) === 1) {
            return 'La limite de crédits et l\'arrêt de l\'agent se règlent par une personne, dans Configuration, onglet Paramètres.';
        }

        // Its own tool looks at each gesture first, and asks for the one that engages the creator.
        if (preg_match('#^/api/workspaces/' . self::UUID . '/chrome-agent/commands(/|$)#i', $lower) === 1) {
            return 'Le Chrome du créateur se pilote avec chrome_browser.';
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

        // Update workspace name/address only: anything else in the body (owner_id…) waits for the click.
        if ($sub === '' && in_array($method, ['PATCH', 'POST'], true)) {
            return array_diff(array_keys($body), ['name', 'address']) !== [];
        }

        // Teams: create, rename, add existing member (marking a lead, who then follows the team, and DELETE require click).
        if ($method === 'POST' && $sub === '/teams') {
            return false;
        }
        if ($method === 'PATCH' && preg_match('#^/teams/' . $w . '$#i', $sub) === 1) {
            return false;
        }
        if ($method === 'POST' && preg_match('#^/teams/' . $w . '/members$#i', $sub) === 1) {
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
            if ($course === null || $course->getStatus() === CourseEntity::PUBLISHED) {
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
            if ($learningPath === null || $learningPath->getStatus() === LearningPathEntity::PUBLISHED) {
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
     * @return array{method: string, path: string, query: array<string,mixed>, category: string, label: string, summary: ?string}
     */
    public static function describeFromInput(ConversationEntity $conversation, array $input): array
    {
        $wsId = (string) $conversation->getWorkspace()->getId();
        $norm = self::normalize((string) ($input['method'] ?? ''), (string) ($input['path'] ?? ''), $wsId, is_array($input['query'] ?? null) ? $input['query'] : []);
        $method = $norm['method'];
        $path = $norm['path'] !== '' ? $norm['path'] : (string) ($input['path'] ?? '');
        $lower = strtolower($path);
        $body = is_array($input['body'] ?? null) ? $input['body'] : [];

        $kind = self::kind($lower);
        $changes = in_array($method, ['PUT', 'PATCH'], true) ? 'Modification · ' : '';
        [$category, $label] = match (true) {
            self::under($lower, '/admin/api') => $method === 'DELETE'
                ? ['suppression', 'Suppression sur toute la plateforme']
                : ['administration', 'Action d\'administration sur toute la plateforme'],
            $path === "/api/workspaces/{$wsId}" => $method === 'DELETE' ? ['suppression', 'Suppression de toute l\'entreprise'] : ['action', 'Modification de l\'entreprise'],
            $lower === '/api/workspaces' => ['action', 'Nouvelle entreprise'],
            $method === 'DELETE' => ['suppression', $kind === null ? 'Suppression irréversible' : "Suppression · {$kind}"],
            str_contains($lower, '/refunds') => ['remboursement', 'Remboursement'],
            str_contains($lower, '/billing/') || str_contains($lower, '/purchases') || str_contains($lower, '/payout') => ['paiement', 'Paiement ou facturation'],
            str_contains($lower, '/coupons') => ['vente', 'Code promo'],
            str_contains($lower, '/listing/take-back') => ['vente', 'Retrait de la marketplace'],
            str_contains($lower, '/listing') => ['vente', 'Mise en vente sur la marketplace'],
            str_contains($lower, '/invitations') => ['invitation', 'Invitation d\'un membre'],
            str_contains($lower, '/assignments') || str_contains($lower, '/announcements') || str_contains($lower, '/reminders') => ['envoi', 'Envoi aux salariés'],
            str_contains($lower, '/courses/') && (strtolower((string) ($body['status'] ?? '')) === 'published') => ['publication', 'Publication de formation'],
            str_contains($lower, '/paths/') && (strtolower((string) ($body['status'] ?? '')) === 'published') => ['publication', 'Publication de parcours'],
            str_contains($lower, '/courses/') || str_contains($lower, '/paths/') => ['publication', $changes . $kind],
            str_contains($lower, '/users/') => ['invitation', 'Modification des droits d\'un membre'],
            str_contains($lower, '/certificates/') => ['envoi', str_ends_with($lower, '/revoke') ? 'Révocation d\'une attestation' : 'Attestation délivrée'],
            str_contains($lower, '/training-requests/') => ['publication', 'Validation ou lancement de tournage'],
            default => ['action', $kind === null ? 'Action sensible dans l\'application' : $changes . $kind],
        };

        $summary = is_string($input['summary'] ?? null) && trim($input['summary']) !== ''
            ? mb_substr(trim($input['summary']), 0, 240)
            : null;

        return [
            'method' => $method,
            'path' => str_replace($wsId, '{workspace}', $path),
            'query' => $norm['query'],
            'category' => $category,
            'label' => $label,
            'summary' => $summary,
        ];
    }

    /** What an action of the application is about, for whoever looks for it. */
    public static function about(string $method, string $path): string
    {
        $lower = strtolower($path);
        if (preg_match('#^/api/workspaces(/[^/]+)?$#', $lower) === 1) {
            return 'Entreprise';
        }
        $about = (strtoupper($method) === 'GET' ? self::READS[basename($lower)] ?? null : null) ?? self::kind($lower) ?? '';

        return self::under($lower, '/admin/api') ? trim("Administration de la plateforme · {$about}", ' ·') : $about;
    }

    private static function kind(string $path): ?string
    {
        return self::LABELS[array_last(array_filter(explode('/', $path), static fn(string $part): bool => isset(self::LABELS[$part]))) ?? ''] ?? null;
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
