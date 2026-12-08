<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Http\AddressGuard;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * xAPI (Tin Can) 1.0.3 LRS connector per workspace (Lot 9, PR 3).
 *
 * - Stores encrypted LRS credentials (`xapi_config`) with HTTPS + SSRF protection.
 * - Records LMS events (`experienced`, `completed`, `passed`, `failed`, `achieved`)
 *   into a transactional outbox (`xapi_outbox`) without ever blocking learners.
 * - Flushes statements asynchronously via Cron with exponential backoff retries.
 */
final class XapiConnector
{
    public const VERSION = '1.0.3';
    public const AUTH_BASIC = 'basic';
    public const AUTH_BEARER = 'bearer';
    public const AUTH_TYPES = [self::AUTH_BASIC, self::AUTH_BEARER];

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    public const MAX_ATTEMPTS = 5;
    /** Retry delays in seconds after attempt 1..4 (attempt 5 marks `failed`). */
    public const RETRY_DELAYS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

    private const VERBS = [
        'experienced' => [
            'id' => 'http://adlnet.gov/expapi/verbs/experienced',
            'display' => ['fr-FR' => 'a consulté', 'en-US' => 'experienced'],
        ],
        'completed' => [
            'id' => 'http://adlnet.gov/expapi/verbs/completed',
            'display' => ['fr-FR' => 'a terminé', 'en-US' => 'completed'],
        ],
        'passed' => [
            'id' => 'http://adlnet.gov/expapi/verbs/passed',
            'display' => ['fr-FR' => 'a réussi', 'en-US' => 'passed'],
        ],
        'failed' => [
            'id' => 'http://adlnet.gov/expapi/verbs/failed',
            'display' => ['fr-FR' => 'a échoué', 'en-US' => 'failed'],
        ],
        'achieved' => [
            'id' => 'https://w3id.org/xapi/adl/verbs/achieved',
            'display' => ['fr-FR' => 'a obtenu l’attestation', 'en-US' => 'achieved'],
        ],
    ];

