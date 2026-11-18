<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Audit;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Easy\Container\Attributes\Inject;
use JsonException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * HMAC-chained audit ledger. Identifiers are pseudonymised and metadata is
 * intentionally flat and tightly bounded to avoid secret/PII log injection.
 */
final class SecurityAuditTrail
{
    private const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
    private const SENSITIVE_METADATA_KEY = '/(?:^|[_.-])(?:secret|token|'
        . 'password|authorization|cookie|api[_-]?key|email|payload|body|'
        . 'content|message|name|address|phone|ip)(?:$|[_.-])/i';

    /** @var array<int,string>|null */
    private ?array $keyring;
    private ?int $currentKeyVersion;

    /**
     * @param array<int,string>|null $keyring Raw HMAC keys, minimum 32 bytes.
     */
    public function __construct(
        private Connection $connection,
        #[Inject('build.sha')]
        private string $buildSha = 'unknown',
        ?array $keyring = null,
        ?int $currentKeyVersion = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->keyring = $keyring;
        $this->currentKeyVersion = $currentKeyVersion;
    }

    /**
     * Ecrit l'evenement sans jamais laisser l'echec remonter.
     *
     * Le journal est une observation, pas le service rendu : un trousseau
     * absent ou une ecriture refusee ne doit pas transformer la reponse en
     * erreur serveur. C'est ce qui arrivait sur toute instance dont
     * l'ENVIRONMENT n'est pas exactement `prod`, seul cas ou le garde-fou de
     * demarrage exige un trousseau valide.
     *
     * L'echec part en `error` avec une cle stable, pour qu'un defaut de
     * configuration se voie au lieu d'etre absorbe.
     *
     * @param array<string,mixed> $metadata
     */
    public function recordBestEffort(
        string $eventType,
        string $outcome,
        string $actorType,
        ?string $actorId,
        string $subjectType,
        ?string $subjectId,
        ?string $workspaceId = null,
        array $metadata = [],
    ): ?string {
        try {
            return $this->record(
                $eventType,
                $outcome,
                $actorType,
                $actorId,
                $subjectType,
                $subjectId,
                $workspaceId,
                $metadata,
            );
        } catch (Throwable $exception) {
            // Ni identifiants ni metadonnees : ce journal-ci n'est pas soumis
            // au filtrage de `validateMetadata`.
            $this->logger?->error('security_audit_write_failed', [
                'event_type' => $eventType,
                'outcome' => $outcome,
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param array<string,mixed> $metadata
     */
    public function record(
        string $eventType,
        string $outcome,
        string $actorType,
        ?string $actorId,
        string $subjectType,
        ?string $subjectId,
        ?string $workspaceId = null,
        array $metadata = [],
    ): string {
        $this->validateLabel($eventType, 'event type', 80);
        $this->validateLabel($outcome, 'outcome', 24);
        $this->validateLabel($actorType, 'actor type', 32);
        $this->validateLabel($subjectType, 'subject type', 64);
        $metadata = $this->validateMetadata($metadata);

        [$keyVersion, $key] = $this->currentKey();
        $eventId = bin2hex(random_bytes(16));
        $occurredAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s.u\Z');
        $buildSha = preg_match('/\A[0-9a-f]{40,64}\z/D', $this->buildSha) === 1
            ? $this->buildSha
            : 'unknown';

        $this->connection->transactional(function (Connection $connection) use (
            $eventId,
            $occurredAt,
            $eventType,
            $outcome,
            $actorType,
            $actorId,
            $subjectType,
            $subjectId,
            $workspaceId,
            $metadata,
            $buildSha,
            $keyVersion,
            $key,
        ): void {
            $previousHash = $connection->fetchOne(
                'SELECT last_hash FROM security_audit_head WHERE id = 1 FOR UPDATE'
            );

            if (!is_string($previousHash) || strlen($previousHash) !== 64) {
                throw new RuntimeException('Security audit ledger is unavailable');
            }

            $row = [
                'event_id' => $eventId,
                'occurred_at' => $occurredAt,
                'event_type' => $eventType,
                'outcome' => $outcome,
                'actor_type' => $actorType,
                'actor_ref' => $this->reference($key, 'actor', $actorType, $actorId),
                'subject_type' => $subjectType,
                'subject_ref' => $this->reference(
                    $key,
                    'subject',
                    $subjectType,
                    $subjectId,
                ),
                'workspace_ref' => $this->reference(
                    $key,
                    'workspace',
                    'workspace',
                    $workspaceId,
                ),
                'metadata' => $metadata,
                'build_sha' => $buildSha,
                'key_version' => $keyVersion,
                'previous_hash' => $previousHash,
            ];
            $entryHash = hash_hmac('sha256', $this->canonical($row), $key);

            $connection->insert('security_audit_log', [
                ...$row,
                'metadata' => $this->encode($metadata),
                'entry_hash' => $entryHash,
            ]);

            $updated = $connection->executeStatement(
                'UPDATE security_audit_head '
                . 'SET last_hash = :next, updated_at = :updated '
                . 'WHERE id = 1 AND last_hash = :previous',
                [
                    'next' => $entryHash,
                    'updated' => $occurredAt,
                    'previous' => $previousHash,
                ],
            );
            if ($updated !== 1) {
                throw new RuntimeException('Concurrent security audit write');
            }
        });

        return $eventId;
    }

    /**
     * Verifies the complete persisted chain and returns the number of entries.
     */
    public function verify(): int
    {
        $this->loadKeyring();
        // Row by row: the ledger grows with every step of the agent.
        $rows = $this->connection->iterateAssociative(
            'SELECT event_id, occurred_at, event_type, outcome, actor_type, '
            . 'actor_ref, subject_type, subject_ref, workspace_ref, metadata, '
            . 'build_sha, key_version, previous_hash, entry_hash '
            . 'FROM security_audit_log ORDER BY sequence_id ASC'
        );

        $previousHash = self::GENESIS_HASH;
        $count = 0;
        foreach ($rows as $row) {
            $count++;
            if (!hash_equals($previousHash, (string) $row['previous_hash'])) {
                throw new RuntimeException('Security audit chain is broken');
            }

            $version = (int) $row['key_version'];
            $key = $this->keyring[$version] ?? null;
            if (!is_string($key)) {
                throw new RuntimeException(
                    'Missing security audit verification key version'
                );
            }

            try {
                $metadata = json_decode(
                    (string) $row['metadata'],
                    true,
                    16,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException $exception) {
                throw new RuntimeException(
                    'Invalid security audit metadata',
                    previous: $exception,
                );
            }
            if (!is_array($metadata)) {
                throw new RuntimeException('Invalid security audit metadata');
            }
            // A JSON column of MySQL gives the keys back in its own order: sorted again, as written.
            ksort($metadata, SORT_STRING);

            $canonicalRow = [
                'event_id' => (string) $row['event_id'],
                'occurred_at' => (string) $row['occurred_at'],
                'event_type' => (string) $row['event_type'],
                'outcome' => (string) $row['outcome'],
                'actor_type' => (string) $row['actor_type'],
                'actor_ref' => $row['actor_ref'],
                'subject_type' => (string) $row['subject_type'],
                'subject_ref' => $row['subject_ref'],
                'workspace_ref' => $row['workspace_ref'],
                'metadata' => $metadata,
                'build_sha' => (string) $row['build_sha'],
                'key_version' => $version,
                'previous_hash' => (string) $row['previous_hash'],
            ];
            $expected = hash_hmac(
                'sha256',
                $this->canonical($canonicalRow),
                $key,
            );
            if (!hash_equals($expected, (string) $row['entry_hash'])) {
                throw new RuntimeException('Security audit entry was modified');
            }

            $previousHash = (string) $row['entry_hash'];
        }

        $head = $this->connection->fetchOne(
            'SELECT last_hash FROM security_audit_head WHERE id = 1'
        );
        if (!is_string($head) || !hash_equals($previousHash, $head)) {
            throw new RuntimeException('Security audit head does not match');
        }

        return $count;
    }

    private function validateLabel(string $value, string $name, int $max): void
    {
        if (
            strlen($value) > $max
            || preg_match('/\A[a-z0-9][a-z0-9_.-]*\z/D', $value) !== 1
        ) {
            throw new RuntimeException('Invalid security audit ' . $name);
        }
    }

    /**
     * @param array<string,mixed> $metadata
     * @return array<string,bool|int|float|string|null>
     */
    private function validateMetadata(array $metadata): array
    {
        if (count($metadata) > 20) {
            throw new RuntimeException('Security audit metadata is too large');
        }

        foreach ($metadata as $key => $value) {
            if (
                preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/D', $key) !== 1
                || preg_match(self::SENSITIVE_METADATA_KEY, $key) === 1
            ) {
                throw new RuntimeException('Unsafe security audit metadata key');
            }

            if (is_string($value) && strlen($value) > 256) {
                throw new RuntimeException('Security audit metadata is too large');
            }

            if (
                $value !== null
                && !is_bool($value)
                && !is_int($value)
                && !is_float($value)
                && !is_string($value)
            ) {
                throw new RuntimeException('Invalid security audit metadata');
            }
        }

        ksort($metadata, SORT_STRING);

        return $metadata;
    }

    /** @param array<string,mixed> $row */
    private function canonical(array $row): string
    {
        return $this->encode($row);
    }

    private function encode(mixed $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
                    | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            throw new RuntimeException(
                'Unable to encode security audit entry',
                previous: $exception,
            );
        }
    }

    /**
     * The pseudonym of an identifier under every key of the keyring, so that a
     * reader holding the keys can find its entries (trou nÂ°6).
     *
     * @return array<int,string> key version => reference
     */
    public function pseudonyms(string $domain, string $type, string $identifier): array
    {
        $this->loadKeyring();
        $references = [];
        foreach ($this->keyring ?? [] as $version => $key) {
            $references[$version] = (string) $this->reference($key, $domain, $type, $identifier);
        }

        return $references;
    }

    private function reference(
        string $key,
        string $domain,
        string $type,
        ?string $id,
    ): ?string {
        if ($id === null || trim($id) === '') {
            return null;
        }

        return hash_hmac(
            'sha256',
            $domain . "\0" . $type . "\0" . trim($id),
            $key,
        );
    }

    /** @return array{0:int,1:string} */
    private function currentKey(): array
    {
        $this->loadKeyring();
        $version = $this->currentKeyVersion;
        $key = $version === null ? null : ($this->keyring[$version] ?? null);
        if (!is_int($version) || !is_string($key)) {
            throw new RuntimeException('Security audit keyring is not configured');
        }

        return [$version, $key];
    }

    private function loadKeyring(): void
    {
        if ($this->keyring === null) {
            $raw = trim((string) env('AUDIT_LOG_HMAC_KEYS', ''));
            try {
                $configured = json_decode(
                    $raw,
                    true,
                    8,
                    JSON_THROW_ON_ERROR,
                );
            } catch (JsonException $exception) {
                throw new RuntimeException(
                    'Security audit keyring is not configured',
                    previous: $exception,
                );
            }

            if (!is_array($configured)) {
                throw new RuntimeException(
                    'Security audit keyring is not configured'
                );
            }

            $this->keyring = [];
            foreach ($configured as $version => $encoded) {
                $key = is_string($encoded)
                    ? base64_decode($encoded, true)
                    : false;
                if (
                    !ctype_digit((string) $version)
                    || !is_string($key)
                    || strlen($key) < 32
                ) {
                    throw new RuntimeException('Invalid security audit keyring');
                }

                $this->keyring[(int) $version] = $key;
            }
        }

        foreach ($this->keyring as $version => $key) {
            if (!is_int($version) || $version < 1 || strlen($key) < 32) {
                throw new RuntimeException('Invalid security audit keyring');
            }
        }

        $this->currentKeyVersion ??= (int) env(
            'AUDIT_LOG_HMAC_CURRENT_VERSION',
            0,
        );
        if (!isset($this->keyring[$this->currentKeyVersion])) {
            throw new RuntimeException('Security audit keyring is not configured');
        }
    }
}
