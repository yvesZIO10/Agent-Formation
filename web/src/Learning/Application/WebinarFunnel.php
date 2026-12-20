<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\CompanyLogos;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\Attachment;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * Public Webinar Funnel engine (Lot 10, PR 2):
 * - Branded public registration page data (`/w/{slug}`), never leaking drafts or speaker notes.
 * - Registration with seat cap check, SHA-256 hashed personal access token, `.ics` calendar file,
 *   confirmation & automated reminder sequence (`SendWebinarReminders`), CTA click tracking,
 *   and automatic Composio MCP funnel triggers (`funnel_register`, `funnel_cta`).
 */
final class WebinarFunnel
{
    public const MASK_CONFIRM = 1;
    public const MASK_DAY_BEFORE = 2;
    public const MASK_HOUR_BEFORE = 4;
    public const MASK_START = 8;
    public const MASK_REPLAY = 16;
    public const MASK_TEN_MIN = 32;

    public function __construct(
        private Connection $db,
        private WorkspaceRepositoryInterface $workspaces,
        private CompanyLogos $logos,
        private CanonicalPublicUrl $urls,
        private EmailService $emails,
        private ComposioConnector $composio,
        private WorkspaceScope $scope,
    ) {
    }

    /**
     * Publicly readable metadata for `/w/{slug}` (refuses drafts & archived webinars).
     *
     * @return array<string,mixed>|null
     */
    public function publicPage(string $slug): ?array
    {
        $row = $this->findPublicRow($slug);
        if ($row === null) {
            return null;
        }

        $wsId = Uuid::fromBytes($row['workspace_id'])->toString();
        $workspace = $this->workspaces->ofId(new Id($wsId));
        $appearance = $workspace->getAppearance();

        $slides = $this->db->fetchAllAssociative(
            'SELECT position, kind, title, duration_sec FROM webinar_slide WHERE webinar_id = ? ORDER BY position ASC',
            [$row['id']],
            [ParameterType::BINARY],
        );
        $registered = (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM webinar_registration WHERE webinar_id = ? AND source <> 'dry_run'",
            [$row['id']],
            [ParameterType::BINARY],
        );
        $maxSeats = $row['max_seats'] === null ? null : (int) $row['max_seats'];
        $cta = is_string($row['cta_json']) ? json_decode($row['cta_json'], true) : null;
        $replay = is_string($row['replay_json']) ? json_decode($row['replay_json'], true) : null;
        $smartLinks = is_string($row['smart_links_json'] ?? null) ? json_decode($row['smart_links_json'], true) : [];
        $embedConfig = is_string($row['embed_config_json'] ?? null) ? json_decode($row['embed_config_json'], true) : [];
        $rawLiveCfg = is_string($row['live_demo_config_json'] ?? null)
            ? json_decode($row['live_demo_config_json'], true)
            : [];
        $guideSteps = is_array($rawLiveCfg['guide_steps'] ?? null) ? array_values($rawLiveCfg['guide_steps']) : [];
        $webinarCfg = WebinarSchedule::cleanConfig($row['webinar_config_json'] ?? null);
        $deckPages = $webinarCfg['deck_pages'];
        $upcoming = WebinarSchedule::upcomingOccurrences($row, 4);
        $nextStartsAt = WebinarSchedule::effectiveStartsAt($row);

        $agenda = $deckPages !== []
            ? array_map(static fn(array $p): array => [
                'position' => (int) $p['page'],
                'kind' => 'deck_page',
                'title' => (string) $p['title'],
                'duration_sec' => (int) $p['duration_sec'],
            ], $deckPages)
            : ($slides !== []
                ? array_map(static fn(array $s): array => [
                    'position' => (int) $s['position'],
                    'kind' => (string) $s['kind'],
                    'title' => (string) $s['title'],
                    'duration_sec' => (int) $s['duration_sec'],
                ], $slides)
                : array_values(array_filter(array_map(static fn(int $i, mixed $st): ?array => is_array($st) && !empty($st['title']) ? [
                    'position' => $i + 1,
                    'kind' => 'guide_step',
                    'title' => (string) $st['title'],
                    'duration_sec' => 120,
                ] : null, array_keys($guideSteps), $guideSteps))));

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'subtitle' => is_string($row['subtitle']) ? $row['subtitle'] : null,
            'description' => is_string($row['description']) ? $row['description'] : '',
            'status' => (string) $row['status'],
            'schedule_mode' => (string) $row['schedule_mode'],
            'starts_at' => self::ts($row['starts_at']),
            'next_starts_at' => $nextStartsAt,
            'upcoming_occurrences' => $upcoming,
            'recurrence' => $webinarCfg['recurrence'],
            'qa_duration_min' => $webinarCfg['qa_duration_min'],
            'has_deck' => is_string($row['deck_kb_item_id'] ?? null) && $row['deck_kb_item_id'] !== '',
            'deck_page_count' => count($deckPages),
            'duration_min' => (int) $row['duration_min'],
            'timezone' => (string) $row['timezone'],
            'voice' => (string) $row['voice'],
            'agent_name' => is_string($row['agent_name'] ?? null) && trim($row['agent_name']) !== ''
                ? trim($row['agent_name'])
                : Webinars::DEFAULT_AGENT_NAME,
            'language' => is_string($row['language'] ?? null) && trim($row['language']) !== ''
                ? trim($row['language'])
                : Webinars::DEFAULT_LANGUAGE,
            'demo_mode' => Webinars::MODE_LIVE_DEMO,
            'agent_mode' => Webinars::cleanAgentMode($row['agent_mode'] ?? Webinars::AGENT_SALES),
            'stage_type' => Webinars::cleanStageType($row['stage_type'] ?? Webinars::STAGE_LIVE_APP),
            'visibility' => Webinars::cleanVisibility($row['visibility'] ?? Webinars::VISIBILITY_PUBLIC),
            'onboarding_steps' => array_values(array_filter(array_map(static fn(mixed $st): ?array => is_array($st) && !empty($st['title']) ? [
                'id' => (string) ($st['id'] ?? ''),
                'title' => (string) $st['title'],
                'actor' => ($st['actor'] ?? 'agent') === 'user' ? 'user' : 'agent',
            ] : null, $guideSteps))),
            'product_url' => is_string($row['product_url'] ?? null) && trim($row['product_url']) !== ''
                ? trim($row['product_url'])
                : null,
            'demo_plan' => is_string($row['demo_plan'] ?? null) ? $row['demo_plan'] : '',
            'smart_links' => is_array($smartLinks) ? array_values($smartLinks) : [],
            'embed_config' => is_array($embedConfig) ? $embedConfig : [],
            'max_seats' => $maxSeats,
            'seats_left' => $maxSeats === null ? null : max(0, $maxSeats - $registered),
            'registrations_count' => $registered,
            'cta' => is_array($cta) ? $cta : null,
            'has_replay' => is_array($replay) && $replay !== [],
            'replay' => is_array($replay) && $replay !== [] ? $replay : null,
            'ics_path' => '/api/public/webinars/' . rawurlencode((string) $row['slug']) . '/ics',
            'company' => [
                'name' => $workspace->getName()->value,
                'accent' => is_string($appearance['accent'] ?? null) ? $appearance['accent'] : null,
                'logo_url' => $this->logos->png($workspace) !== null
                    ? '/api/public/webinars/' . rawurlencode((string) $row['slug']) . '/logo'
                    : null,
            ],
            'agenda' => $agenda,
        ];
    }

    /** PNG bytes of the host company's logo for a public or LMS webinar room, or null. */
    public function publicLogo(string $slug): ?string
    {
        $clean = strtolower(trim($slug));
        if ($clean === '' || preg_match('/\A[a-z0-9-]{1,120}\z/', $clean) !== 1) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            "SELECT workspace_id FROM webinar WHERE slug = ? AND status IN ('scheduled', 'live', 'ended')",
            [$clean],
        );
        if ($row === false) {
            return null;
        }
        $workspace = $this->workspaces->ofId(new Id(Uuid::fromBytes($row['workspace_id'])->toString()));

        return $this->logos->png($workspace);
    }

    /**
     * Registers a public prospect or signed-in learner, emails confirmation + `.ics`,
     * and fires Composio MCP `funnel_register` automations.
     *
     * @param array<string,mixed> $input
     * `live_path` and `live_url` are null when the e-mail was already registered by someone not signed in
     * as its owner: the access link then only goes to the mailbox (`email_resent`).
     *
     * @return array{registration_id:string,live_path:?string,live_url:?string,ics_path:string,already_registered:bool,email_resent?:bool}
     */
    public function register(string $slug, array $input, ?UserEntity $member = null, string $source = 'public'): array
    {
        $row = $this->findPublicRow($slug);
        if ($row === null) {
            throw new InvalidArgumentException('Ce webinaire est introuvable ou n’est pas ouvert aux inscriptions.');
        }
        if ((string) $row['status'] === Webinars::ENDED && (string) $row['schedule_mode'] === Webinars::SCHEDULE_FIXED) {
            throw new InvalidArgumentException('Ce webinaire est terminé. Consultez le replay directement sur cette page.');
        }

        $inputEmail = strtolower(trim((string) ($input['email'] ?? '')));
        $inputFirst = mb_substr(trim((string) ($input['first_name'] ?? '')), 0, 120);
        $inputLast = mb_substr(trim((string) ($input['last_name'] ?? '')), 0, 120);

        $useExplicitForm = $source === 'public' && $inputEmail !== '';
        $email = $useExplicitForm
            ? $inputEmail
            : ($member !== null ? strtolower(trim($member->getEmail()->value)) : $inputEmail);
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
            throw new InvalidArgumentException('Saisissez une adresse e-mail valide.');
        }

        // Only bind the logged-in account when it actually owns the registered e-mail;
        // otherwise a creator testing /w/:slug with a prospect e-mail registers that prospect cleanly
        // and still goes through the standard anti-impersonation check on duplicates.
        $effectiveMember = $member !== null && strtolower(trim($member->getEmail()->value)) === $email
            ? $member
            : null;

        $firstName = $useExplicitForm
            ? $inputFirst
            : ($effectiveMember !== null ? trim($effectiveMember->getFirstName()->value) : $inputFirst);
        $lastName = $useExplicitForm
            ? $inputLast
            : ($effectiveMember !== null ? trim($effectiveMember->getLastName()->value) : $inputLast);
        if ($firstName === '') {
            throw new InvalidArgumentException('Indiquez votre prénom pour vous inscrire.');
        }
        $companyName = is_string($input['company_name'] ?? null) && trim($input['company_name']) !== ''
            ? mb_substr(trim($input['company_name']), 0, 160)
            : null;

        $existing = $this->db->fetchAssociative(
            'SELECT id FROM webinar_registration WHERE webinar_id = ? AND email = ?',
            [$row['id'], $email],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        $already = $existing !== false;
        if (!$already && $row['max_seats'] !== null) {
            $count = (int) $this->db->fetchOne(
                "SELECT COUNT(*) FROM webinar_registration WHERE webinar_id = ? AND source <> 'dry_run'",
                [$row['id']],
                [ParameterType::BINARY],
            );
            if ($count >= (int) $row['max_seats']) {
                throw new InvalidArgumentException('Ce webinaire est complet.');
            }
        }

        $token = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $token);
        $now = self::nowSql();
        $slugClean = (string) $row['slug'];
        $icsPath = '/api/public/webinars/' . rawurlencode($slugClean) . '/ics';

        // Security guardrail: an unauthenticated caller (or someone entering another person's e-mail)
        // re-submitting an already-registered e-mail NEVER receives a live access token in the HTTP response.
        // A fresh personal access link is sent exclusively to the registrant's mailbox.
        if ($already && $effectiveMember === null) {
            $regIdBytes = (string) $existing['id'];
            $this->db->update(
                'webinar_registration',
                ['access_token_hash' => $tokenHash],
                ['id' => $regIdBytes],
                ['id' => ParameterType::BINARY],
            );
            $liveUrl = $this->urls->forPath("/w/{$slugClean}/live") . '?token=' . $token;
            $ics = $this->buildIcs($row, $liveUrl);
            $this->emails->sendTemplate(
                $email,
                '@emails/webinar.twig',
                [
                    'locale' => 'fr-FR',
                    'subject' => 'Votre lien d’accès au webinaire : ' . $row['title'],
                    'heading' => 'Voici votre nouveau lien d’accès personnel',
                    'body' => sprintf(
                        "Bonjour %s,\n\nVous êtes déjà inscrit(e) au webinaire « %s ».\nUtilisez ce lien personnel pour rejoindre la salle en direct.",
                        $firstName,
                        (string) $row['title'],
                    ),
                    'cta_label' => 'Accéder à la salle du webinaire',
                    'url' => $liveUrl,
                ],
                [new Attachment($ics['content'], $ics['filename'], 'text/calendar')],
            );

            return [
                'registration_id' => Uuid::fromBytes($regIdBytes)->toString(),
                'live_path' => null,
                'live_url' => null,
                'ics_path' => $icsPath,
                'already_registered' => true,
                'email_resent' => true,
            ];
        }

        if ($already) {
            $regIdBytes = (string) $existing['id'];
            $this->db->update('webinar_registration', [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company_name' => $companyName,
                'access_token_hash' => $tokenHash,
            ], ['id' => $regIdBytes], ['id' => ParameterType::BINARY]);
        } else {
            $regIdBytes = Uuid::uuid7()->getBytes();
            $this->db->insert('webinar_registration', [
                'id' => $regIdBytes,
                'workspace_id' => $row['workspace_id'],
                'webinar_id' => $row['id'],
                'user_id' => $effectiveMember?->getId()->getValue()->getBytes(),
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company_name' => $companyName,
                'access_token_hash' => $tokenHash,
                'source' => $source,
                'reminder_mask' => self::MASK_CONFIRM,
                'registered_at' => $now,
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'webinar_id' => ParameterType::BINARY,
                'user_id' => ParameterType::BINARY,
            ]);
        }

        $livePath = "/w/{$slugClean}/live?token={$token}";
        $liveUrl = $this->urls->forPath("/w/{$slugClean}/live") . '?token=' . $token;
        $ics = $this->buildIcs($row, $liveUrl);

        // Best-effort confirmation email with `.ics` invitation.
        $this->emails->sendTemplate(
            $email,
            '@emails/webinar.twig',
            [
                'locale' => 'fr-FR',
                'subject' => 'Votre inscription au webinaire : ' . $row['title'],
                'heading' => 'Votre place est réservée',
                'body' => sprintf(
                    "Bonjour %s,\n\nVous êtes bien inscrit(e) au webinaire « %s ».\nVotre lien personnel d'accès à la salle live est prêt ci-dessous.",
                    $firstName,
                    (string) $row['title'],
                ),
                'cta_label' => 'Accéder à la salle du webinaire',
                'url' => $liveUrl,
            ],
            [new Attachment($ics['content'], $ics['filename'], 'text/calendar')],
        );

        // Best-effort Composio MCP funnel actions on fresh registration.
        if (!$already) {
            $wsId = Uuid::fromBytes($row['workspace_id'])->toString();
            $workspace = $this->workspaces->ofId(new Id($wsId));
            $mcpPolicy = is_string($row['mcp_policy_json']) ? json_decode($row['mcp_policy_json'], true) : [];
            $this->scope->within($workspace, function () use ($workspace, $row, $mcpPolicy, $email, $firstName, $lastName, $companyName, $slugClean): void {
                $this->composio->runFunnelActions(
                    $workspace,
                    Uuid::fromBytes($row['id'])->toString(),
                    is_array($mcpPolicy) ? $mcpPolicy : [],
                    'funnel_register',
                    [
                        'email' => $email,
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'company' => (string) ($companyName ?? ''),
                        'webinar_title' => (string) $row['title'],
                        'public_url' => $this->urls->forPath("/w/{$slugClean}"),
                    ],
                );
            });
        }

        $nextStartsAt = WebinarSchedule::effectiveStartsAt($row);
        $isWaiting = (string) $row['schedule_mode'] === Webinars::SCHEDULE_FIXED
            && $nextStartsAt !== null
            && $nextStartsAt > (time() + 90);

        return [
            'registration_id' => Uuid::fromBytes($regIdBytes)->toString(),
            'live_path' => $livePath,
            'live_url' => $liveUrl,
            'ics_path' => $icsPath,
            'starts_at' => $nextStartsAt,
            'is_waiting' => $isWaiting,
            'already_registered' => $already,
            'email_resent' => false,
        ];
    }

    /** Generates RFC 5545 calendar `.ics` content for a public webinar. */
    /** @return array{filename:string,content:string}|null */
    public function ics(string $slug): ?array
    {
        $row = $this->findPublicRow($slug);
        if ($row === null) {
            return null;
        }
        $url = $this->urls->forPath('/w/' . (string) $row['slug']);

        return $this->buildIcs($row, $url);
    }

    /** Records a CTA conversion click from a registrant token and fires `funnel_cta` Composio actions. */
    public function recordCtaClick(string $slug, string $token): bool
    {
        $row = $this->findPublicRow($slug);
        if ($row === null || trim($token) === '') {
            return false;
        }
        $hash = hash('sha256', trim($token));
        $reg = $this->db->fetchAssociative(
            'SELECT id, email, first_name, last_name, company_name, cta_clicked_at FROM webinar_registration WHERE webinar_id = ? AND access_token_hash = ?',
            [$row['id'], $hash],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        if ($reg === false) {
            return false;
        }

        $firstClick = $reg['cta_clicked_at'] === null;
        if ($firstClick) {
            $this->db->update(
                'webinar_registration',
                ['cta_clicked_at' => self::nowSql()],
                ['id' => $reg['id']],
                ['id' => ParameterType::BINARY],
            );
            $workspace = $this->workspaces->ofId(new Id(Uuid::fromBytes($row['workspace_id'])->toString()));
            $mcpPolicy = is_string($row['mcp_policy_json']) ? json_decode($row['mcp_policy_json'], true) : [];
            $this->scope->within($workspace, function () use ($workspace, $row, $mcpPolicy, $reg): void {
                $this->composio->runFunnelActions(
                    $workspace,
                    Uuid::fromBytes($row['id'])->toString(),
                    is_array($mcpPolicy) ? $mcpPolicy : [],
                    'funnel_cta',
                    [
                        'email' => (string) $reg['email'],
                        'first_name' => (string) $reg['first_name'],
                        'last_name' => (string) $reg['last_name'],
                        'company' => (string) ($reg['company_name'] ?? ''),
                        'webinar_title' => (string) $row['title'],
                        'public_url' => $this->urls->forPath('/w/' . (string) $row['slug']),
                    ],
                );
            });
        }

        return true;
    }

    /**
     * Records an anonymous or registrant-bound funnel event (`page_visit`, `form_started`, `link_opened`).
     *
     * @param array<string,mixed> $meta
     */
    public function trackEvent(
        string $slug,
        string $eventType,
        string $clientIp,
        ?string $token = null,
        array $meta = [],
    ): bool {
        $allowed = ['page_visit', 'form_started', 'link_opened'];
        $cleanType = strtolower(trim($eventType));
        if (!in_array($cleanType, $allowed, true)) {
            return false;
        }
        $row = $this->findPublicRow($slug);
        if ($row === null) {
            return false;
        }

        $visitorHash = substr(hash('sha256', (string) $row['slug'] . '|' . $clientIp . '|' . gmdate('Y-m-d')), 0, 32);
        $regBytes = null;
        $regRow = null;
        if (is_string($token) && trim($token) !== '') {
            $foundReg = $this->db->fetchAssociative(
                'SELECT id, shared_links_json, cta_clicked_at FROM webinar_registration WHERE webinar_id = ? AND access_token_hash = ?',
                [$row['id'], hash('sha256', trim($token))],
                [ParameterType::BINARY, ParameterType::STRING],
            );
            if ($foundReg !== false) {
                $regRow = $foundReg;
                $regBytes = (string) $foundReg['id'];
            }
        }

        if (in_array($cleanType, ['page_visit', 'form_started'], true)) {
            $already = (bool) $this->db->fetchOne(
                'SELECT 1 FROM webinar_funnel_event WHERE webinar_id = ? AND visitor_hash = ? AND event_type = ? LIMIT 1',
                [$row['id'], $visitorHash, $cleanType],
                [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
            );
            if ($already) {
                return true;
            }
        }

        $cleanMeta = [];
        if (isset($meta['url']) && is_string($meta['url']) && trim($meta['url']) !== '') {
            $cleanMeta['url'] = mb_substr(trim($meta['url']), 0, 500);
        }
        if (isset($meta['label']) && is_string($meta['label']) && trim($meta['label']) !== '') {
            $cleanMeta['label'] = mb_substr(trim($meta['label']), 0, 120);
        }
        if (isset($meta['link_id']) && is_string($meta['link_id']) && trim($meta['link_id']) !== '') {
            $cleanMeta['link_id'] = mb_substr(trim($meta['link_id']), 0, 64);
        }
        if (isset($meta['embed'])) {
            $cleanMeta['embed'] = (bool) $meta['embed'];
        }

        $this->db->insert('webinar_funnel_event', [
            'id' => Uuid::uuid7()->getBytes(),
            'workspace_id' => $row['workspace_id'],
            'webinar_id' => $row['id'],
            'registration_id' => $regBytes,
            'visitor_hash' => $visitorHash,
            'event_type' => $cleanType,
            'meta_json' => $cleanMeta === [] ? null : json_encode($cleanMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => self::nowSql(),
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'webinar_id' => ParameterType::BINARY,
            'registration_id' => ParameterType::BINARY,
        ]);

        if ($cleanType === 'link_opened' && $regRow !== null && $regBytes !== null) {
            $shared = is_string($regRow['shared_links_json'] ?? null)
                ? json_decode($regRow['shared_links_json'], true)
                : [];
            $shared = is_array($shared) ? $shared : [];
            $targetUrl = (string) ($cleanMeta['url'] ?? '');
            $targetId = (string) ($cleanMeta['link_id'] ?? '');
            $nowTs = time();
            $matched = false;
            foreach ($shared as $i => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $sameId = $targetId !== '' && (($item['id'] ?? '') === $targetId);
                $sameUrl = $targetUrl !== '' && (($item['url'] ?? '') === $targetUrl);
                if ($sameId || $sameUrl) {
                    $shared[$i]['opened_at'] = $shared[$i]['opened_at'] ?? $nowTs;
                    $matched = true;
                }
            }
            if (!$matched && $targetUrl !== '') {
                $shared[] = [
                    'id' => $targetId !== '' ? $targetId : substr(hash('sha256', $targetUrl), 0, 10),
                    'label' => (string) ($cleanMeta['label'] ?? 'Lien'),
                    'url' => $targetUrl,
                    'shared_at' => $nowTs,
                    'opened_at' => $nowTs,
                ];
            }
            $updates = [
                'shared_links_json' => json_encode(array_values($shared), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ];
            if ($regRow['cta_clicked_at'] === null) {
                $updates['cta_clicked_at'] = self::nowSql();
            }
            $this->db->update(
                'webinar_registration',
                $updates,
                ['id' => $regBytes],
                ['id' => ParameterType::BINARY],
            );
        }

        return true;
    }

    /**
     * Cron batch: sends due J-1, H-1, start-now, and post-webinar replay emails idempotently using `reminder_mask`.
     *
     * @return array{day_before:int,hour_before:int,starting:int,replay:int}
     */
    public function sendDueReminders(?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $stats = ['day_before' => 0, 'hour_before' => 0, 'ten_min' => 0, 'starting' => 0, 'replay' => 0];

        $rows = $this->db->fetchAllAssociative(
            "SELECT r.id AS reg_id, r.email, r.first_name, r.reminder_mask,
                    w.slug, w.title, w.status, w.schedule_mode, w.starts_at, w.timezone, w.duration_min, w.webinar_config_json, w.replay_json
             FROM webinar_registration r
             JOIN webinar w ON w.id = r.webinar_id
             WHERE r.source <> 'dry_run' AND w.status IN ('scheduled', 'live', 'ended')
             LIMIT 200",
        );

        foreach ($rows as $row) {
            $mask = (int) $row['reminder_mask'];
            $status = (string) $row['status'];
            $publicUrl = $this->urls->forPath('/w/' . (string) $row['slug']);

            if ($status === Webinars::ENDED && is_string($row['replay_json']) && $row['replay_json'] !== '' && ($mask & self::MASK_REPLAY) === 0) {
                $this->emails->sendTemplate((string) $row['email'], '@emails/webinar.twig', [
                    'locale' => 'fr-FR',
                    'subject' => 'Le replay est disponible : ' . $row['title'],
                    'heading' => 'Revoyez le webinaire et ses questions-réponses',
                    'body' => sprintf("Bonjour %s,\n\nLe replay chapitré et la synthèse Q&A du webinaire « %s » sont en ligne.", (string) $row['first_name'], (string) $row['title']),
                    'cta_label' => 'Voir le replay',
                    'url' => $publicUrl,
                ]);
                $this->setMask((string) $row['reg_id'], $mask | self::MASK_REPLAY);
                $stats['replay']++;
                continue;
            }

            $effectiveStartTs = WebinarSchedule::effectiveStartsAt($row, $now);
            if ($effectiveStartTs === null) {
                continue;
            }
            $deltaSec = $effectiveStartTs - $now->getTimestamp();

            if ($deltaSec <= 120 && $deltaSec >= -900 && ($mask & self::MASK_START) === 0) {
                $freshToken = bin2hex(random_bytes(24));
                $this->db->update(
                    'webinar_registration',
                    ['access_token_hash' => hash('sha256', $freshToken)],
                    ['id' => (string) $row['reg_id']],
                    ['id' => ParameterType::BINARY],
                );
                $directLiveUrl = $this->urls->forPath('/w/' . (string) $row['slug'] . '/live') . '?token=' . $freshToken;
                $this->emails->sendTemplate((string) $row['email'], '@emails/webinar.twig', [
                    'locale' => 'fr-FR',
                    'subject' => 'C’est parti : ' . $row['title'],
                    'heading' => 'Le webinaire démarre maintenant',
                    'body' => sprintf("Bonjour %s,\n\nVotre session « %s » commence. Rejoignez directement l'animateur IA dans la salle live.", (string) $row['first_name'], (string) $row['title']),
                    'cta_label' => 'Rejoindre le direct',
                    'url' => $directLiveUrl,
                ]);
                $this->setMask((string) $row['reg_id'], $mask | self::MASK_START);
                $stats['starting']++;
            } elseif ($deltaSec <= 600 && $deltaSec > 120 && ($mask & self::MASK_TEN_MIN) === 0) {
                $freshToken = bin2hex(random_bytes(24));
                $this->db->update(
                    'webinar_registration',
                    ['access_token_hash' => hash('sha256', $freshToken)],
                    ['id' => (string) $row['reg_id']],
                    ['id' => ParameterType::BINARY],
                );
                $directLiveUrl = $this->urls->forPath('/w/' . (string) $row['slug'] . '/live') . '?token=' . $freshToken;
                $this->emails->sendTemplate((string) $row['email'], '@emails/webinar.twig', [
                    'locale' => 'fr-FR',
                    'subject' => 'Dans 10 minutes : ' . $row['title'],
                    'heading' => 'Votre webinaire commence dans 10 minutes',
                    'body' => sprintf("Bonjour %s,\n\nLa salle d'attente de « %s » est ouverte. Rejoignez dès maintenant pour ne rien manquer.", (string) $row['first_name'], (string) $row['title']),
                    'cta_label' => 'Rejoindre la salle d’attente',
                    'url' => $directLiveUrl,
                ]);
                $this->setMask((string) $row['reg_id'], $mask | self::MASK_TEN_MIN);
                $stats['ten_min']++;
            } elseif ($deltaSec <= 3600 && $deltaSec > 600 && ($mask & self::MASK_HOUR_BEFORE) === 0) {
                $this->emails->sendTemplate((string) $row['email'], '@emails/webinar.twig', [
                    'locale' => 'fr-FR',
                    'subject' => 'Dans 1 heure : ' . $row['title'],
                    'heading' => 'Votre webinaire commence dans 1 heure',
                    'body' => sprintf("Bonjour %s,\n\nRappel : le webinaire « %s » débute dans moins d'une heure.", (string) $row['first_name'], (string) $row['title']),
                    'cta_label' => 'Ouvrir la page du webinaire',
                    'url' => $publicUrl,
                ]);
                $this->setMask((string) $row['reg_id'], $mask | self::MASK_HOUR_BEFORE);
                $stats['hour_before']++;
            } elseif ($deltaSec <= 86400 && $deltaSec > 3600 && ($mask & self::MASK_DAY_BEFORE) === 0) {
                $this->emails->sendTemplate((string) $row['email'], '@emails/webinar.twig', [
                    'locale' => 'fr-FR',
                    'subject' => 'Demain : ' . $row['title'],
                    'heading' => 'Votre webinaire a lieu demain',
                    'body' => sprintf("Bonjour %s,\n\nÀ demain pour le webinaire « %s ».", (string) $row['first_name'], (string) $row['title']),
                    'cta_label' => 'Voir le programme',
                    'url' => $publicUrl,
                ]);
                $this->setMask((string) $row['reg_id'], $mask | self::MASK_DAY_BEFORE);
                $stats['day_before']++;
            }
        }

        return $stats;
    }

    private function setMask(string $regIdBytes, int $mask): void
    {
        $this->db->update(
            'webinar_registration',
            ['reminder_mask' => $mask],
            ['id' => $regIdBytes],
            ['id' => ParameterType::BINARY],
        );
    }

    /**
     * Direct zero-form authenticated entry for an internal workspace employee (E-learning lesson or Catalogue).
     * Works for `visibility = workspace | both | public` without leaking internal onboarding agents publicly.
     *
     * @return array{registration_id:string,live_path:string,live_url:string,already_registered:bool}
     */
    public function registerLmsDirect(WorkspaceEntity $workspace, string $webinarId, UserEntity $member): array
    {
        if (!Uuid::isValid($webinarId)) {
            throw new InvalidArgumentException('Agent introuvable.');
        }
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $row = $this->db->fetchAssociative(
            "SELECT * FROM webinar WHERE id = ? AND workspace_id = ? AND status IN ('scheduled', 'live', 'ended')",
            [Uuid::fromString($webinarId)->getBytes(), $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($row === false) {
            throw new InvalidArgumentException('Cette session guidée n’est pas encore activée ou est introuvable.');
        }
        if ((string) $row['status'] === Webinars::ENDED && (string) $row['schedule_mode'] === Webinars::SCHEDULE_FIXED) {
            throw new InvalidArgumentException('Cette session est terminée.');
        }

        $email = strtolower(trim($member->getEmail()->value));
        $firstName = trim($member->getFirstName()->value) ?: 'Collaborateur';
        $lastName = trim($member->getLastName()->value);
        $companyName = $workspace->getName()->value;

        $existing = $this->db->fetchAssociative(
            'SELECT id FROM webinar_registration WHERE webinar_id = ? AND email = ?',
            [$row['id'], $email],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        $token = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $token);
        $now = self::nowSql();
        $already = $existing !== false;

        if ($already) {
            $regIdBytes = (string) $existing['id'];
            $this->db->update('webinar_registration', [
                'user_id' => $member->getId()->getValue()->getBytes(),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company_name' => $companyName,
                'access_token_hash' => $tokenHash,
                'source' => 'lms',
            ], ['id' => $regIdBytes], [
                'user_id' => ParameterType::BINARY,
                'id' => ParameterType::BINARY,
            ]);
        } else {
            $regIdBytes = Uuid::uuid7()->getBytes();
            $this->db->insert('webinar_registration', [
                'id' => $regIdBytes,
                'workspace_id' => $row['workspace_id'],
                'webinar_id' => $row['id'],
                'user_id' => $member->getId()->getValue()->getBytes(),
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company_name' => $companyName,
                'access_token_hash' => $tokenHash,
                'source' => 'lms',
                'reminder_mask' => self::MASK_CONFIRM,
                'registered_at' => $now,
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'webinar_id' => ParameterType::BINARY,
                'user_id' => ParameterType::BINARY,
            ]);
        }

        $slugClean = (string) $row['slug'];
        $livePath = "/w/{$slugClean}/live?token={$token}";
        $liveUrl = $this->urls->forPath("/w/{$slugClean}/live") . '?token=' . $token;

        return [
            'registration_id' => Uuid::fromBytes($regIdBytes)->toString(),
            'live_path' => $livePath,
            'live_url' => $liveUrl,
            'already_registered' => $already,
        ];
    }

    /** @return array<string,mixed>|null */
    private function findPublicRow(string $slug): ?array
    {
        $clean = strtolower(trim($slug));
        if ($clean === '' || preg_match('/\A[a-z0-9-]{1,120}\z/', $clean) !== 1) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            "SELECT * FROM webinar WHERE slug = ? AND status IN ('scheduled', 'live', 'ended') AND visibility IN ('public', 'both')",
            [$clean],
        );

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $row @return array{filename:string,content:string} */
    private function buildIcs(array $row, string $url): array
    {
        $effectiveTs = WebinarSchedule::effectiveStartsAt($row);
        $start = $effectiveTs !== null
            ? (new DateTimeImmutable('@' . $effectiveTs))->setTimezone(new DateTimeZone('UTC'))
            : (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+5 minutes');
        $end = $start->modify('+' . max(5, (int) $row['duration_min']) . ' minutes');
        $uid = Uuid::fromBytes($row['id'])->toString() . '@agent-formation';
        $escape = static fn(string $v): string => str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $v);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Agent-Formation//Webinar Funnel//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . $start->format('Ymd\THis\Z'),
            'DTEND:' . $end->format('Ymd\THis\Z'),
            'SUMMARY:' . $escape((string) $row['title']),
            'DESCRIPTION:' . $escape(trim((string) ($row['subtitle'] ?? '')) . "\n" . $url),
            'LOCATION:' . $escape($url),
            'URL:' . $escape($url),
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return [
            'filename' => (string) $row['slug'] . '.ics',
            'content' => implode("\r\n", $lines) . "\r\n",
        ];
    }

    private static function nowSql(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    private static function ts(mixed $sql): ?int
    {
        if (!is_string($sql) || trim($sql) === '') {
            return null;
        }

        return (new DateTimeImmutable($sql, new DateTimeZone('UTC')))->getTimestamp();
    }
}