    public function __construct(
        private Connection $db,
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private EncrypterInterface $encrypter,
        private CanonicalPublicUrl $urls,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * Public configuration view for workspace managers (never exposes plaintext secret).
     *
     * @return array<string,mixed>
     */
    public function config(WorkspaceEntity $workspace): array
    {
        $row = $this->rawConfig($workspace->getId()->getValue()->getBytes());
        if ($row === null) {
            return [
                'enabled' => false,
                'endpoint' => '',
                'auth_type' => self::AUTH_BASIC,
                'auth_username' => '',
                'has_secret' => false,
                'last_tested_at' => null,
                'last_test_ok' => null,
                'last_test_error' => null,
                'updated_at' => null,
            ];
        }

        return [
            'enabled' => (bool) $row['enabled'],
            'endpoint' => (string) $row['endpoint'],
            'auth_type' => (string) $row['auth_type'],
            'auth_username' => (string) ($row['auth_username'] ?? ''),
            'has_secret' => is_string($row['auth_secret_encrypted']) && $row['auth_secret_encrypted'] !== '',
            'last_tested_at' => self::ts($row['last_tested_at']),
            'last_test_ok' => $row['last_test_ok'] === null ? null : (bool) $row['last_test_ok'],
            'last_test_error' => is_string($row['last_test_error']) ? $row['last_test_error'] : null,
            'updated_at' => self::ts($row['updated_at']),
        ];
    }

    /**
     * Validates and persists the workspace LRS configuration, encrypting the credential.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function saveConfig(WorkspaceEntity $workspace, UserEntity $actor, array $input): array
    {
        $wsId = (string) $workspace->getId();
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $existing = $this->rawConfig($wsBytes);

        $enabled = isset($input['enabled']) && (bool) $input['enabled'];
        $endpoint = is_string($input['endpoint'] ?? null) ? trim($input['endpoint']) : '';
        $endpoint = rtrim($endpoint, '/');

        $authType = is_string($input['auth_type'] ?? null) ? strtolower(trim($input['auth_type'])) : self::AUTH_BASIC;
        if (!in_array($authType, self::AUTH_TYPES, true)) {
            throw new InvalidArgumentException('Le type d’authentification doit être basic ou bearer.');
        }

        $username = is_string($input['auth_username'] ?? null) ? trim($input['auth_username']) : '';
        if (mb_strlen($username) > 255) {
            throw new InvalidArgumentException('L’identifiant LRS ne doit pas dépasser 255 caractères.');
        }

        if ($endpoint !== '') {
            self::validateEndpoint($endpoint);
        } elseif ($enabled) {
            throw new InvalidArgumentException('Saisissez l’adresse HTTPS du LRS avant d’activer l’envoi xAPI.');
        }

        $secretPlain = is_string($input['auth_secret'] ?? null) ? trim($input['auth_secret']) : '';
        $encrypted = is_string($existing['auth_secret_encrypted'] ?? null) && $existing['auth_secret_encrypted'] !== ''
            ? $existing['auth_secret_encrypted']
            : null;

        if ($secretPlain !== '') {
            if (mb_strlen($secretPlain) > 2048) {
                throw new InvalidArgumentException('Le secret LRS est trop long.');
            }
            if (!$this->encrypter->isAvailable()) {
                throw new InvalidArgumentException('Le chiffrement des secrets n’est pas configuré sur le serveur.');
            }
            $encrypted = $this->encrypter->encrypt($secretPlain, self::secretContext($wsId));
        }

        if ($enabled) {
            if ($encrypted === null) {
                throw new InvalidArgumentException('Renseignez la clé secrète ou le jeton LRS avant d’activer xAPI.');
            }
            if ($authType === self::AUTH_BASIC && $username === '') {
                throw new InvalidArgumentException('L’identifiant LRS est requis pour l’authentification Basic.');
            }
        }

        $now = self::nowSql();
        $data = [
            'enabled' => $enabled ? 1 : 0,
            'endpoint' => $endpoint,
            'auth_type' => $authType,
            'auth_username' => $authType === self::AUTH_BASIC ? ($username !== '' ? $username : null) : null,
            'auth_secret_encrypted' => $encrypted,
            'updated_at' => $now,
        ];

        if ($existing === null) {
            $this->db->insert('xapi_config', ['workspace_id' => $wsBytes] + $data, [
                'workspace_id' => ParameterType::BINARY,
            ]);
        } else {
            $this->db->update('xapi_config', $data, ['workspace_id' => $wsBytes], [
                'workspace_id' => ParameterType::BINARY,
            ]);
        }

        $this->audit->recordBestEffort(
            'learning.xapi.configured',
            'success',
            'user',
            (string) $actor->getId(),
            'workspace',
            $wsId,
            $wsId,
            [
                'enabled' => $enabled,
                'auth_type' => $authType,
                'endpoint_host' => $endpoint !== '' ? (string) parse_url($endpoint, PHP_URL_HOST) : null,
            ],
        );

        return $this->config($workspace);
    }

    /**
     * Tests connectivity against `{endpoint}/about` with configured credentials and xAPI 1.0.3 headers.
     *
     * @return array{ok:bool,http_status:?int,error:?string,config:array<string,mixed>}
     */
    public function testConnection(WorkspaceEntity $workspace, UserEntity $actor): array
    {
        $wsId = (string) $workspace->getId();
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $row = $this->rawConfig($wsBytes);
        if ($row === null || trim((string) $row['endpoint']) === '') {
            throw new InvalidArgumentException('Enregistrez d’abord une adresse HTTPS de LRS avant de tester la connexion.');
        }

        $endpoint = rtrim((string) $row['endpoint'], '/');
        self::validateEndpoint($endpoint);

        $authHeader = $this->buildAuthHeader($wsId, $row);
        $url = $endpoint . '/about';
        $ok = false;
        $httpStatus = null;
        $error = null;

        try {
            $req = $this->requests->createRequest('GET', $url)
                ->withHeader('X-Experience-API-Version', self::VERSION)
                ->withHeader('Accept', 'application/json');
            if ($authHeader !== null) {
                $req = $req->withHeader('Authorization', $authHeader);
            }
            $resp = $this->guardedClient()->sendRequest($req);
            $httpStatus = $resp->getStatusCode();
            if ($httpStatus >= 200 && $httpStatus < 300) {
                $ok = true;
            } else {
                $error = sprintf('Le LRS a répondu HTTP %d.', $httpStatus);
            }
        } catch (ClientExceptionInterface | Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
        }

        $this->db->update('xapi_config', [
            'last_tested_at' => self::nowSql(),
            'last_test_ok' => $ok ? 1 : 0,
            'last_test_error' => $error,
            'updated_at' => self::nowSql(),
        ], ['workspace_id' => $wsBytes], [
            'workspace_id' => ParameterType::BINARY,
        ]);

        $this->audit->recordBestEffort(
            'learning.xapi.tested',
            $ok ? 'success' : 'failure',
            'user',
            (string) $actor->getId(),
            'workspace',
            $wsId,
            $wsId,
            ['http_status' => $httpStatus],
        );

        return [
            'ok' => $ok,
            'http_status' => $httpStatus,
            'error' => $error,
            'config' => $this->config($workspace),
        ];
    }

    /**
     * Summary counts + latest deliveries for the workspace UI.
     *
     * @return array{summary:array{pending:int,sent:int,failed:int},deliveries:list<array<string,mixed>>}
     */
    public function statusAndDeliveries(WorkspaceEntity $workspace, int $limit = 30): array
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $counts = ['pending' => 0, 'sent' => 0, 'failed' => 0];
        $rows = $this->db->fetchAllAssociative(
            'SELECT status, COUNT(*) AS n FROM xapi_outbox WHERE workspace_id = ? GROUP BY status',
            [$wsBytes],
            [ParameterType::BINARY],
        );
        foreach ($rows as $r) {
            $st = (string) $r['status'];
            if (array_key_exists($st, $counts)) {
                $counts[$st] = (int) $r['n'];
            }
        }

        $limit = max(1, min(100, $limit));
        $recent = $this->db->fetchAllAssociative(
            "SELECT statement_id, verb, activity_name, actor_name, status, attempts, http_status, last_error, created_at, sent_at, next_retry_at
             FROM xapi_outbox WHERE workspace_id = ? ORDER BY created_at DESC LIMIT {$limit}",
            [$wsBytes],
            [ParameterType::BINARY],
        );

        return [
            'summary' => $counts,
            'deliveries' => array_map(static fn(array $r): array => [
                'statement_id' => (string) $r['statement_id'],
                'verb' => (string) $r['verb'],
                'activity_name' => (string) $r['activity_name'],
                'actor_name' => (string) $r['actor_name'],
                'status' => (string) $r['status'],
                'attempts' => (int) $r['attempts'],
                'http_status' => $r['http_status'] === null ? null : (int) $r['http_status'],
                'last_error' => is_string($r['last_error']) ? $r['last_error'] : null,
                'created_at' => self::ts($r['created_at']),
                'sent_at' => self::ts($r['sent_at']),
                'next_retry_at' => self::ts($r['next_retry_at']),
            ], $recent),
        ];
    }

