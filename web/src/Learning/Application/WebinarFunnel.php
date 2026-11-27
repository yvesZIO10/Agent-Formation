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
use User\Domain\Entities\UserEntity;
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

    public function __construct(
        private Connection $db,
        private WorkspaceRepositoryInterface $workspaces,
        private CompanyLogos $logos,
        private CanonicalPublicUrl $urls,
        private EmailService $emails,
        private ComposioConnector $composio,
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

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'subtitle' => is_string($row['subtitle']) ? $row['subtitle'] : null,
            'description' => is_string($row['description']) ? $row['description'] : '',
            'status' => (string) $row['status'],
            'schedule_mode' => (string) $row['schedule_mode'],
            'starts_at' => self::ts($row['starts_at']),
            'duration_min' => (int) $row['duration_min'],
            'timezone' => (string) $row['timezone'],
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
            'agenda' => array_map(static fn(array $s): array => [
                'position' => (int) $s['position'],
                'kind' => (string) $s['kind'],
                'title' => (string) $s['title'],
                'duration_sec' => (int) $s['duration_sec'],
            ], $slides),
        ];
    }

    /** PNG bytes of the host company's logo for a public webinar, or null. */
    public function publicLogo(string $slug): ?string
    {
        $row = $this->findPublicRow($slug);
        if ($row === null) {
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
     * @return array{registration_id:string,live_path:string,live_url:string,ics_path:string,already_registered:bool}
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
                'webinar.twig',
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
            'webinar.twig',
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
        }

        return [
            'registration_id' => Uuid::fromBytes($regIdBytes)->toString(),
            'live_path' => $livePath,
            'live_url' => $liveUrl,
            'ics_path' => $icsPath,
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
        $stats = ['day_before' => 0, 'hour_before' => 0, 'starting' => 0, 'replay' => 0];

        $rows = $this->db->fetchAllAssociative(
            "SELECT r.id AS reg_id, r.email, r.first_name, r.reminder_mask,
                    w.slug, w.title, w.status, w.starts_at, w.replay_json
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
                $this->emails->sendTemplate((string) $row['email'], 'webinar.twig', [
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

            if (!is_string($row['starts_at']) || $row['starts_at'] === '') {
                continue;
            }
            $startsAt = new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC'));
            $deltaSec = $startsAt->getTimestamp() - $now->getTimestamp();

            if ($deltaSec <= 600 && $deltaSec >= -900 && ($mask & self::MASK_START) === 0) {
                $freshToken = bin2hex(random_bytes(24));
                $this->db->update(
                    'webinar_registration',
                    ['access_token_hash' => hash('sha256', $freshToken)],
                    ['id' => (string) $row['reg_id']],
                    ['id' => ParameterType::BINARY],
                );
                $directLiveUrl = $this->urls->forPath('/w/' . (string) $row['slug'] . '/live') . '?token=' . $freshToken;
                $this->emails->sendTemplate((string) $row['email'], 'webinar.twig', [
                    'locale' => 'fr-FR',
                    'subject' => 'C’est parti : ' . $row['title'],
                    'heading' => 'Le webinaire démarre maintenant',
                    'body' => sprintf("Bonjour %s,\n\nVotre session « %s » commence. Rejoignez directement l'animateur IA dans la salle live.", (string) $row['first_name'], (string) $row['title']),
                    'cta_label' => 'Rejoindre le direct',
                    'url' => $directLiveUrl,
                ]);
                $this->setMask((string) $row['reg_id'], $mask | self::MASK_START);
                $stats['starting']++;
            } elseif ($deltaSec <= 3600 && $deltaSec > 600 && ($mask & self::MASK_HOUR_BEFORE) === 0) {
                $this->emails->sendTemplate((string) $row['email'], 'webinar.twig', [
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
                $this->emails->sendTemplate((string) $row['email'], 'webinar.twig', [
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

    /** @return array<string,mixed>|null */
    private function findPublicRow(string $slug): ?array
    {
        $clean = strtolower(trim($slug));
        if ($clean === '' || preg_match('/\A[a-z0-9-]{1,120}\z/', $clean) !== 1) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            "SELECT * FROM webinar WHERE slug = ? AND status IN ('scheduled', 'live', 'ended')",
            [$clean],
        );

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $row @return array{filename:string,content:string} */
    private function buildIcs(array $row, string $url): array
    {
        $start = is_string($row['starts_at']) && $row['starts_at'] !== ''
            ? new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC'))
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
