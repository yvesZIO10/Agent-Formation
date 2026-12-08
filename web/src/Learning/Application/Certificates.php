<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\CompanyLogos;
use Agent\Application\GuidePages;
use Agent\Application\GuideTheme;
use Agent\Application\MediaJobs;
use Agent\Application\RenderLinks;
use Agent\Infrastructure\MediaStore;
use Cron\Domain\Events\CronEvent;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseVersionEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Notifications\Notifications;
use Shared\Infrastructure\Pdf\PdfText;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * The certificates (lot 6, palier 4, PR 5): one for each course finished and one for each path whose courses are
 * all finished, delivered by the cron (what was finished before them too, at the date it was finished). The company
 * sets the title, the sentence and who signs; the media worker prints the PDF once, and it never changes after.
 * Revoked, a certificate can be restored; the same course never gives a second one. Anyone can check a code on
 * /verifier/{code}: valid or revoked, the name, the course and the date, nothing more.
 */
class Certificates
{
    public const CODE = '/\A[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}\z/';
    public const PAGE = 'certificate';
    /** 32 signs without 0, O, 1 and I: 60 bits a code, read aloud without a doubt. */
    private const SIGNS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const FILE = 'certificate.pdf';
    /** Finished within a day: the bell says it; older, delivered quietly. */
    private const RECENT = 86400;
    private const BATCH = 500;

    /** The texts provided with the platform, until the super-admin writes its own. */
    public const PROVIDED = ['title' => 'Attestation de réussite', 'sentence' => 'a suivi avec succès', 'signer_name' => '', 'signer_role' => ''];

    public function __construct(
        private Connection $db,
        private MediaStore $store,
        private CompanyLogos $logos,
        private WorkspaceRepositoryInterface $workspaces,
        private Notifications $notifications,
        private CanonicalPublicUrl $urls,
        private XapiConnector $xapi,
    ) {
    }

    /**
     * The template of the platform, set by the super-admin (palier 7, PR 3); a text left empty, the one provided.
     * A company follows each text it has not changed.
     *
     * @return array{title: string, sentence: string, signer_name: string, signer_role: string}
     */
    public function defaults(): array
    {
        $given = array_filter(array_intersect_key(self::platform($this->db, 'certificate'), self::PROVIDED), static fn(mixed $v): bool => is_string($v) && trim($v) !== '');
        try {
            return self::checked($given + self::PROVIDED);
        } catch (InvalidArgumentException) {
            return self::PROVIDED;
        }
    }

    /** @return array{title: string, sentence: string, signer_name: string, signer_role: string} */
    public function template(WorkspaceEntity $workspace): array
    {
        $row = $this->db->fetchAssociative('SELECT title, sentence, signer_name, signer_role FROM certificate_template WHERE workspace_id = ?', [self::bytes($workspace)], [ParameterType::BINARY]);
        $template = $this->defaults();
        foreach ($row === false ? [] : $row as $key => $text) {
            // Empty in the table: not changed by the company, the text of the platform.
            $template[$key] = $text ?? $template[$key];
        }

        return $template;
    }

    /**
     * Checked and saved; the certificates already delivered keep the template they were printed with. A text equal
     * to the platform's is kept empty, to follow the platform when the super-admin changes it.
     *
     * @param array<string,mixed> $input
     * @return array{title: string, sentence: string, signer_name: string, signer_role: string}
     */
    public function saveTemplate(WorkspaceEntity $workspace, array $input): array
    {
        $template = self::checked($input + $this->template($workspace));
        $defaults = $this->defaults();
        $own = static fn(string $key): ?string => $template[$key] === $defaults[$key] ? null : $template[$key];
        $this->db->executeStatement(
            'INSERT INTO certificate_template (workspace_id, title, sentence, signer_name, signer_role, updated_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE title = VALUES(title), sentence = VALUES(sentence), signer_name = VALUES(signer_name), signer_role = VALUES(signer_role), updated_at = VALUES(updated_at)',
            [self::bytes($workspace), $own('title'), $own('sentence'), $own('signer_name'), $own('signer_role'), time()],
            [ParameterType::BINARY],
        );

        return $template;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{title: string, sentence: string, signer_name: string, signer_role: string}
     */
    public static function checked(array $input): array
    {
        $template = [];
        foreach (['title' => [1, 120], 'sentence' => [1, 255], 'signer_name' => [0, 120], 'signer_role' => [0, 120]] as $key => [$min, $max]) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) {
                throw new InvalidArgumentException('The title, the sentence and who signs are texts.');
            }
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            if (mb_strlen($value) < $min || mb_strlen($value) > $max) {
                throw new InvalidArgumentException("Write the title and the sentence; $max characters at most each.");
            }
            $template[$key] = $value;
        }