    /** Requeues all failed statements for one workspace and immediately flushes a batch. */
    /** @return array{requeued:int,flush:array{processed:int,sent:int,retried:int,failed:int}} */
    public function retryFailed(WorkspaceEntity $workspace): array
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $requeued = (int) $this->db->executeStatement(
            "UPDATE xapi_outbox SET status = ?, attempts = 0, next_retry_at = ?, last_error = NULL WHERE workspace_id = ? AND status = ?",
            [self::STATUS_PENDING, self::nowSql(), $wsBytes, self::STATUS_FAILED],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );
        $flush = $this->flushOutbox(50, $workspace);

        return ['requeued' => $requeued, 'flush' => $flush];
    }

    /** Best-effort enqueue when a learner opens a lesson for the first time. */
    public function recordLessonExperienced(CourseEntity $course, LessonEntity $lesson, UserEntity $user): void
    {
        $activityType = $lesson->getType() === LessonEntity::WEBINAR
            ? 'http://adlnet.gov/expapi/activities/meeting'
            : 'http://adlnet.gov/expapi/activities/lesson';
        $this->enqueueBestEffort(
            $course->getWorkspace(),
            $user->getEmail()->value,
            $this->userName($user),
            'experienced',
            $lesson->getTitle(),
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri("/xapi/courses/{$course->getId()}/lessons/{$lesson->getId()}"),
                'definition' => [
                    'type' => $activityType,
                    'name' => ['fr-FR' => $lesson->getTitle()],
                ],
            ],
            null,
            $this->courseParentContext($course),
        );
    }

    /** Best-effort enqueue when a learner finishes a lesson. */
    public function recordLessonCompleted(CourseEntity $course, LessonEntity $lesson, UserEntity $user): void
    {
        $activityType = $lesson->getType() === LessonEntity::WEBINAR
            ? 'http://adlnet.gov/expapi/activities/meeting'
            : 'http://adlnet.gov/expapi/activities/lesson';
        $this->enqueueBestEffort(
            $course->getWorkspace(),
            $user->getEmail()->value,
            $this->userName($user),
            'completed',
            $lesson->getTitle(),
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri("/xapi/courses/{$course->getId()}/lessons/{$lesson->getId()}"),
                'definition' => [
                    'type' => $activityType,
                    'name' => ['fr-FR' => $lesson->getTitle()],
                ],
            ],
            ['completion' => true],
            $this->courseParentContext($course),
        );
    }

    /** Best-effort enqueue when a learner completes all lessons of a course. */
    public function recordCourseCompleted(CourseEntity $course, UserEntity $user): void
    {
        $this->enqueueBestEffort(
            $course->getWorkspace(),
            $user->getEmail()->value,
            $this->userName($user),
            'completed',
            $course->getTitle(),
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri("/xapi/courses/{$course->getId()}"),
                'definition' => [
                    'type' => 'http://adlnet.gov/expapi/activities/course',
                    'name' => ['fr-FR' => $course->getTitle()],
                ],
            ],
            ['completion' => true, 'success' => true],
            null,
        );
    }

    /** Best-effort enqueue when a learner hands in a quiz attempt (`passed` or `failed`). */
    public function recordQuizAttempt(LessonEntity $lesson, UserEntity $user, int $scorePercent, bool $passed): void
    {
        $course = $lesson->getSection()->getCourse();
        $score = max(0, min(100, $scorePercent));
        $this->enqueueBestEffort(
            $course->getWorkspace(),
            $user->getEmail()->value,
            $this->userName($user),
            $passed ? 'passed' : 'failed',
            $lesson->getTitle(),
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri("/xapi/courses/{$course->getId()}/quizzes/{$lesson->getId()}"),
                'definition' => [
                    'type' => 'http://adlnet.gov/expapi/activities/assessment',
                    'name' => ['fr-FR' => $lesson->getTitle()],
                ],
            ],
            [
                'score' => [
                    'scaled' => round($score / 100, 4),
                    'raw' => $score,
                    'min' => 0,
                    'max' => 100,
                ],
                'success' => $passed,
                'completion' => true,
            ],
            $this->courseParentContext($course),
        );
    }

    /**
     * Lot 13, PR 13.2: Records a DemoBox Mirror N1 interactive simulation evaluation attempt.
     */
    public function recordSimulationCompleted(
        CourseEntity $course,
        LessonEntity $lesson,
        UserEntity $user,
        int $scorePercent,
        bool $passed,
    ): void {
        $score = max(0, min(100, $scorePercent));
        $this->enqueueBestEffort(
            $course->getWorkspace(),
            $user->getEmail()->value,
            $this->userName($user),
            $passed ? 'passed' : 'failed',
            $lesson->getTitle(),
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri("/xapi/courses/{$course->getId()}/simulations/{$lesson->getId()}"),
                'definition' => [
                    'type' => 'http://adlnet.gov/expapi/activities/simulation',
                    'name' => ['fr-FR' => $lesson->getTitle()],
                ],
            ],
            [
                'score' => [
                    'scaled' => round($score / 100, 4),
                    'raw' => $score,
                    'min' => 0,
                    'max' => 100,
                ],
                'success' => $passed,
                'completion' => true,
            ],
            $this->courseParentContext($course),
        );
    }

    /**
     * Lot 17, PR 17.3: Records an AI Oral Roleplay evaluation or trainer manual review.
     */
    public function recordRoleplayCompleted(
        CourseEntity $course,
        LessonEntity $lesson,
        UserEntity $user,
        int $scorePercent,
        bool $passed,
        bool $reviewedByTrainer = false,
    ): void {
        $score = max(0, min(100, $scorePercent));
        $this->enqueueBestEffort(
            $course->getWorkspace(),
            $user->getEmail()->value,
            $this->userName($user),
            $passed ? 'passed' : 'failed',
            $lesson->getTitle(),
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri("/xapi/courses/{$course->getId()}/roleplays/{$lesson->getId()}"),
                'definition' => [
                    'type' => 'http://adlnet.gov/expapi/activities/assessment',
                    'name' => ['fr-FR' => $lesson->getTitle()],
                    'description' => [
                        'fr-FR' => $reviewedByTrainer
                            ? ($passed
                                ? 'Mise en situation orale validée par un formateur.'
                                : 'Mise en situation orale révisée (non validée) par un formateur.')
                            : 'Mise en situation orale évaluée sur grille pondérée.',
                    ],
                ],
            ],
            [
                'score' => [
                    'scaled' => round($score / 100, 4),
                    'raw' => $score,
                    'min' => 0,
                    'max' => 100,
                ],
                'success' => $passed,
                'completion' => true,
            ],
            $this->courseParentContext($course),
        );
    }

    /** Best-effort enqueue when a certificate is issued for a finished course or learning path. */
    public function recordCertificateEarned(
        WorkspaceEntity $workspace,
        string $userEmail,
        string $userName,
        string $itemKind,
        string $itemId,
        string $title,
        string $certificateCode,
    ): void {
        $path = $itemKind === 'path' ? "/xapi/paths/{$itemId}/certificate" : "/xapi/courses/{$itemId}/certificate";
        $this->enqueueBestEffort(
            $workspace,
            $userEmail,
            $userName !== '' ? $userName : $userEmail,
            'achieved',
            $title,
            [
                'objectType' => 'Activity',
                'id' => $this->activityIri($path),
                'definition' => [
                    'type' => 'https://w3id.org/xapi/acrossx/activities/certificate',
                    'name' => ['fr-FR' => $title],
                ],
            ],
            ['completion' => true, 'success' => true],
            [
                'extensions' => [
                    $this->activityIri('/xapi/extensions/certificate-code') => $certificateCode,
                ],
            ],
        );
    }

    /**
     * Dispatches due pending outbox statements to their workspace's configured LRS.
     *
     * @return array{processed:int,sent:int,retried:int,failed:int}
     */
    public function flushOutbox(int $limit = 50, ?WorkspaceEntity $onlyWorkspace = null): array
    {
        $limit = max(1, min(200, $limit));
        $now = self::nowSql();
        $sql = "SELECT o.id, o.workspace_id, o.payload, o.attempts, c.endpoint, c.auth_type, c.auth_username, c.auth_secret_encrypted
                FROM xapi_outbox o
                JOIN xapi_config c ON c.workspace_id = o.workspace_id AND c.enabled = 1 AND c.endpoint <> ''
                WHERE o.status = ? AND o.next_retry_at <= ?";
        $params = [self::STATUS_PENDING, $now];
        $types = [ParameterType::STRING, ParameterType::STRING];

        if ($onlyWorkspace !== null) {
            $sql .= ' AND o.workspace_id = ?';
            $params[] = $onlyWorkspace->getId()->getValue()->getBytes();
            $types[] = ParameterType::BINARY;
        }
        $sql .= " ORDER BY o.created_at ASC LIMIT {$limit}";

        $rows = $this->db->fetchAllAssociative($sql, $params, $types);
        $stats = ['processed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0];
        $client = $this->guardedClient();

        foreach ($rows as $row) {
            $stats['processed']++;
            $wsId = Uuid::fromBytes($row['workspace_id'])->toString();
            $endpoint = rtrim((string) $row['endpoint'], '/');
            $attempts = (int) $row['attempts'] + 1;
            $httpStatus = null;
            $error = null;
            $ok = false;

            try {
                self::validateEndpoint($endpoint);
                $authHeader = $this->buildAuthHeader($wsId, $row);
                $payload = is_string($row['payload']) ? $row['payload'] : json_encode($row['payload'], JSON_THROW_ON_ERROR);
                $req = $this->requests->createRequest('POST', $endpoint . '/statements')
                    ->withHeader('X-Experience-API-Version', self::VERSION)
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream($payload));
                if ($authHeader !== null) {
                    $req = $req->withHeader('Authorization', $authHeader);
                }

                $resp = $client->sendRequest($req);
                $httpStatus = $resp->getStatusCode();
                if ($httpStatus >= 200 && $httpStatus < 300) {
                    $ok = true;
                } else {
                    $error = sprintf('HTTP %d : %s', $httpStatus, mb_substr(trim((string) $resp->getBody()), 0, 300));
                }
            } catch (ClientExceptionInterface | Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 500);
            }

            if ($ok) {
                $stats['sent']++;
                $this->db->update('xapi_outbox', [
                    'status' => self::STATUS_SENT,
                    'attempts' => $attempts,
                    'sent_at' => self::nowSql(),
                    'http_status' => $httpStatus,
                    'last_error' => null,
                ], ['id' => $row['id']], ['id' => ParameterType::BINARY]);
            } elseif ($attempts >= self::MAX_ATTEMPTS) {
                $stats['failed']++;
                $this->db->update('xapi_outbox', [
                    'status' => self::STATUS_FAILED,
                    'attempts' => $attempts,
                    'http_status' => $httpStatus,
                    'last_error' => $error,
                ], ['id' => $row['id']], ['id' => ParameterType::BINARY]);
            } else {
                $stats['retried']++;
                $delay = self::RETRY_DELAYS[$attempts] ?? 3600;
                $nextRetry = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                    ->modify("+{$delay} seconds")
                    ->format('Y-m-d H:i:s');
                $this->db->update('xapi_outbox', [
                    'status' => self::STATUS_PENDING,
                    'attempts' => $attempts,
                    'next_retry_at' => $nextRetry,
                    'http_status' => $httpStatus,
                    'last_error' => $error,
                ], ['id' => $row['id']], ['id' => ParameterType::BINARY]);
            }
        }

        return $stats;
    }

    /**
     * @param array<string,mixed> $object
     * @param array<string,mixed>|null $result
     * @param array<string,mixed>|null $context
     */
    private function enqueueBestEffort(
        WorkspaceEntity $workspace,
        string $actorEmail,
        string $actorName,
        string $verbKey,
        string $activityName,
        array $object,
        ?array $result,
        ?array $context,
    ): void {
        try {
            $wsBytes = $workspace->getId()->getValue()->getBytes();
            $enabled = (bool) $this->db->fetchOne(
                "SELECT 1 FROM xapi_config WHERE workspace_id = ? AND enabled = 1 AND endpoint <> ''",
                [$wsBytes],
                [ParameterType::BINARY],
            );
            if (!$enabled) {
                return;
            }
            $verb = self::VERBS[$verbKey] ?? null;
            if ($verb === null || trim($actorEmail) === '') {
                return;
            }

            $statementId = Uuid::uuid4()->toString();
            $statement = [
                'id' => $statementId,
                'version' => self::VERSION,
                'actor' => [
                    'objectType' => 'Agent',
                    'name' => $actorName !== '' ? $actorName : $actorEmail,
                    'mbox' => 'mailto:' . strtolower(trim($actorEmail)),
                ],
                'verb' => $verb,
                'object' => $object,
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            if ($result !== null) {
                $statement['result'] = $result;
            }
            if ($context !== null) {
                $statement['context'] = $context;
            }

            $now = self::nowSql();
            $this->db->insert('xapi_outbox', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $wsBytes,
                'statement_id' => $statementId,
                'verb' => $verbKey,
                'activity_name' => mb_substr($activityName, 0, 255),
                'actor_name' => mb_substr($actorName !== '' ? $actorName : $actorEmail, 0, 255),
                'payload' => json_encode($statement, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => self::STATUS_PENDING,
                'attempts' => 0,
                'next_retry_at' => $now,
                'created_at' => $now,
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
            ]);
        } catch (Throwable) {
            // Never disrupt learner progress if xAPI persistence fails.
        }
    }

    /** @return array<string,mixed> */
    private function courseParentContext(CourseEntity $course): array
    {
        return [
            'contextActivities' => [
                'parent' => [[
                    'objectType' => 'Activity',
                    'id' => $this->activityIri("/xapi/courses/{$course->getId()}"),
                    'definition' => [
                        'type' => 'http://adlnet.gov/expapi/activities/course',
                        'name' => ['fr-FR' => $course->getTitle()],
                    ],
                ]],
            ],
        ];
    }

    private function activityIri(string $path): string
    {
        return $this->urls->forPath($path);
    }

    private function userName(UserEntity $user): string
    {
        $name = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);

        return $name !== '' ? $name : $user->getEmail()->value;
    }

    /** @return array<string,mixed>|null */
    private function rawConfig(string $workspaceBytes): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT workspace_id, enabled, endpoint, auth_type, auth_username, auth_secret_encrypted, last_tested_at, last_test_ok, last_test_error, updated_at
             FROM xapi_config WHERE workspace_id = ?',
            [$workspaceBytes],
            [ParameterType::BINARY],
        );

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $row */
    private function buildAuthHeader(string $workspaceId, array $row): ?string
    {
        $ciphertext = is_string($row['auth_secret_encrypted'] ?? null) ? $row['auth_secret_encrypted'] : '';
        if ($ciphertext === '') {
            return null;
        }
        $secret = $this->encrypter->decrypt($ciphertext, self::secretContext($workspaceId));
        if (($row['auth_type'] ?? self::AUTH_BASIC) === self::AUTH_BEARER) {
            return 'Bearer ' . $secret;
        }
        $user = (string) ($row['auth_username'] ?? '');

        return 'Basic ' . base64_encode($user . ':' . $secret);
    }

    private function guardedClient(): GuardedClientInterface
    {
        return $this->http
            ->withHttpsOnly()
            ->withMaxBytes(65536)
            ->withMaxDuration(15.0)
            ->withIdleTimeout(10.0);
    }

    /** Validates HTTPS + public-host SSRF constraints before persisting or sending. */
    public static function validateEndpoint(string $endpoint): void
    {
        if (mb_strlen($endpoint) > 512) {
            throw new InvalidArgumentException('L’adresse du LRS ne doit pas dépasser 512 caractères.');
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Adresse LRS invalide.');
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new InvalidArgumentException('L’adresse du LRS doit utiliser HTTPS.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Ne mettez pas d’identifiants dans l’URL du LRS ; utilisez les champs dédiés.');
        }
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || AddressGuard::isReservedHost($host)) {
            throw new InvalidArgumentException('Cette adresse LRS pointe vers un hôte privé ou réservé et ne peut pas être utilisée.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false && !AddressGuard::isPublicAddress($host)) {
            throw new InvalidArgumentException('Cette adresse IP privée ou réservée n’est pas autorisée pour le LRS.');
        }
    }

    private static function secretContext(string $workspaceId): string
    {
        return "xapi_secret:{$workspaceId}";
    }

    private static function nowSql(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    private static function ts(mixed $sqlDatetime): ?int
    {
        if (!is_string($sqlDatetime) || trim($sqlDatetime) === '') {
            return null;
        }

        return (new DateTimeImmutable($sqlDatetime, new DateTimeZone('UTC')))->getTimestamp();
    }
}