        return $template;
    }

    /** The cron: every minute, what was finished and has no certificate yet. */
    public function __invoke(CronEvent $event): void
    {
        $this->deliver();
    }

    /**
     * The certificates owed, for everyone or for one person: each course finished, each published path whose
     * published courses are all finished. Read with no company filter: each row carries its own company.
     *
     * @return int how many were delivered
     */
    public function deliver(?Id $user = null): int
    {
        $only = $user === null ? '' : ' AND e.user_id = ?';
        $params = $user === null ? [] : [$user->getValue()->getBytes()];
        $types = $user === null ? [] : [ParameterType::BINARY];
        $courses = $this->db->fetchAllAssociative(
            "SELECT e.workspace_id, e.user_id, e.course_id AS item_id, c.title, c.current_version AS version_number, u.first_name, u.last_name, u.email, e.completed_at AS done
             FROM enrollment e JOIN course c ON c.id = e.course_id JOIN user u ON u.id = e.user_id
             LEFT JOIN certificate x ON x.user_id = e.user_id AND x.item_kind = 'course' AND x.item_id = e.course_id
             WHERE e.completed_at IS NOT NULL AND x.id IS NULL
               AND NOT EXISTS (SELECT 1 FROM delta_assignment d WHERE d.course_id = e.course_id AND d.user_id = e.user_id AND d.status = 'pending'){$only} LIMIT " . self::BATCH,
            $params,
            $types,
        );
        $paths = $this->db->fetchAllAssociative(
            "SELECT p.workspace_id, e.user_id, p.id AS item_id, p.title, u.first_name, u.last_name, u.email, MAX(e.completed_at) AS done
             FROM learning_path p
             JOIN learning_path_item i ON i.path_id = p.id
             JOIN course c ON c.id = i.course_id AND c.status = ?
             JOIN enrollment e ON e.course_id = c.id AND e.completed_at IS NOT NULL
             JOIN user u ON u.id = e.user_id
             LEFT JOIN certificate x ON x.user_id = e.user_id AND x.item_kind = 'path' AND x.item_id = p.id
             WHERE p.status = ? AND x.id IS NULL{$only}
             GROUP BY p.id, e.user_id
             HAVING COUNT(*) = (SELECT COUNT(*) FROM learning_path_item i2 JOIN course c2 ON c2.id = i2.course_id AND c2.status = ? WHERE i2.path_id = p.id)
             LIMIT " . self::BATCH,
            [CourseEntity::PUBLISHED, LearningPathEntity::PUBLISHED, ...$params, CourseEntity::PUBLISHED],
            [ParameterType::STRING, ParameterType::STRING, ...$types, ParameterType::STRING],
        );
        $made = 0;
        foreach ([['course', $courses], ['path', $paths]] as [$kind, $rows]) {
            foreach ($rows as $row) {
                $made += (int) $this->issue($kind, $row);
            }
        }

        return $made;
    }

    /** @param array<string,mixed> $row */
    private function issue(string $kind, array $row): bool
    {
        $workspace = $this->workspaces->ofId(new Id(Uuid::fromBytes($row['workspace_id'])->toString()));
        $done = new DateTimeImmutable((string) $row['done']);
        $template = $this->template($workspace) + ['company' => $workspace->getName()->value];
        $code = self::code();
        $learnerName = mb_substr(trim($row['first_name'] . ' ' . $row['last_name']), 0, 255);
        $versionNumber = max(1, (int) ($row['version_number'] ?? 1));
        $courseVersionId = is_string($row['course_version_id'] ?? null) ? $row['course_version_id'] : null;
        try {
            $this->db->insert('certificate', [
                'id' => $id = Uuid::uuid7()->getBytes(),
                'workspace_id' => $row['workspace_id'],
                'user_id' => $row['user_id'],
                'item_kind' => $kind,
                'item_id' => $row['item_id'],
                'version_number' => $versionNumber,
                'course_version_id' => $courseVersionId,
                'code' => $code,
                'name' => $learnerName,
                'title' => mb_substr((string) $row['title'], 0, 255),
                'completed_on' => $done->format('Y-m-d'),
                'issued_at' => time(),
                'template' => json_encode($template, JSON_UNESCAPED_UNICODE),
                'pdf' => 'pending',
                'attempts' => 0,
                'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'user_id' => ParameterType::BINARY,
                'item_id' => ParameterType::BINARY,
                'course_version_id' => ParameterType::BINARY,
            ]);
        } catch (UniqueConstraintViolationException) {
            // ponytail: a code drawn twice (1 in 2^60) waits for the next minute, as two crons at once do.
            return false;
        }
        $this->xapi->recordCertificateEarned(
            $workspace,
            (string) ($row['email'] ?? ''),
            $learnerName,
            $kind,
            Uuid::fromBytes($row['item_id'])->toString(),
            (string) $row['title'],
            $code,
        );
        if (time() - $done->getTimestamp() < self::RECENT) {
            $this->notifications->notify(Uuid::fromBytes($row['user_id'])->toString(), (string) $workspace->getId(), 'certificate', (string) $row['title'], '/app/certificates');
        }

        return true;
    }

    /**
     * Lot 14, PR 14.1: Issues a brand-new immutable certificate for a Major course version
     * (e.g. `v2`), leaving any previous `v1` certificate 100% untouched and valid.
     */
    public function issueForCourseVersion(CourseEntity $course, UserEntity $user, CourseVersionEntity $version): ?string
    {
        $wsBytes = $course->getWorkspace()->getId()->getValue()->getBytes();
        $userBytes = $user->getId()->getValue()->getBytes();
        $courseBytes = $course->getId()->getValue()->getBytes();
        $versionNum = $version->getVersionNumber();

        // Idempotent: if this learner already holds a certificate for this version, return its code.
        $existing = $this->db->fetchOne(
            "SELECT code FROM certificate WHERE user_id = ? AND item_kind = 'course' AND item_id = ? AND version_number = ?",
            [$userBytes, $courseBytes, $versionNum],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
        );
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $row = [
            'workspace_id' => $wsBytes,
            'user_id' => $userBytes,
            'item_id' => $courseBytes,
            'title' => $course->getTitle(),
            'version_number' => $versionNum,
            'course_version_id' => $version->getId()->getValue()->getBytes(),
            'first_name' => $user->getFirstName()->value,
            'last_name' => $user->getLastName()->value,
            'email' => $user->getEmail()->value,
            'done' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];
        $this->issue('course', $row);

        $created = $this->db->fetchOne(
            "SELECT code FROM certificate WHERE user_id = ? AND item_kind = 'course' AND item_id = ? AND version_number = ?",
            [$userBytes, $courseBytes, $versionNum],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
        );

        return is_string($created) ? $created : null;
    }

    /**
     * The certificates of one person in this company, the latest first.
     *
     * @return list<array<string,mixed>>
     */
    public function mine(WorkspaceEntity $workspace, Id $user): array
    {
        return $this->rows('workspace_id = ? AND user_id = ?', [self::bytes($workspace), $user->getValue()->getBytes()]);
    }

    /**
     * Every certificate of the company, for who manages it.
     *
     * @return list<array<string,mixed>>
     */
    public function all(WorkspaceEntity $workspace): array
    {
        return $this->rows('workspace_id = ?', [self::bytes($workspace)]);
    }

    /** @return array<string,mixed>|null one certificate of this company */
    public function find(WorkspaceEntity $workspace, string $id): ?array
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->rows('workspace_id = ? AND id = ?', [self::bytes($workspace), Uuid::fromString($id)->getBytes()])[0] ?? null;
    }

    public function revoke(WorkspaceEntity $workspace, string $id, string $by, mixed $reason): void
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Say why, in 500 characters at most.');
        }
        $this->db->executeStatement(
            'UPDATE certificate SET revoked_at = ?, revoked_by = ?, revoked_reason = ? WHERE workspace_id = ? AND id = ? AND revoked_at IS NULL',
            [time(), mb_substr($by, 0, 255), $reason, self::bytes($workspace), Uuid::fromString($id)->getBytes()],
            [ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    public function restore(WorkspaceEntity $workspace, string $id): void
    {
        $this->db->executeStatement(
            'UPDATE certificate SET revoked_at = NULL, revoked_by = NULL, revoked_reason = NULL WHERE workspace_id = ? AND id = ?',
            [self::bytes($workspace), Uuid::fromString($id)->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * What the public page says of a code, and nothing more.
     * Lot 14, PR 14.1: Keeps `v1` immutable & valid while reporting whether a newer Major
     * version `v2` exists and, if already recertified, linking to the newer certificate code.
     *
     * @return array<string,mixed>|null
     */
    public function verify(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if (preg_match(self::CODE, $code) !== 1) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT workspace_id, user_id, item_id, name, title, item_kind, version_number, completed_on, revoked_at, template FROM certificate WHERE code = ?',
            [$code],
        );
        if ($row === false) {
            return null;
        }
        // Who delivered it, as printed on it, and their logo: the page reads as theirs.
        $template = json_decode((string) $row['template'], true);
        $png = $this->logos->png($this->workspaces->ofId(new Id(Uuid::fromBytes($row['workspace_id'])->toString())));

        $versionNumber = max(1, (int) ($row['version_number'] ?? 1));
        $latestVersion = $versionNumber;
        $latestPublishedOn = null;
        $supersededByCode = null;

        if ($row['item_kind'] === 'course') {
            $courseMeta = $this->db->fetchAssociative(
                'SELECT current_version, last_versioned_at, published_at FROM course WHERE id = ? AND workspace_id = ?',
                [$row['item_id'], $row['workspace_id']],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($courseMeta !== false) {
                $latestVersion = max($versionNumber, (int) ($courseMeta['current_version'] ?? 1));
                $pubRaw = $courseMeta['last_versioned_at'] ?? $courseMeta['published_at'] ?? null;
                if (is_string($pubRaw) && $pubRaw !== '') {
                    $latestPublishedOn = (new DateTimeImmutable($pubRaw))->format('Y-m-d');
                }
            }
            if ($latestVersion > $versionNumber) {
                $newer = $this->db->fetchOne(
                    "SELECT code FROM certificate WHERE workspace_id = ? AND user_id = ? AND item_kind = 'course' AND item_id = ? AND version_number > ? AND revoked_at IS NULL ORDER BY version_number DESC LIMIT 1",
                    [$row['workspace_id'], $row['user_id'], $row['item_id'], $versionNumber],
                    [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
                );
                if (is_string($newer) && $newer !== '') {
                    $supersededByCode = $newer;
                }
            }
        }

        return [
            'valid' => $row['revoked_at'] === null,
            'name' => $row['name'],
            'title' => ProviderNames::hide((string) $row['title']),
            'kind' => $row['item_kind'],
            'completed_on' => $row['completed_on'],
            'version_number' => $versionNumber,
            'latest_version' => $latestVersion,
            'is_latest' => $versionNumber >= $latestVersion,
            'latest_published_on' => $latestPublishedOn,
            'superseded_by_code' => $supersededByCode,
            'company' => is_array($template) && is_string($template['company'] ?? null) ? $template['company'] : null,
            'logo' => $png === null ? null : 'data:image/png;base64,' . base64_encode($png),
        ];
    }

    /** The PDF printed for this certificate, or null while it is not. */
    public function pdf(array $certificate): ?string
    {
        return $certificate['pdf'] === 'ready' ? $this->store->read(self::key($certificate['workspace_id'], $certificate['id'])) : null;
    }

    /**
     * The page Chromium prints: the template of the certificate, the logo and the colours of the company.
     * A preview passes its own template and an example.
     *
     * @param array<string,mixed> $certificate
     */
    public function html(WorkspaceEntity $workspace, array $certificate): string
    {
        $png = $this->logos->png($workspace);
        $logoColors = $this->logos->colors($workspace);
        $theme = GuideTheme::css(GuideTheme::of($workspace), $logoColors);
        $theme['accent'] = StudioPdfRenderer::resolveBrandAccent($workspace, $logoColors);
        $code = (string) $certificate['code'];

        return GuidePages::template('certificate', ['doc' => [
            'template' => $certificate['template'],
            'kind' => $certificate['kind'],
            'name' => PdfText::cleanPlain((string) $certificate['name']),
            'title' => PdfText::cleanPlain((string) $certificate['title']),
            'date' => (new DateTimeImmutable((string) $certificate['completed_on']))->format('d/m/Y'),
            'code' => $code,
            'verify' => $this->urls->forPath('/verifier/' . $code),
            'logo' => $png === null ? null : 'data:image/png;base64,' . base64_encode($png),
            'theme' => $theme,
        ]]);
    }

    /** The page of one certificate, for the worker, whatever the company: its signed link names it. */
    public function render(string $id): ?string
    {
        $row = Uuid::isValid($id) ? ($this->rows('id = ?', [Uuid::fromString($id)->getBytes()])[0] ?? null) : null;

        return $row === null ? null : $this->html($this->workspaces->ofId(new Id($row['workspace_id'])), $row);
    }

    /**
     * The next PDF to print, taken: a try is counted at once, so two workers never take the same one.
     *
     * @return array<string,mixed>|null
     */
    public function next(): ?array
    {
        $stale = (new DateTimeImmutable())->modify('-' . MediaJobs::STALE_MINUTES . ' minutes')->format('Y-m-d H:i:s');
        $waiting = 'pdf = ? AND attempts < ? AND (attempts = 0 OR updated_at < ?)';
        $params = ['pending', MediaJobs::MAX_ATTEMPTS, $stale];
        foreach ($this->db->fetchFirstColumn("SELECT id FROM certificate WHERE {$waiting} ORDER BY updated_at LIMIT 5", $params) as $bytes) {
            $taken = $this->db->executeStatement(
                "UPDATE certificate SET attempts = attempts + 1, updated_at = ? WHERE id = ? AND {$waiting}",
                [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $bytes, ...$params],
            );
            if ($taken !== 1) {
                continue;
            }
            $id = Uuid::fromBytes($bytes)->toString();

            return [
                'id' => $id,
                'kind' => 'render',
                'attempt' => (int) $this->db->fetchOne('SELECT attempts FROM certificate WHERE id = ?', [$bytes]),
                'hosts' => ['app'],
                'pages' => [['name' => self::FILE, 'path' => RenderLinks::signed($id, self::PAGE), 'format' => 'pdf']],
                'clips' => [],
            ];
        }

        return null;
    }

    /** @return array<string,mixed>|null a certificate whose PDF the worker is printing */
    public function job(string $id): ?array
    {
        $row = Uuid::isValid($id) ? ($this->rows('id = ?', [Uuid::fromString($id)->getBytes()])[0] ?? null) : null;

        return $row !== null && $row['pdf'] === 'pending' ? $row : null;
    }

    /**
     * The one link the worker may write: the PDF of this certificate.
     *
     * @param array<string,mixed> $job
     * @return array<string,string>
     */
    public function uploads(array $job, mixed $files): array
    {
        if ($files !== [self::FILE]) {
            throw new InvalidArgumentException('A certificate is one file: ' . self::FILE . '.');
        }

        return [self::FILE => $this->store->putUrl(self::key($job['workspace_id'], $job['id']), MediaJobs::LINK_SECONDS)];
    }

    /** @param array<string,mixed> $job */
    public function complete(array $job): void
    {
        if ($this->store->size(self::key($job['workspace_id'], $job['id'])) === null) {
            throw new InvalidArgumentException('The PDF is not in the storage.');
        }
        $this->db->executeStatement("UPDATE certificate SET pdf = 'ready' WHERE id = ?", [Uuid::fromString($job['id'])->getBytes()], [ParameterType::BINARY]);
    }

    /** @param array<string,mixed> $job */
    public function fail(array $job): void
    {
        $last = (int) $job['attempts'] >= MediaJobs::MAX_ATTEMPTS;
        $this->db->executeStatement(
            $last ? "UPDATE certificate SET pdf = 'failed' WHERE id = ?" : "UPDATE certificate SET updated_at = '2000-01-01 00:00:00' WHERE id = ?",
            [Uuid::fromString($job['id'])->getBytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * @param list<string> $params binary ids
     * @return list<array<string,mixed>>
     */
    private function rows(string $where, array $params): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT * FROM certificate WHERE {$where} ORDER BY issued_at DESC, id DESC LIMIT 1000",
            $params,
            array_fill(0, count($params), ParameterType::BINARY),
        );

        return array_map(fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'workspace_id' => Uuid::fromBytes($row['workspace_id'])->toString(),
            'user_id' => Uuid::fromBytes($row['user_id'])->toString(),
            'kind' => $row['item_kind'],
            'item_id' => Uuid::fromBytes($row['item_id'])->toString(),
            'code' => $row['code'],
            'version_number' => max(1, (int) ($row['version_number'] ?? 1)),
            'name' => $row['name'],
            'title' => $row['title'],
            'completed_on' => $row['completed_on'],
            'issued_at' => (int) $row['issued_at'],
            'template' => json_decode($row['template'], true),
            'pdf' => $row['pdf'],
            'attempts' => (int) $row['attempts'],
            'revoked' => $row['revoked_at'] !== null,
            'revoked_at' => $row['revoked_at'] === null ? null : (int) $row['revoked_at'],
            'revoked_by' => $row['revoked_by'],
            'revoked_reason' => $row['revoked_reason'],
            'verify_url' => $this->urls->forPath('/verifier/' . $row['code']),
        ], $rows);
    }

    private static function code(): string
    {
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= ($i > 0 && $i % 4 === 0 ? '-' : '') . self::SIGNS[random_int(0, 31)];
        }

        return $code;
    }

    private static function key(string $workspace, string $id): string
    {
        // Under the media of the company: erased with it.
        return "media/{$workspace}/certificates/{$id}.pdf";
    }

    /**
     * An option of the platform as the super-admin saved it, read when it is used: a change applies at once,
     * in the cron too.
     *
     * @return array<string,mixed>
     */
    public static function platform(Connection $db, string $key): array
    {
        $json = $db->fetchOne('SELECT `value` FROM `option` WHERE `key` = ?', [$key]);
        $set = is_string($json) ? json_decode($json, true) : null;

        return is_array($set) ? $set : [];
    }

    private static function bytes(WorkspaceEntity $workspace): string
    {
        return $workspace->getId()->getValue()->getBytes();
    }
}
