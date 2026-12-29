<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Infrastructure\MediaStore;
use Assistant\Infrastructure\Embeddings;
use Assistant\Infrastructure\FileTexts;
use Assistant\Infrastructure\WorkspaceQdrant;
use Closure;
use Conversation\Infrastructure\VideoUrlImporter;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use finfo;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Enterprise Knowledge Base & Company Assets engine.
 *
 * Lets companies organize, upload, crawl, author, and index their own brand assets (logos,
 * product screenshots, photos, audio/video B-roll) and proprietary knowledge (PDF, DOCX,
 * Markdown/text notes, CSV/JSON specs, live documentation URLs) in Qdrant (`workspace_knowledge`)
 * and private object storage so Creator AI tools directly ground courses, scripts, quizzes,
 * webinars, and 2D/hybrid videos in real company data and visuals.
 */
class WorkspaceKnowledge
{
    public const QUOTA_BYTES = 250 * 1024 * 1024;
    public const MAX_FILE_BYTES = 25 * 1024 * 1024;
    public const MAX_TEXT_BYTES = 512 * 1024;
    public const MAX_URL_BYTES = 3 * 1024 * 1024;
    private const MAX_CHUNKS_PER_ITEM = 120;
    private const EMBED_BATCH = 48;

    private const ALLOWED_MIME = [
        // Documents
        'application/pdf' => ['kind' => 'document', 'ext' => 'pdf'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['kind' => 'document', 'ext' => 'docx'],
        'text/plain' => ['kind' => 'document', 'ext' => 'txt'],
        'text/markdown' => ['kind' => 'document', 'ext' => 'md'],
        'text/x-markdown' => ['kind' => 'document', 'ext' => 'md'],
        'text/csv' => ['kind' => 'document', 'ext' => 'csv'],
        'application/csv' => ['kind' => 'document', 'ext' => 'csv'],
        'application/json' => ['kind' => 'document', 'ext' => 'json'],
        'text/html' => ['kind' => 'document', 'ext' => 'html'],
        'application/xml' => ['kind' => 'document', 'ext' => 'xml'],
        'text/xml' => ['kind' => 'document', 'ext' => 'xml'],
        // Visual assets (logos, screenshots, brand photos, diagrams)
        'image/png' => ['kind' => 'image', 'ext' => 'png'],
        'image/jpeg' => ['kind' => 'image', 'ext' => 'jpg'],
        'image/webp' => ['kind' => 'image', 'ext' => 'webp'],
        'image/gif' => ['kind' => 'image', 'ext' => 'gif'],
        'image/svg+xml' => ['kind' => 'image', 'ext' => 'svg'],
        // Audio & video assets
        'audio/mpeg' => ['kind' => 'audio', 'ext' => 'mp3'],
        'audio/wav' => ['kind' => 'audio', 'ext' => 'wav'],
        'audio/x-wav' => ['kind' => 'audio', 'ext' => 'wav'],
        'audio/mp4' => ['kind' => 'audio', 'ext' => 'm4a'],
        'audio/ogg' => ['kind' => 'audio', 'ext' => 'ogg'],
        'audio/webm' => ['kind' => 'audio', 'ext' => 'webm'],
        'video/mp4' => ['kind' => 'video', 'ext' => 'mp4'],
        'video/webm' => ['kind' => 'video', 'ext' => 'webm'],
        'video/quicktime' => ['kind' => 'video', 'ext' => 'mov'],
    ];

    private const EXT_FALLBACK_MIME = [
        'md' => 'text/markdown',
        'markdown' => 'text/markdown',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'json' => 'application/json',
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
    ];

    public function __construct(
        private Connection $db,
        private MediaStore $store,
        private FileTexts $fileTexts,
        private Embeddings $embeddings,
        private WorkspaceQdrant $qdrant,
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        #[Inject('config.dirs.root')]
        private string $root,
        private OrganizationRoles $orgRoles,
        private ?LoggerInterface $logger = null,
        private ?VideoUrlImporter $videoUrlImporter = null,
    ) {
    }

    /**
     * Refuses what this person may not read, or not change. Whoever opens the base says for whom: null is the
     * application itself.
     *
     * @param 'read'|'edit' $need
     */
    private function assertOpen(WorkspaceEntity $workspace, string $itemBytes, ?UserEntity $person, string $need = 'read'): void
    {
        if (in_array($itemBytes, $this->orgRoles->closedItems($workspace, $person, $need), true)) {
            throw new RuntimeException($need === 'read' ? 'Vous n’avez pas accès à cet élément.' : 'Vous ne pouvez pas modifier cet élément.');
        }
    }

    /** Counts all Knowledge Base items (documents, SOPs, presentations, URLs, assets) in this workspace. */
    public function countItems(WorkspaceEntity $workspace): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM kb_item WHERE workspace_id = ?',
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
    }

    /**
     * Full dashboard overview for the Knowledge Base UI: stats, folders, filtered items, creators, and tags.
     *
     * @param array{q?: ?string, kind?: ?string, folder_id?: ?string, created_by?: ?string, status?: ?string, tag?: ?string, sort?: ?string} $filters
     * @return array<string,mixed>
     */
    public function overview(
        WorkspaceEntity $workspace,
        ?UserEntity $reader,
        array $filters = [],
        bool $asLearner = false,
    ): array {
        $learner = $asLearner ? $reader : null;
        // A learner's list is filtered below, item by item.
        $hidden = $asLearner ? [] : $this->orgRoles->closedItems($workspace, $reader);
        $wid = $workspace->getId()->getValue()->getBytes();
        $widStr = (string) $workspace->getId();

        $folders = $this->listFolders($workspace);
        $folderNames = [];
        foreach ($folders as $f) {
            $folderNames[$f['id']] = $f['name'];
        }

        $previewExpr = $learner !== null
            ? " LEFT(COALESCE(i.extracted_text, ''), 900) AS preview_source,"
            : " LEFT(COALESCE(NULLIF(i.draft_text, ''), i.extracted_text, ''), 900) AS preview_source,";

        $sql = 'SELECT i.id, i.folder_id, i.created_by, i.kind, i.title, i.description, i.source_url,'
            . ' i.original_name, i.mime_type, i.size_bytes, i.width, i.height, i.tags, i.sop_meta,'
            . ' i.rag_status, i.rag_error, i.chunk_count, i.published_version, i.active, i.pinned, i.learner_visible,'
            . ' i.synced_at, i.created_at, i.updated_at,'
            . ' COALESCE(LENGTH(i.extracted_text), 0) AS text_length,'
            . $previewExpr
            . " CASE WHEN i.kind = 'sop' AND i.draft_text IS NOT NULL AND (i.draft_text != COALESCE(i.extracted_text, '') OR NOT (i.draft_deck <=> i.published_deck)) THEN 1 ELSE 0 END AS has_unpublished_changes,"
            . ' u.first_name AS creator_first, u.last_name AS creator_last'
            . ' FROM kb_item i LEFT JOIN user u ON u.id = i.created_by'
            . ' WHERE i.workspace_id = ?';
        $params = [$wid];
        $types = [ParameterType::BINARY];

        if ($learner !== null) {
            // Non-SOP KB files/notes/URLs/assets are private to creators/RAG by default unless explicitly shared (`learner_visible = 1`).
            $sql .= " AND i.active = 1 AND (i.kind = 'sop' OR i.learner_visible = 1)";
        }

        if ($hidden !== []) {
            $sql .= ' AND i.id NOT IN (?)';
            $params[] = $hidden;
            $types[] = ArrayParameterType::BINARY;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            if ($learner !== null) {
                $sql .= ' AND (i.title LIKE ? OR i.description LIKE ? OR i.original_name LIKE ? OR i.source_url LIKE ? OR i.extracted_text LIKE ? OR CAST(i.tags AS CHAR) LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like);
                array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
            } else {
                $sql .= ' AND (i.title LIKE ? OR i.description LIKE ? OR i.original_name LIKE ? OR i.source_url LIKE ? OR i.extracted_text LIKE ? OR i.draft_text LIKE ? OR CAST(i.tags AS CHAR) LIKE ?)';
                array_push($params, $like, $like, $like, $like, $like, $like, $like);
                array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
            }
        }

        $kind = trim((string) ($filters['kind'] ?? ''));
        if ($kind === 'assets') {
            $sql .= " AND i.kind IN ('image', 'audio', 'video')";
        } elseif ($kind === 'knowledge') {
            $sql .= " AND i.kind IN ('document', 'text', 'url', 'sop')";
        } elseif ($kind === 'presentation') {
            // A presentation is a document of the SOP editor read as slides.
            $sql .= " AND i.kind = 'sop' AND JSON_UNQUOTE(JSON_EXTRACT(i.sop_meta, '$.layout')) = 'slides'";
        } elseif ($kind === 'sop') {
            $sql .= " AND i.kind = 'sop' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(i.sop_meta, '$.layout')), 'document') <> 'slides'";
        } elseif ($kind !== '' && in_array($kind, ['document', 'text', 'url', 'image', 'audio', 'video'], true)) {
            $sql .= ' AND i.kind = ?';
            $params[] = $kind;
            $types[] = ParameterType::STRING;
        }

        $folderId = $filters['folder_id'] ?? null;
        if ($folderId === 'root') {
            $sql .= ' AND i.folder_id IS NULL';
        } elseif (is_string($folderId) && Uuid::isValid($folderId)) {
            $sql .= ' AND i.folder_id = ?';
            $params[] = Uuid::fromString($folderId)->getBytes();
            $types[] = ParameterType::BINARY;
        }

        $createdBy = $filters['created_by'] ?? null;
        if (is_string($createdBy) && Uuid::isValid($createdBy)) {
            $sql .= ' AND i.created_by = ?';
            $params[] = Uuid::fromString($createdBy)->getBytes();
            $types[] = ParameterType::BINARY;
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, ['indexed', 'ready', 'pending', 'failed'], true)) {
            $sql .= ' AND i.rag_status = ?';
            $params[] = $status;
            $types[] = ParameterType::STRING;
        }

        $tag = trim((string) ($filters['tag'] ?? ''));
        if ($tag !== '') {
            $sql .= ' AND JSON_CONTAINS(COALESCE(i.tags, JSON_ARRAY()), ?)';
            $params[] = json_encode($tag, JSON_UNESCAPED_UNICODE);
            $types[] = ParameterType::STRING;
        }

        $sort = match ((string) ($filters['sort'] ?? 'recent')) {
            'title' => 'i.pinned DESC, i.title ASC',
            'size' => 'i.pinned DESC, i.size_bytes DESC, i.updated_at DESC',
            'kind' => 'i.pinned DESC, i.kind ASC, i.title ASC',
            default => 'i.pinned DESC, i.updated_at DESC',
        };
        $sql .= " ORDER BY {$sort} LIMIT 300";

        $rows = $this->db->fetchAllAssociative($sql, $params, $types);
        $readOnly = $asLearner ? [] : $this->orgRoles->closedItems($workspace, $reader, 'edit');
        $items = [];
        foreach ($rows as $row) {
            $myAccess = null;
            if ($learner !== null && (string) ($row['kind'] ?? '') === 'sop') {
                $itemIdStr = Uuid::fromBytes($row['id'])->toString();
                $myAccess = $this->orgRoles->resolveSopAccess(
                    $workspace,
                    $learner,
                    $itemIdStr,
                    'learner',
                    is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
                    (bool) ($row['learner_visible'] ?? false),
                    (int) ($row['published_version'] ?? 0),
                );
                if ($myAccess === 'none') {
                    continue;
                }
            }
            $serialized = $this->serializeItem($row, $widStr, $folderNames);
            if ($myAccess !== null) {
                $serialized['my_access'] = $myAccess;
            }
            $serialized['read_only'] = $asLearner || in_array($row['id'], $readOnly, true);
            $items[] = $serialized;
        }

        // For learners, compute folder counts, folder visibility, tags & creators strictly from learner-visible items (zero private metadata leak).
        if ($learner !== null) {
            $folderCounts = [];
            $allActive = $this->db->fetchAllAssociative(
                "SELECT id, folder_id, created_by, kind, learner_visible, published_version, tags FROM kb_item WHERE workspace_id = ? AND active = 1 AND (kind = 'sop' OR learner_visible = 1)",
                [$wid],
                [ParameterType::BINARY],
            );
            $visibleCreatorBins = [];
            $learnerTagMap = [];
            $visibleItemCount = 0;
            foreach ($allActive as $ar) {
                if ((string) $ar['kind'] === 'sop') {
                    $aid = Uuid::fromBytes($ar['id'])->toString();
                    $acc = $this->orgRoles->resolveSopAccess(
                        $workspace,
                        $learner,
                        $aid,
                        'learner',
                        is_string($ar['created_by'] ?? null) ? $ar['created_by'] : null,
                        (bool) ($ar['learner_visible'] ?? false),
                        (int) ($ar['published_version'] ?? 0),
                    );
                    if ($acc === 'none') {
                        continue;
                    }
                }
                $visibleItemCount++;
                if ($ar['folder_id'] !== null) {
                    $fidStr = Uuid::fromBytes($ar['folder_id'])->toString();
                    $folderCounts[$fidStr] = ($folderCounts[$fidStr] ?? 0) + 1;
                }
                if (is_string($ar['created_by'] ?? null) && strlen($ar['created_by']) === 16) {
                    $visibleCreatorBins[Uuid::fromBytes($ar['created_by'])->toString()] = $ar['created_by'];
                }
                if ($ar['tags'] !== null) {
                    $decoded = json_decode((string) $ar['tags'], true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $t) {
                            if (is_string($t) && $t !== '') {
                                $learnerTagMap[$t] = ($learnerTagMap[$t] ?? 0) + 1;
                            }
                        }
                    }
                }
            }
            // Keep only folders containing at least 1 learner-visible item (or ancestors of such folders).
            $folderById = [];
            foreach ($folders as $f) {
                $folderById[$f['id']] = $f;
            }
            $keepFolders = [];
            foreach ($folderCounts as $fidStr => $_cnt) {
                $cursor = $fidStr;
                $guard = 0;
                while ($cursor !== null && isset($folderById[$cursor]) && $guard < 16) {
                    $keepFolders[$cursor] = true;
                    $cursor = $folderById[$cursor]['parent_id'] ?? null;
                    $guard++;
                }
            }
            $filteredFolders = [];
            foreach ($folders as $f) {
                if (!isset($keepFolders[$f['id']])) {
                    continue;
                }
                $f['items_count'] = $folderCounts[$f['id']] ?? 0;
                $filteredFolders[] = $f;
            }
            $creators = [];
            if ($visibleCreatorBins !== []) {
                $creatorRows = $this->db->fetchAllAssociative(
                    'SELECT id, first_name, last_name FROM user WHERE id IN (?) ORDER BY first_name, last_name',
                    [array_values($visibleCreatorBins)],
                    [\Doctrine\DBAL\ArrayParameterType::BINARY],
                );
                $creators = array_map(static fn(array $r): array => [
                    'id' => Uuid::fromBytes($r['id'])->toString(),
                    'name' => trim("{$r['first_name']} {$r['last_name']}"),
                ], $creatorRows);
            }
            arsort($learnerTagMap);

            return [
                'stats' => [
                    'used_bytes' => 0,
                    'quota_bytes' => self::QUOTA_BYTES,
                    'items_count' => $visibleItemCount,
                    'active_count' => $visibleItemCount,
                    'assets_count' => 0,
                    'urls_count' => 0,
                    'sops_count' => 0,
                    'total_chunks' => 0,
                    'indexed_chunks' => 0,
                    'pending_chunks' => 0,
                    'embeddings_configured' => false,
                    'vector_reachable' => false,
                ],
                'folders' => $filteredFolders,
                'items' => $items,
                'creators' => $creators,
                'tags' => array_keys($learnerTagMap),
            ];
        }

        // Workspace-level totals & facets
        $agg = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS total_items,'
            . ' COALESCE(SUM(size_bytes), 0) AS used_bytes,'
            . ' COALESCE(SUM(chunk_count), 0) AS total_chunks,'
            . " COALESCE(SUM(CASE WHEN kind IN ('image', 'audio', 'video') THEN 1 ELSE 0 END), 0) AS assets_count,"
            . " COALESCE(SUM(CASE WHEN kind = 'url' THEN 1 ELSE 0 END), 0) AS urls_count,"
            . " COALESCE(SUM(CASE WHEN kind = 'sop' THEN 1 ELSE 0 END), 0) AS sops_count,"
            . ' COALESCE(SUM(CASE WHEN active = 1 THEN 1 ELSE 0 END), 0) AS active_count'
            . ' FROM kb_item WHERE workspace_id = ?',
            [$wid],
            [ParameterType::BINARY],
        ) ?: [];

        $indexedChunks = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM kb_chunk WHERE workspace_id = ? AND indexed = 1',
            [$wid],
            [ParameterType::BINARY],
        );
        $pendingChunks = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM kb_chunk WHERE workspace_id = ? AND indexed = 0',
            [$wid],
            [ParameterType::BINARY],
        );

        $creatorRows = $this->db->fetchAllAssociative(
            'SELECT DISTINCT u.id, u.first_name, u.last_name FROM kb_item i INNER JOIN user u ON u.id = i.created_by WHERE i.workspace_id = ? AND i.id NOT IN (?) ORDER BY u.first_name, u.last_name',
            [$wid, $hidden ?: ['']],
            [ParameterType::BINARY, ArrayParameterType::BINARY],
        );
        $creators = array_map(static fn(array $r): array => [
            'id' => Uuid::fromBytes($r['id'])->toString(),
            'name' => trim("{$r['first_name']} {$r['last_name']}"),
        ], $creatorRows);

        // Distinct tags across workspace items
        $tagRows = $this->db->fetchFirstColumn(
            'SELECT tags FROM kb_item WHERE workspace_id = ? AND tags IS NOT NULL AND id NOT IN (?)',
            [$wid, $hidden ?: ['']],
            [ParameterType::BINARY, ArrayParameterType::BINARY],
        );
        $tagMap = [];
        foreach ($tagRows as $rawTags) {
            $decoded = json_decode((string) $rawTags, true);
            if (is_array($decoded)) {
                foreach ($decoded as $t) {
                    if (is_string($t) && $t !== '') {
                        $tagMap[$t] = ($tagMap[$t] ?? 0) + 1;
                    }
                }
            }
        }
        arsort($tagMap);

        return [
            'stats' => [
                'used_bytes' => (int) ($agg['used_bytes'] ?? 0),
                'quota_bytes' => self::QUOTA_BYTES,
                'items_count' => (int) ($agg['total_items'] ?? 0),
                'active_count' => (int) ($agg['active_count'] ?? 0),
                'assets_count' => (int) ($agg['assets_count'] ?? 0),
                'urls_count' => (int) ($agg['urls_count'] ?? 0),
                'sops_count' => (int) ($agg['sops_count'] ?? 0),
                'total_chunks' => (int) ($agg['total_chunks'] ?? 0),
                'indexed_chunks' => $indexedChunks,
                'pending_chunks' => $pendingChunks,
                'embeddings_configured' => $this->embeddings->isConfigured(),
                'vector_reachable' => $this->qdrant->isReachable(),
            ],
            'folders' => $folders,
            'items' => $items,
            'creators' => $creators,
            'tags' => array_keys($tagMap),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function listFolders(WorkspaceEntity $workspace): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            'SELECT f.id, f.parent_id, f.name, f.description, f.created_at, f.updated_at,'
            . ' (SELECT COUNT(*) FROM kb_item i WHERE i.folder_id = f.id) AS items_count'
            . ' FROM kb_folder f WHERE f.workspace_id = ? ORDER BY f.name ASC',
            [$wid],
            [ParameterType::BINARY],
        );

        return array_map(static fn(array $r): array => [
            'id' => Uuid::fromBytes($r['id'])->toString(),
            'parent_id' => $r['parent_id'] === null ? null : Uuid::fromBytes($r['parent_id'])->toString(),
            'name' => (string) $r['name'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'items_count' => (int) $r['items_count'],
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ], $rows);
    }

    /** @return array<string,mixed> */
    public function createFolder(WorkspaceEntity $workspace, UserEntity $user, string $name, ?string $parentId = null, ?string $description = null): array
    {
        $cleanName = mb_substr(trim($name), 0, 120);
        if ($cleanName === '') {
            throw new RuntimeException('Le nom du dossier est requis.');
        }
        $wid = $workspace->getId()->getValue()->getBytes();
        $parentBytes = $this->resolveFolderBytes($wid, $parentId);
        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->db->insert('kb_folder', [
            'id' => $id->getBytes(),
            'workspace_id' => $wid,
            'parent_id' => $parentBytes,
            'created_by' => $user->getId()->getValue()->getBytes(),
            'name' => $cleanName,
            'description' => $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 500) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'parent_id' => ParameterType::BINARY,
            'created_by' => ParameterType::BINARY,
        ]);

        return [
            'id' => $id->toString(),
            'parent_id' => $parentBytes === null ? null : Uuid::fromBytes($parentBytes)->toString(),
            'name' => $cleanName,
            'description' => $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 500) : null,
            'items_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * @param array{name?: string, description?: ?string, parent_id?: ?string} $patch
     * @return array<string,mixed>
     */
    public function updateFolder(WorkspaceEntity $workspace, string $folderId, array $patch): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $fid = $this->requireFolderBytes($wid, $folderId);
        $updates = ['updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
        $types = [];

        if (array_key_exists('name', $patch)) {
            $name = mb_substr(trim((string) $patch['name']), 0, 120);
            if ($name === '') {
                throw new RuntimeException('Le nom du dossier ne peut pas être vide.');
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('description', $patch)) {
            $desc = trim((string) ($patch['description'] ?? ''));
            $updates['description'] = $desc !== '' ? mb_substr($desc, 0, 500) : null;
        }
        if (array_key_exists('parent_id', $patch)) {
            $parentId = $patch['parent_id'];
            if ($parentId === $folderId) {
                throw new RuntimeException('Un dossier ne peut pas être son propre parent.');
            }
            $parentBytes = $this->resolveFolderBytes($wid, is_string($parentId) ? $parentId : null);
            if ($parentBytes !== null && $this->isDescendantFolder($wid, $parentBytes, $fid)) {
                throw new RuntimeException('Impossible de déplacer un dossier dans l\'un de ses sous-dossiers.');
            }
            $updates['parent_id'] = $parentBytes;
            $types['parent_id'] = ParameterType::BINARY;
        }

        $this->db->update('kb_folder', $updates, ['id' => $fid, 'workspace_id' => $wid], $types + ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
        $row = $this->db->fetchAssociative(
            'SELECT f.id, f.parent_id, f.name, f.description, f.created_at, f.updated_at,'
            . ' (SELECT COUNT(*) FROM kb_item i WHERE i.folder_id = f.id) AS items_count'
            . ' FROM kb_folder f WHERE f.id = ? AND f.workspace_id = ?',
            [$fid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'parent_id' => $row['parent_id'] === null ? null : Uuid::fromBytes($row['parent_id'])->toString(),
            'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'items_count' => (int) $row['items_count'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function deleteFolder(WorkspaceEntity $workspace, string $folderId): void
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $fid = $this->requireFolderBytes($wid, $folderId);
        // Move direct items to root before deleting folder (items are preserved, only organization removed).
        $this->db->executeStatement(
            'UPDATE kb_item SET folder_id = NULL WHERE workspace_id = ? AND folder_id = ?',
            [$wid, $fid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $this->db->executeStatement(
            'DELETE FROM kb_folder WHERE workspace_id = ? AND id = ?',
            [$wid, $fid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
    }

    /**
     * Creates a rich authored text / Markdown knowledge entry and indexes it immediately.
     *
     * @param list<string> $tags
     * @return array<string,mixed>
     */
    public function createText(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title,
        string $content,
        ?string $folderId = null,
        ?string $description = null,
        array $tags = [],
        bool $pinned = false,
    ): array {
        $cleanTitle = mb_substr(trim($title), 0, 255);
        $cleanContent = trim($content);
        if ($cleanTitle === '' || $cleanContent === '') {
            throw new RuntimeException('Le titre et le contenu sont requis.');
        }
        $bytes = strlen($cleanContent);
        if ($bytes > self::MAX_TEXT_BYTES) {
            throw new RuntimeException('Le texte dépasse la limite de 512 Ko.');
        }
        $this->assertQuota($workspace, $bytes);

        $wid = $workspace->getId()->getValue()->getBytes();
        $folderBytes = $this->resolveFolderBytes($wid, $folderId);
        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $cleanTags = self::normalizeTags($tags);
        $cleanDesc = $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 2000) : null;

        $this->db->insert('kb_item', [
            'id' => $id->getBytes(),
            'workspace_id' => $wid,
            'folder_id' => $folderBytes,
            'created_by' => $user->getId()->getValue()->getBytes(),
            'kind' => 'text',
            'title' => $cleanTitle,
            'description' => $cleanDesc,
            'mime_type' => 'text/markdown',
            'size_bytes' => $bytes,
            'extracted_text' => $cleanContent,
            'tags' => json_encode($cleanTags, JSON_UNESCAPED_UNICODE),
            'rag_status' => 'pending',
            'active' => 1,
            'pinned' => $pinned ? 1 : 0,
            'content_hash' => hash('sha256', $cleanContent),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'folder_id' => ParameterType::BINARY,
            'created_by' => ParameterType::BINARY,
        ]);

        $this->reindexItem($workspace, $id->toString());

        return $this->getItem($workspace, $id->toString(), null);
    }

    /**
     * Crawls a public HTTP/HTTPS URL safely (SSRF-guarded), extracts structured readable text,
     * and indexes it into the company's Knowledge Base.
     *
     * @param list<string> $tags
     * @return array<string,mixed>
     */
    public function createFromUrl(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $url,
        ?string $title = null,
        ?string $folderId = null,
        ?string $description = null,
        array $tags = [],
    ): array {
        $cleanUrl = trim($url);
        if (!preg_match('#^https?://#i', $cleanUrl) || filter_var($cleanUrl, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('Veuillez saisir une adresse web valide (https://…).');
        }

        $crawled = $this->crawlUrl($cleanUrl);
        $finalTitle = trim((string) $title) !== '' ? mb_substr(trim((string) $title), 0, 255) : $crawled['title'];
        $text = $crawled['text'];
        $bytes = strlen($text);
        $this->assertQuota($workspace, $bytes);

        $wid = $workspace->getId()->getValue()->getBytes();
        $folderBytes = $this->resolveFolderBytes($wid, $folderId);
        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $cleanTags = self::normalizeTags($tags);
        $cleanDesc = $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 2000) : null;

        $this->db->insert('kb_item', [
            'id' => $id->getBytes(),
            'workspace_id' => $wid,
            'folder_id' => $folderBytes,
            'created_by' => $user->getId()->getValue()->getBytes(),
            'kind' => 'url',
            'title' => $finalTitle,
            'description' => $cleanDesc,
            'source_url' => mb_substr($cleanUrl, 0, 2048),
            'mime_type' => $crawled['mime'],
            'size_bytes' => $bytes,
            'extracted_text' => $text,
            'tags' => json_encode($cleanTags, JSON_UNESCAPED_UNICODE),
            'rag_status' => 'pending',
            'active' => 1,
            'pinned' => 0,
            'content_hash' => hash('sha256', $text),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'folder_id' => ParameterType::BINARY,
            'created_by' => ParameterType::BINARY,
        ]);

        $this->reindexItem($workspace, $id->toString());

        return $this->getItem($workspace, $id->toString(), null);
    }

    /**
     * Uploads a company document (PDF, DOCX, TXT, MD, CSV, JSON) or media/visual asset
     * (PNG, JPG, WebP, SVG, MP3, WAV, MP4), stores the original privately, extracts text or
     * image metadata, and indexes it into Qdrant.
     *
     * @param list<string> $tags
     * @param ?string $sopId The process it is imported with: only those who read that process read it
     * @return array<string,mixed>
     */
    public function uploadFile(
        WorkspaceEntity $workspace,
        UserEntity $user,
        UploadedFileInterface $file,
        ?string $folderId = null,
        ?string $title = null,
        ?string $description = null,
        array $tags = [],
        ?string $sopId = null,
    ): array {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Le fichier n\'a pas pu être envoyé.');
        }
        $size = (int) ($file->getSize() ?? 0);
        if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Chaque fichier doit peser au maximum 25 Mo.');
        }
        $this->assertQuota($workspace, $size);

        $originalName = trim((string) ($file->getClientFilename() ?: 'document'));
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $tmp = (string) tempnam(sys_get_temp_dir(), 'kb_up_');

        try {
            $file->moveTo($tmp);
            $bytes = (string) @file_get_contents($tmp);
            $realSize = strlen($bytes);
            if ($realSize === 0 || $realSize > self::MAX_FILE_BYTES) {
                throw new RuntimeException('Fichier vide ou trop volumineux (max 25 Mo).');
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected = strtolower(trim((string) $finfo->buffer($bytes)));
            // Normalize text/zip detection edge cases (.md, .csv, .svg, .docx).
            if ($detected === 'application/zip' && $ext === 'docx') {
                $detected = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            } elseif (($detected === 'text/plain' || $detected === 'application/octet-stream' || $detected === 'text/xml') && isset(self::EXT_FALLBACK_MIME[$ext])) {
                if ($ext === 'svg' && str_contains(strtolower(substr($bytes, 0, 1024)), '<svg')) {
                    $detected = 'image/svg+xml';
                } elseif (in_array($ext, ['md', 'markdown', 'csv', 'json', 'txt'], true)) {
                    $detected = self::EXT_FALLBACK_MIME[$ext];
                }
            } elseif (!isset(self::ALLOWED_MIME[$detected]) && isset(self::EXT_FALLBACK_MIME[$ext]) && str_starts_with($detected, 'text/')) {
                $detected = self::EXT_FALLBACK_MIME[$ext];
            }

            $spec = self::ALLOWED_MIME[$detected] ?? null;
            if ($spec === null) {
                throw new RuntimeException("Format non pris en charge ({$detected}). Formats acceptés : PDF, DOCX, TXT, MD, CSV, JSON, PNG, JPG, WebP, SVG, MP3, WAV, MP4.");
            }

            $kind = $spec['kind'];
            $safeExt = $spec['ext'];
            $id = Uuid::uuid7();
            $widStr = (string) $workspace->getId();
            $safeBase = preg_replace('/[^a-zA-Z0-9._-]+/', '-', pathinfo($originalName, PATHINFO_FILENAME)) ?: 'asset';
            $safeBase = trim($safeBase, '.-') ?: 'asset';
            $storageKey = sprintf('kb/%s/%s/%s.%s', $widStr, $id->toString(), mb_substr($safeBase, 0, 64), $safeExt);

            // Store binary privately (S3/SeaweedFS or local private storage fallback).
            $this->writeBinary($storageKey, $bytes, $detected);

            $width = null;
            $height = null;
            if ($kind === 'image' && $detected !== 'image/svg+xml') {
                $info = @getimagesizefromstring($bytes);
                if (is_array($info) && $info[0] > 0 && $info[1] > 0) {
                    $width = (int) $info[0];
                    $height = (int) $info[1];
                }
            }

            // Extract text for documents (and optionally SVG text labels).
            $extractedText = null;
            $ragError = null;
            $pages = null;
            if ($kind === 'document') {
                try {
                    [$extractedText, $pages] = $this->extractDocumentText($tmp, $bytes, $detected);
                } catch (Throwable $e) {
                    $ragError = mb_substr($e->getMessage(), 0, 480);
                    $this->logger?->warning('kb_extract_failed', ['item' => $id->toString(), 'mime' => $detected, 'reason' => $e->getMessage()]);
                }
            }

            $finalTitle = trim((string) $title) !== ''
                ? mb_substr(trim((string) $title), 0, 255)
                : mb_substr(pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName, 0, 255);
            $cleanDesc = $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 2000) : null;
            $cleanTags = self::normalizeTags($tags);
            $wid = $workspace->getId()->getValue()->getBytes();
            $folderBytes = $this->resolveFolderBytes($wid, $folderId);
            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

            $this->db->insert('kb_item', [
                'id' => $id->getBytes(),
                'workspace_id' => $wid,
                'folder_id' => $folderBytes,
                'sop_id' => $sopId === null ? null : Uuid::fromString($sopId)->getBytes(),
                'created_by' => $user->getId()->getValue()->getBytes(),
                'kind' => $kind,
                'title' => $finalTitle,
                'description' => $cleanDesc,
                'storage_key' => $storageKey,
                'original_name' => mb_substr($originalName, 0, 255),
                'mime_type' => $detected,
                'size_bytes' => $realSize,
                'width' => $width,
                'height' => $height,
                'extracted_text' => $extractedText,
                'tags' => json_encode($cleanTags, JSON_UNESCAPED_UNICODE),
                'rag_status' => $ragError !== null ? 'failed' : 'pending',
                'rag_error' => $ragError,
                'active' => 1,
                'pinned' => 0,
                'content_hash' => hash('sha256', $extractedText ?? $bytes),
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'folder_id' => ParameterType::BINARY,
                'sop_id' => ParameterType::BINARY,
                'created_by' => ParameterType::BINARY,
            ]);

            if ($ragError === null) {
                $this->reindexItem($workspace, $id->toString(), $pages);
            }

            return $this->getItem($workspace, $id->toString(), null);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string,mixed> */
    public function getItem(
        WorkspaceEntity $workspace,
        string $itemId,
        ?UserEntity $reader,
        bool $asLearner = false,
    ): array {
        $learner = $asLearner ? $reader : null;
        $wid = $workspace->getId()->getValue()->getBytes();
        $widStr = (string) $workspace->getId();
        $iid = $this->requireItemBytes($wid, $itemId);
        if (!$asLearner) {
            $this->assertOpen($workspace, $iid, $reader);
        }

        $row = $this->db->fetchAssociative(
            'SELECT i.*, COALESCE(LENGTH(i.extracted_text), 0) AS text_length,'
            . " CASE WHEN i.kind = 'sop' AND i.draft_text IS NOT NULL AND (i.draft_text != COALESCE(i.extracted_text, '') OR NOT (i.draft_deck <=> i.published_deck)) THEN 1 ELSE 0 END AS has_unpublished_changes,"
            . ' u.first_name AS creator_first, u.last_name AS creator_last,'
            . ' f.name AS folder_name'
            . ' FROM kb_item i'
            . ' LEFT JOIN user u ON u.id = i.created_by'
            . ' LEFT JOIN kb_folder f ON f.id = i.folder_id AND f.workspace_id = i.workspace_id'
            . ' WHERE i.id = ? AND i.workspace_id = ?',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            throw new RuntimeException('Élément introuvable dans la base de connaissances.');
        }

        if ($learner !== null) {
            if (!(bool) ($row['active'] ?? false)) {
                throw new RuntimeException('Vous n’avez pas accès à cet élément.');
            }
            if ((string) ($row['kind'] ?? '') === 'sop') {
                $acc = $this->orgRoles->resolveSopAccess(
                    $workspace,
                    $learner,
                    $itemId,
                    'learner',
                    is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
                    (bool) ($row['learner_visible'] ?? false),
                    (int) ($row['published_version'] ?? 0),
                );
                if ($acc === 'none') {
                    throw new RuntimeException('Vous n’avez pas accès à cet élément.');
                }
            } elseif (!(bool) ($row['learner_visible'] ?? false)) {
                throw new RuntimeException('Vous n’avez pas accès à cet élément.');
            }
        }

        $folderNames = $row['folder_id'] !== null && is_string($row['folder_name'] ?? null)
            ? [Uuid::fromBytes($row['folder_id'])->toString() => $row['folder_name']]
            : [];
        $data = $this->serializeItem($row, $widStr, $folderNames);
        $data['extracted_text'] = $row['extracted_text'] === null ? null : (string) $row['extracted_text'];

        if ($learner !== null) {
            $data['chunks'] = [];

            return $data;
        }

        $chunks = $this->db->fetchAllAssociative(
            'SELECT id, position, label, body, page, indexed FROM kb_chunk WHERE item_id = ? AND workspace_id = ? ORDER BY position ASC LIMIT 40',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $data['chunks'] = array_map(static fn(array $c): array => [
            'id' => Uuid::fromBytes($c['id'])->toString(),
            'position' => (int) $c['position'],
            'label' => (string) $c['label'],
            'body' => (string) $c['body'],
            'page' => $c['page'] === null ? null : (int) $c['page'],
            'indexed' => (bool) $c['indexed'],
        ], $chunks);

        return $data;
    }

    /**
     * Updates item metadata, folder, tags, active/pinned toggles, or authored text content.
     *
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public function updateItem(WorkspaceEntity $workspace, string $itemId, array $patch, ?UserEntity $actor): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = $this->requireItemBytes($wid, $itemId);
        // Sharing it with the learners would open it to whoever did.
        $this->assertOpen($workspace, $iid, $actor, 'edit');
        $current = $this->db->fetchAssociative(
            'SELECT kind, title, description, extracted_text, active FROM kb_item WHERE id = ? AND workspace_id = ?',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$current) {
            throw new RuntimeException('Élément introuvable.');
        }

        $updates = ['updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
        $types = [];
        $needsReindex = false;

        if (array_key_exists('title', $patch)) {
            $title = mb_substr(trim((string) $patch['title']), 0, 255);
            if ($title === '') {
                throw new RuntimeException('Le titre ne peut pas être vide.');
            }
            $updates['title'] = $title;
            $needsReindex = true;
        }
        if (array_key_exists('description', $patch)) {
            $desc = trim((string) ($patch['description'] ?? ''));
            $updates['description'] = $desc !== '' ? mb_substr($desc, 0, 2000) : null;
            $needsReindex = true;
        }
        if (array_key_exists('folder_id', $patch)) {
            $folderId = is_string($patch['folder_id']) ? $patch['folder_id'] : null;
            $updates['folder_id'] = $this->resolveFolderBytes($wid, $folderId);
            $types['folder_id'] = ParameterType::BINARY;
            $needsReindex = true;
        }
        if (array_key_exists('tags', $patch) && is_array($patch['tags'])) {
            $updates['tags'] = json_encode(self::normalizeTags($patch['tags']), JSON_UNESCAPED_UNICODE);
            $needsReindex = true;
        }
        if (array_key_exists('pinned', $patch)) {
            $updates['pinned'] = $patch['pinned'] ? 1 : 0;
        }
        if (array_key_exists('learner_visible', $patch)) {
            $updates['learner_visible'] = $patch['learner_visible'] ? 1 : 0;
        }
        if (array_key_exists('active', $patch)) {
            $updates['active'] = $patch['active'] ? 1 : 0;
            $needsReindex = true;
        }
        if (array_key_exists('extracted_text', $patch) && $current['kind'] === 'text') {
            $text = trim((string) $patch['extracted_text']);
            if ($text === '') {
                throw new RuntimeException('Le contenu du texte ne peut pas être vide.');
            }
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                throw new RuntimeException('Le texte dépasse la limite de 512 Ko.');
            }
            $updates['extracted_text'] = $text;
            $updates['size_bytes'] = strlen($text);
            $updates['content_hash'] = hash('sha256', $text);
            $needsReindex = true;
        }

        $this->db->update('kb_item', $updates, ['id' => $iid, 'workspace_id' => $wid], $types + ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);

        if ($needsReindex) {
            $activeNow = array_key_exists('active', $updates) ? (bool) $updates['active'] : (bool) $current['active'];
            if (!$activeNow) {
                $this->qdrant->forgetItem((string) $workspace->getId(), $itemId);
                $this->db->executeStatement('UPDATE kb_chunk SET indexed = 0 WHERE item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
            } else {
                $this->reindexItem($workspace, $itemId);
            }
        }

        return $this->getItem($workspace, $itemId, null);
    }

    public function deleteItem(WorkspaceEntity $workspace, string $itemId, ?UserEntity $actor): void
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = $this->requireItemBytes($wid, $itemId);
        $this->assertOpen($workspace, $iid, $actor, 'edit');
        // The pictures imported with a process open to every creator stay in the base, open to them too.
        $this->db->executeStatement(
            'UPDATE kb_item SET sop_id = NULL WHERE sop_id = ? AND workspace_id = ? AND NOT EXISTS (SELECT 1 FROM kb_sop_access WHERE kb_item_id = ?)',
            [$iid, $wid, $iid],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        $storageKey = $this->db->fetchOne(
            'SELECT storage_key FROM kb_item WHERE id = ? AND workspace_id = ?',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $this->qdrant->forgetItem((string) $workspace->getId(), $itemId);
        $this->db->executeStatement('DELETE FROM kb_sop_access WHERE kb_item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM kb_sop_presence WHERE kb_item_id = ?', [$iid], [ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM kb_sop_comment WHERE item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM kb_chunk WHERE item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->executeStatement('DELETE FROM kb_item WHERE id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);

        if (is_string($storageKey) && $storageKey !== '') {
            $this->deleteBinary($storageKey);
        }
        $slides = dirname(self::slidesKey((string) $workspace->getId(), $itemId, 0)) . '/';
        if ($this->store->isConfigured()) {
            $this->store->deletePrefix($slides);
        } else {
            array_map('unlink', glob($this->localPath($slides) . '*.pdf') ?: []);
        }
    }

    /** Keeps the printed slides of a published version, for the Agents Live that present it. */
    public function keepSlides(string $workspaceId, string $itemId, int $version, string $pdf): void
    {
        $this->writeBinary(self::slidesKey($workspaceId, $itemId, $version), $pdf, 'application/pdf');
    }

    public function readSlides(string $workspaceId, string $itemId, int $version): string
    {
        return $this->readBinary(self::slidesKey($workspaceId, $itemId, $version));
    }

    private static function slidesKey(string $workspaceId, string $itemId, int $version): string
    {
        return sprintf('workspaces/%s/decks/%s/v%d.pdf', $workspaceId, strtolower($itemId), $version);
    }

    /**
     * Reads the pictures a document of the workspace shows, by their address in the app: null for any other address.
     *
     * @return Closure(string): ?string
     */
    public function documentImages(WorkspaceEntity $workspace): Closure
    {
        $workspaceId = (string) $workspace->getId();
        $widBytes = $workspace->getId()->getValue()->getBytes();

        return function (string $url) use ($workspaceId, $widBytes): ?string {
            $path = parse_url($url, PHP_URL_PATH);
            if (!is_string($path) || $path === '') {
                return null;
            }
            // 1. Live SOP captures: /api/workspaces/{wid}/knowledge/captures/{safe}.png
            if (preg_match('#^/api/workspaces/([^/]+)/knowledge/captures/([a-f0-9]{12}_cap_[a-z0-9_-]{1,64}\.png)$#i', $path, $m) === 1) {
                if (strtolower($m[1]) !== strtolower($workspaceId)) {
                    return null;
                }
                $key = sprintf('workspaces/%s/captures/%s', $workspaceId, strtolower($m[2]));
                try {
                    $bytes = $this->readBinary($key);
                    if ($bytes !== '') {
                        return 'data:image/png;base64,' . base64_encode($bytes);
                    }
                } catch (Throwable) {
                    return null;
                }
            }
            // 2. Knowledge Base image assets: /api/workspaces/{wid}/knowledge/items/{kid}/file
            if (preg_match('#^/api/workspaces/([^/]+)/knowledge/(?:items/)?([0-9a-f-]{36})/file$#i', $path, $m) === 1) {
                if (strtolower($m[1]) !== strtolower($workspaceId) || !Uuid::isValid($m[2])) {
                    return null;
                }
                $row = $this->db->fetchAssociative(
                    'SELECT storage_key, mime_type FROM kb_item WHERE id = ? AND workspace_id = ?',
                    [Uuid::fromString($m[2])->getBytes(), $widBytes],
                    [ParameterType::BINARY, ParameterType::BINARY],
                );
                if (is_array($row) && is_string($row['storage_key'] ?? null) && $row['storage_key'] !== '') {
                    $mime = strtolower((string) ($row['mime_type'] ?? ''));
                    if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
                        try {
                            $bytes = $this->readBinary($row['storage_key']);
                            if ($bytes !== '') {
                                return 'data:' . $mime . ';base64,' . base64_encode($bytes);
                            }
                        } catch (Throwable) {
                            return null;
                        }
                    }
                }
            }

            return null;
        };
    }

    /**
     * Reads raw binary bytes + metadata of an uploaded file/asset for streaming or copying to 2D video studio.
     *
     * @return array{bytes: string, mime: string, name: string, kind: string, title: string, width: ?int, height: ?int}
     */
    public function readAssetBinary(
        WorkspaceEntity $workspace,
        string $itemId,
        ?UserEntity $reader,
        bool $asLearner = false,
    ): array {
        $learner = $asLearner ? $reader : null;
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = $this->requireItemBytes($wid, $itemId);
        if (!$asLearner) {
            $this->assertOpen($workspace, $iid, $reader);
        }
        $sql = 'SELECT kind, title, storage_key, original_name, mime_type, width, height, active, learner_visible, created_by, published_version FROM kb_item WHERE id = ? AND workspace_id = ?';
        if ($learner !== null) {
            $sql .= ' AND active = 1';
        }
        $row = $this->db->fetchAssociative(
            $sql,
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row || !is_string($row['storage_key'] ?? null) || $row['storage_key'] === '') {
            throw new RuntimeException('Cet élément ne possède pas de fichier téléchargeable.');
        }
        if ($learner !== null) {
            if ((string) ($row['kind'] ?? '') === 'sop') {
                $acc = $this->orgRoles->resolveSopAccess(
                    $workspace,
                    $learner,
                    $itemId,
                    'learner',
                    is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
                    (bool) ($row['learner_visible'] ?? false),
                    (int) ($row['published_version'] ?? 0),
                );
                if ($acc === 'none') {
                    throw new RuntimeException('Vous n’avez pas accès à cet élément.');
                }
            } elseif (!(bool) ($row['learner_visible'] ?? false)) {
                // A picture kept private is still seen where it is published: in the documents this person can read.
                $shown = str_starts_with((string) ($row['mime_type'] ?? ''), 'image/')
                    && $this->accessibleLearnerSopIds($workspace, $learner, 'learner', $this->orgRoles, $itemId) !== [];
                if (!$shown) {
                    throw new RuntimeException('Vous n’avez pas accès à cet élément.');
                }
            }
        }

        return [
            'bytes' => $this->readBinary($row['storage_key']),
            'mime' => (string) ($row['mime_type'] ?: 'application/octet-stream'),
            'name' => (string) ($row['original_name'] ?: 'asset'),
            'kind' => (string) $row['kind'],
            'title' => (string) $row['title'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
            'height' => $row['height'] === null ? null : (int) $row['height'],
        ];
    }

    /**
     * Re-crawls active URL items (detecting content changes via SHA-256) and indexes any pending
     * RAG chunks into Qdrant. Can target either a single item or the entire workspace.
     *
     * @return array{urls_checked: int, urls_updated: int, items_reindexed: int, errors: list<array{id: string, title: string, error: string}>}
     */
    public function sync(WorkspaceEntity $workspace, ?UserEntity $actor, ?string $itemId = null): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $urlsChecked = 0;
        $urlsUpdated = 0;
        $itemsReindexed = 0;
        $errors = [];

        $sql = 'SELECT id, kind, title, source_url, content_hash, rag_status FROM kb_item WHERE workspace_id = ? AND active = 1';
        $params = [$wid];
        $types = [ParameterType::BINARY];
        if ($itemId !== null && Uuid::isValid($itemId)) {
            $sql .= ' AND id = ?';
            $params[] = Uuid::fromString($itemId)->getBytes();
            $types[] = ParameterType::BINARY;
        }
        // Its answer names the items that failed.
        $hidden = $this->orgRoles->closedItems($workspace, $actor);
        if ($hidden !== []) {
            $sql .= ' AND id NOT IN (?)';
            $params[] = $hidden;
            $types[] = ArrayParameterType::BINARY;
        }
        $rows = $this->db->fetchAllAssociative($sql, $params, $types);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $idStr = Uuid::fromBytes($row['id'])->toString();
            if ($row['kind'] === 'url' && is_string($row['source_url'] ?? null) && $row['source_url'] !== '') {
                $urlsChecked++;
                try {
                    $crawled = $this->crawlUrl($row['source_url']);
                    $hash = hash('sha256', $crawled['text']);
                    if ($hash !== (string) $row['content_hash']) {
                        $this->db->update('kb_item', [
                            'extracted_text' => $crawled['text'],
                            'size_bytes' => strlen($crawled['text']),
                            'content_hash' => $hash,
                            'rag_error' => null,
                            'synced_at' => $now,
                            'updated_at' => $now,
                        ], ['id' => $row['id'], 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
                        $this->reindexItem($workspace, $idStr);
                        $urlsUpdated++;
                        $itemsReindexed++;
                    } else {
                        $this->db->update('kb_item', ['synced_at' => $now, 'rag_error' => null], ['id' => $row['id'], 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
                        if ($row['rag_status'] !== 'indexed') {
                            $this->reindexItem($workspace, $idStr);
                            $itemsReindexed++;
                        }
                    }
                } catch (Throwable $e) {
                    $msg = mb_substr($e->getMessage(), 0, 480);
                    $this->db->update('kb_item', ['rag_status' => 'failed', 'rag_error' => $msg, 'updated_at' => $now], ['id' => $row['id'], 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
                    $errors[] = ['id' => $idStr, 'title' => (string) $row['title'], 'error' => $msg];
                }
                continue;
            }

            if ($itemId !== null || $row['rag_status'] !== 'indexed') {
                try {
                    $this->reindexItem($workspace, $idStr);
                    $itemsReindexed++;
                } catch (Throwable $e) {
                    $errors[] = ['id' => $idStr, 'title' => (string) $row['title'], 'error' => mb_substr($e->getMessage(), 0, 480)];
                }
            }
        }

        return [
            'urls_checked' => $urlsChecked,
            'urls_updated' => $urlsUpdated,
            'items_reindexed' => $itemsReindexed,
            'errors' => $errors,
        ];
    }

    /**
     * Hybrid RAG search over all active items in a workspace's Knowledge Base.
     * Uses Qdrant dense+sparse RRF fusion when reachable, seamlessly falling back to MySQL lexical
     * token scoring when Qdrant is offline or hasn't received points yet.
     *
     * @param array{kind?: ?string, folder_id?: ?string, tag?: ?string, item_ids?: ?list<string>} $filters
     * @return array{mode: string, chunks: list<array<string,mixed>>, assets: list<array<string,mixed>>}
     */
    public function search(WorkspaceEntity $workspace, string $query, ?UserEntity $reader, array $filters = [], int $limit = 8): array
    {
        $query = trim($query);
        if ($query === '') {
            return ['mode' => 'empty', 'chunks' => [], 'assets' => []];
        }
        $hidden = $this->orgRoles->closedItems($workspace, $reader);
        $limit = max(1, min(20, $limit));
        $wid = $workspace->getId()->getValue()->getBytes();
        $widStr = (string) $workspace->getId();

        $kinds = $this->resolveSearchKinds($filters['kind'] ?? null);
        $folderBytes = is_string($filters['folder_id'] ?? null) && Uuid::isValid($filters['folder_id'])
            ? Uuid::fromString($filters['folder_id'])->getBytes()
            : null;
        $tag = trim((string) ($filters['tag'] ?? ''));

        $itemIdsStr = null;
        $itemIdBytes = null;
        if (array_key_exists('item_ids', $filters) && is_array($filters['item_ids'])) {
            $validIds = [];
            $validBytes = [];
            foreach ($filters['item_ids'] as $rawId) {
                if (is_string($rawId) && Uuid::isValid(trim($rawId))) {
                    $clean = strtolower(trim($rawId));
                    $validIds[$clean] = $clean;
                    $validBytes[$clean] = Uuid::fromString($clean)->getBytes();
                }
            }
            if ($validIds === []) {
                return ['mode' => 'empty', 'chunks' => [], 'assets' => []];
            }
            $itemIdsStr = array_values($validIds);
            $itemIdBytes = array_values($validBytes);
        }

        $mode = 'lexical';
        $hits = [];

        // 1. Try Qdrant hybrid (dense + sparse) vector search first.
        try {
            $meaning = null;
            $model = $this->embeddings->model();
            // While the files are read again by another model: the words alone.
            $mixed = 'SELECT 1 FROM kb_chunk c JOIN kb_item i ON i.id = c.item_id WHERE i.active = 1 AND c.embedding_model <> ? LIMIT 1';
            if ($this->embeddings->isConfigured($model) && $this->db->fetchOne($mixed, [$model]) === false) {
                try {
                    $meaning = $this->embeddings->embed([$query], true, $model)[0] ?? null;
                } catch (Throwable $e) {
                    $this->logger?->warning('kb_query_embed_failed', ['reason' => $e->getMessage()]);
                }
            }
            $qHits = $this->qdrant->search($widStr, $kinds, $meaning, Words::vector($query), $limit * 2, $itemIdsStr);
            if ($qHits !== []) {
                $mode = $meaning !== null ? 'hybrid' : 'sparse';
                $ids = array_map(static fn(array $h): string => Uuid::fromString($h['id'])->getBytes(), $qHits);
                $rows = $this->fetchChunksByIds($wid, $ids, $folderBytes, $tag, $itemIdBytes, $hidden);
                $byId = [];
                foreach ($rows as $r) {
                    $byId[Uuid::fromBytes($r['chunk_id'])->toString()] = $r;
                }
                foreach ($qHits as $h) {
                    $r = $byId[$h['id']] ?? null;
                    if ($r !== null) {
                        $hits[] = $this->serializeSearchHit($r, $widStr, (float) $h['score']);
                    }
                    if (count($hits) >= $limit) {
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $this->logger?->info('kb_qdrant_fallback_lexical', ['reason' => $e->getMessage()]);
        }

        // 2. Fallback or supplement via MySQL lexical token scoring (guarantees instant results).
        if ($hits === []) {
            $hits = $this->lexicalSearch($wid, $widStr, $query, $kinds, $folderBytes, $tag, $limit, $itemIdBytes, $hidden);
            $mode = 'lexical';
        }

        // 3. Collect matching active visual/media assets so Claude can import real company assets directly.
        $assets = $this->searchAssets($wid, $widStr, $query, $folderBytes, $tag, 8, $itemIdBytes, $hidden);

        return [
            'mode' => $mode,
            'chunks' => $hits,
            'assets' => $assets,
        ];
    }

    /**
     * Lists active visual/media assets in the workspace (for Creator AI `use_knowledge_asset`).
     *
     * @return list<array<string,mixed>>
     */
    public function listActiveAssets(WorkspaceEntity $workspace, ?UserEntity $reader, ?string $folderId = null, ?string $tag = null, int $limit = 30): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $widStr = (string) $workspace->getId();
        $sql = "SELECT i.id, i.folder_id, i.kind, i.title, i.description, i.original_name, i.mime_type, i.size_bytes, i.width, i.height, i.tags, i.pinned, f.name AS folder_name"
            . " FROM kb_item i LEFT JOIN kb_folder f ON f.id = i.folder_id"
            . " WHERE i.workspace_id = ? AND i.active = 1 AND i.kind IN ('image', 'audio', 'video') AND i.id NOT IN (?)";
        $params = [$wid, $this->orgRoles->closedItems($workspace, $reader) ?: ['']];
        $types = [ParameterType::BINARY, ArrayParameterType::BINARY];

        if ($folderId !== null && Uuid::isValid($folderId)) {
            $sql .= ' AND i.folder_id = ?';
            $params[] = Uuid::fromString($folderId)->getBytes();
            $types[] = ParameterType::BINARY;
        }
        if ($tag !== null && trim($tag) !== '') {
            $sql .= ' AND JSON_CONTAINS(COALESCE(i.tags, JSON_ARRAY()), ?)';
            $params[] = json_encode(trim($tag), JSON_UNESCAPED_UNICODE);
            $types[] = ParameterType::STRING;
        }
        $sql .= ' ORDER BY i.pinned DESC, i.updated_at DESC LIMIT ' . max(1, min(60, $limit));

        $rows = $this->db->fetchAllAssociative($sql, $params, $types);

        return array_map(static fn(array $r): array => [
            'id' => Uuid::fromBytes($r['id'])->toString(),
            'kind' => (string) $r['kind'],
            'title' => (string) $r['title'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'folder' => $r['folder_name'] === null ? null : (string) $r['folder_name'],
            'original_name' => $r['original_name'] === null ? null : (string) $r['original_name'],
            'mime_type' => $r['mime_type'] === null ? null : (string) $r['mime_type'],
            'size_bytes' => (int) $r['size_bytes'],
            'width' => $r['width'] === null ? null : (int) $r['width'],
            'height' => $r['height'] === null ? null : (int) $r['height'],
            'tags' => self::decodeTags($r['tags'] ?? null),
            'pinned' => (bool) $r['pinned'],
            'file_url' => sprintf('/api/workspaces/%s/knowledge/items/%s/file', $widStr, Uuid::fromBytes($r['id'])->toString()),
        ], $rows);
    }

    /**
     * Compact summary injected into Creator Chat system prompt so Claude immediately knows
     * what proprietary docs and real company visual assets exist in the Knowledge Base.
     */
    public function promptSummary(WorkspaceEntity $workspace, ?UserEntity $reader): string
    {
        try {
            $hidden = $this->orgRoles->closedItems($workspace, $reader) ?: [''];
            $wid = $workspace->getId()->getValue()->getBytes();
            $counts = $this->db->fetchAssociative(
                'SELECT COUNT(*) AS total,'
                . " COALESCE(SUM(CASE WHEN kind IN ('document', 'text', 'url') THEN 1 ELSE 0 END), 0) AS docs,"
                . " COALESCE(SUM(CASE WHEN kind = 'sop' AND published_version > 0 THEN 1 ELSE 0 END), 0) AS sops,"
                . " COALESCE(SUM(CASE WHEN kind IN ('image', 'audio', 'video') THEN 1 ELSE 0 END), 0) AS assets"
                . ' FROM kb_item WHERE workspace_id = ? AND active = 1 AND id NOT IN (?)',
                [$wid, $hidden],
                [ParameterType::BINARY, ArrayParameterType::BINARY],
            );
            $total = (int) ($counts['total'] ?? 0);
            if ($total === 0) {
                return '';
            }

            $folders = $this->db->fetchFirstColumn(
                'SELECT name FROM kb_folder WHERE workspace_id = ? ORDER BY name ASC LIMIT 12',
                [$wid],
                [ParameterType::BINARY],
            );

            $sopsCount = (int) ($counts['sops'] ?? 0);
            $lines = [
                sprintf(
                    "\n\nBase de connaissances, Process SOP & Assets de l'entreprise (%d documents/URLs/notes, %d process SOP publiés en RAG, %d assets médias/visuels actifs%s) :",
                    (int) ($counts['docs'] ?? 0),
                    $sopsCount,
                    (int) ($counts['assets'] ?? 0),
                    $folders !== [] ? ' ; dossiers : ' . implode(', ', $folders) : '',
                ),
                "- Utilise `search_knowledge_base` avant de répondre à une question métier ou de concevoir un cours, un tuto filmé, une démo live, un quiz ou une vidéo 2D : appuie-toi sur les SOP et procédures internes pour respecter les étapes réelles, rôles, seuils et outils de l'entreprise.",
                "- Utilise `use_knowledge_asset` pour lire un SOP ou document complet ou importer directement les vrais logos, photos et captures de l'entreprise dans `make_film`.",
            ];

            // Surface published SOPs, pinned docs, and visual assets directly.
            $highlights = $this->db->fetchAllAssociative(
                "SELECT id, kind, title, description, width, height, tags, sop_meta, published_version, pinned FROM kb_item"
                . " WHERE workspace_id = ? AND active = 1 AND id NOT IN (?) AND ((kind = 'sop' AND published_version > 0) OR pinned = 1 OR kind IN ('image', 'audio', 'video'))"
                . " ORDER BY CASE WHEN kind = 'sop' THEN 0 ELSE 1 END ASC, pinned DESC, updated_at DESC LIMIT 16",
                [$wid, $hidden],
                [ParameterType::BINARY, ArrayParameterType::BINARY],
            );
            foreach ($highlights as $h) {
                $idStr = Uuid::fromBytes($h['id'])->toString();
                $tags = self::decodeTags($h['tags'] ?? null);
                $dims = $h['width'] && $h['height'] ? " {$h['width']}×{$h['height']}" : '';
                $ver = $h['kind'] === 'sop' && (int) ($h['published_version'] ?? 0) > 0
                    ? ' v' . (int) $h['published_version']
                    : '';
                $tagStr = $tags !== [] ? ' [' . implode(', ', array_slice($tags, 0, 4)) . ']' : '';
                $desc = is_string($h['description'] ?? null) && trim($h['description']) !== ''
                    ? ' — ' . mb_substr(trim($h['description']), 0, 90)
                    : '';
                $lines[] = sprintf('- [%s%s%s] `%s` : %s%s%s', $h['kind'], $ver, $dims, $idStr, $h['title'], $tagStr, $desc);
            }

            return implode("\n", $lines);
        } catch (Throwable) {
            return '';
        }
    }

    /** Rebuilds chunks & Qdrant vectors for an item (public entry point used by SopStudio on Publish). */
    public function reindexPublicItem(WorkspaceEntity $workspace, string $itemId): void
    {
        $this->reindexItem($workspace, $itemId);
    }

    /**
     * Rebuilds chunks, embeddings, and Qdrant points for one Knowledge Base item.
     *
     * @param list<array{page: ?int, text: string}>|null $pages
     */
    private function reindexItem(WorkspaceEntity $workspace, string $itemId, ?array $pages = null): void
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $widStr = (string) $workspace->getId();
        $iid = Uuid::fromString($itemId)->getBytes();

        $row = $this->db->fetchAssociative(
            'SELECT i.id, i.kind, i.title, i.description, i.source_url, i.original_name, i.width, i.height,'
            . ' i.extracted_text, i.tags, i.sop_meta, i.published_version, i.active, f.name AS folder_name'
            . ' FROM kb_item i LEFT JOIN kb_folder f ON f.id = i.folder_id'
            . ' WHERE i.id = ? AND i.workspace_id = ?',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            return;
        }

        // RAG purity rule: unpublished SOP drafts (published_version = 0) are never indexed in Qdrant.
        if ($row['kind'] === 'sop' && (int) ($row['published_version'] ?? 0) <= 0) {
            $this->qdrant->forgetItem($widStr, $itemId);
            $this->db->executeStatement('DELETE FROM kb_chunk WHERE item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
            $this->db->update('kb_item', ['chunk_count' => 0, 'rag_status' => 'ready', 'rag_error' => null], ['id' => $iid, 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
            return;
        }

        $verSuffix = $row['kind'] === 'sop' && (int) ($row['published_version'] ?? 0) > 0
            ? ' (v' . (int) $row['published_version'] . ')'
            : '';
        $baseTitle = $row['kind'] === 'sop' ? 'SOP : ' . (string) $row['title'] . $verSuffix : (string) $row['title'];
        $prefix = $row['folder_name'] ? "{$row['folder_name']} › {$baseTitle}" : $baseTitle;
        $tags = self::decodeTags($row['tags'] ?? null);
        $sopMeta = self::decodeJsonAssoc($row['sop_meta'] ?? null);
        $sopMetaParts = [];
        if ($row['kind'] === 'sop') {
            if (!empty($sopMeta['owner'])) {
                $sopMetaParts[] = 'Propriétaire : ' . (string) $sopMeta['owner'];
            }
            if (!empty($sopMeta['roles'])) {
                $sopMetaParts[] = 'Rôles : ' . (is_array($sopMeta['roles']) ? implode(', ', $sopMeta['roles']) : (string) $sopMeta['roles']);
            }
            if (!empty($sopMeta['tools'])) {
                $sopMetaParts[] = 'Outils : ' . (is_array($sopMeta['tools']) ? implode(', ', $sopMeta['tools']) : (string) $sopMeta['tools']);
            }
            if (!empty($sopMeta['frequency'])) {
                $sopMetaParts[] = 'Fréquence : ' . (string) $sopMeta['frequency'];
            }
            if (!empty($sopMeta['sla'])) {
                $sopMetaParts[] = 'SLA : ' . (string) $sopMeta['sla'];
            }
        }
        $metaLine = trim(implode(' · ', array_filter([
            $baseTitle,
            $row['description'] ? (string) $row['description'] : '',
            $sopMetaParts !== [] ? implode(' · ', $sopMetaParts) : '',
            $tags !== [] ? 'Tags: ' . implode(', ', $tags) : '',
            $row['width'] && $row['height'] ? "Dimensions: {$row['width']}x{$row['height']}" : '',
            $row['original_name'] ? "Fichier: {$row['original_name']}" : '',
        ])));

        $chunks = [];
        if ($pages !== null && $pages !== []) {
            foreach ($pages as $p) {
                $label = $p['page'] !== null ? "{$prefix}, page {$p['page']}" : $prefix;
                foreach (KnowledgeSources::passages((string) $p['text']) as $passage) {
                    $chunks[] = ['label' => mb_substr($label, 0, 500), 'body' => $passage, 'page' => $p['page']];
                }
            }
        } elseif ($row['kind'] === 'sop' && is_string($row['extracted_text'] ?? null) && trim($row['extracted_text']) !== '') {
            foreach (self::splitMarkdownSections($row['extracted_text']) as $sec) {
                $secLabel = $sec['heading'] !== '' ? "{$prefix} › {$sec['heading']}" : $prefix;
                foreach (KnowledgeSources::passages($sec['body']) as $passage) {
                    $chunks[] = ['label' => mb_substr($secLabel, 0, 500), 'body' => $passage, 'page' => null];
                }
            }
        } elseif (is_string($row['extracted_text'] ?? null) && trim($row['extracted_text']) !== '') {
            foreach (KnowledgeSources::passages($row['extracted_text']) as $passage) {
                $chunks[] = ['label' => mb_substr($prefix, 0, 500), 'body' => $passage, 'page' => null];
            }
        }

        // Always index a searchable metadata chunk for visual/media assets (or docs with rich descriptions/tags).
        if ($chunks === [] && $metaLine !== '') {
            $chunks[] = ['label' => mb_substr($prefix, 0, 500), 'body' => $metaLine, 'page' => null];
        } elseif ($metaLine !== '' && ($row['description'] || $tags !== [])) {
            array_unshift($chunks, ['label' => mb_substr($prefix, 0, 500), 'body' => $metaLine, 'page' => null]);
        }

        $chunks = array_slice($chunks, 0, self::MAX_CHUNKS_PER_ITEM);

        // Preserve unchanged embeddings by hash when re-indexing.
        $keptEmbeddings = [];
        $model = $this->embeddings->model();
        foreach ($this->db->fetchAllAssociative('SELECT hash, embedding FROM kb_chunk WHERE item_id = ? AND workspace_id = ? AND embedding_model = ?', [$iid, $wid, $model], [ParameterType::BINARY, ParameterType::BINARY]) as $old) {
            $keptEmbeddings[(string) $old['hash']] = (string) $old['embedding'];
        }

        $this->qdrant->forgetItem($widStr, $itemId);
        $this->db->executeStatement('DELETE FROM kb_chunk WHERE item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);

        if ($chunks === []) {
            $this->db->update('kb_item', ['chunk_count' => 0, 'rag_status' => 'ready', 'rag_error' => null], ['id' => $iid, 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);

            return;
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $inserted = [];
        $needEmbedIndices = [];
        foreach ($chunks as $pos => $ch) {
            $cid = Uuid::uuid7();
            $hash = hash('sha256', $ch['label'] . "\0" . $ch['body']);
            $cached = $keptEmbeddings[$hash] ?? null;
            $inserted[] = [
                'uuid' => $cid,
                'position' => $pos,
                'label' => $ch['label'],
                'body' => $ch['body'],
                'page' => $ch['page'],
                'hash' => $hash,
                'embedding' => $cached,
            ];
            if ($cached === null) {
                $needEmbedIndices[] = $pos;
            }
        }

        // Compute dense embeddings in batches when its model is configured.
        if ($this->embeddings->isConfigured($model) && $needEmbedIndices !== []) {
            foreach (array_chunk($needEmbedIndices, self::EMBED_BATCH) as $batch) {
                $inputs = array_map(static fn(int $i): string => "{$inserted[$i]['label']}\n{$inserted[$i]['body']}", $batch);
                try {
                    $vectors = $this->embeddings->embed($inputs, model: $model);
                    foreach ($batch as $idx => $pos) {
                        if (isset($vectors[$idx])) {
                            $inserted[$pos]['embedding'] = Embeddings::pack($vectors[$idx]);
                        }
                    }
                } catch (Throwable $e) {
                    $this->logger?->warning('kb_embed_failed', ['item' => $itemId, 'reason' => $e->getMessage()]);
                    break;
                }
            }
        }

        $qPoints = [];
        foreach ($inserted as $c) {
            $this->db->insert('kb_chunk', [
                'id' => $c['uuid']->getBytes(),
                'workspace_id' => $wid,
                'item_id' => $iid,
                'position' => $c['position'],
                'label' => $c['label'],
                'body' => $c['body'],
                'page' => $c['page'],
                'hash' => $c['hash'],
                'embedding' => $c['embedding'],
                'embedding_model' => $c['embedding'] === null ? null : $model,
                'indexed' => 0,
                'created_at' => $now,
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'item_id' => ParameterType::BINARY,
                'embedding' => ParameterType::LARGE_OBJECT,
            ]);

            if ((bool) $row['active']) {
                $vec = $c['embedding'] === null ? null : Embeddings::unpack($c['embedding']);
                $words = Words::vector("{$c['label']}\n{$c['body']}");
                if ($vec !== null || $words['indices'] !== []) {
                    $qPoints[] = [
                        'id' => $c['uuid']->toString(),
                        'workspace' => $widStr,
                        'item' => $itemId,
                        'kind' => (string) $row['kind'],
                        'meaning' => $vec,
                        'words' => $words,
                    ];
                }
            }
        }

        $ragStatus = 'ready';
        if ((bool) $row['active'] && $qPoints !== []) {
            try {
                foreach (array_chunk($qPoints, 64) as $batch) {
                    $this->qdrant->upsert($batch);
                }
                $this->db->executeStatement('UPDATE kb_chunk SET indexed = 1 WHERE item_id = ? AND workspace_id = ?', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
                $ragStatus = 'indexed';
            } catch (Throwable $e) {
                // MySQL lexical search still works seamlessly; user can retry via Sync.
                $this->logger?->warning('kb_qdrant_upsert_failed', ['item' => $itemId, 'reason' => $e->getMessage()]);
                $ragStatus = 'ready';
            }
        }

        $this->db->update('kb_item', [
            'chunk_count' => count($inserted),
            'rag_status' => $ragStatus,
            'rag_error' => null,
        ], ['id' => $iid, 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
    }

    /**
     * The meaning of the files that have none, or read by another model than the one chosen since; on a failure, the
     * next pass. The platform pays: no company asked for it.
     */
    public function embedMissing(int $batches = 10): void
    {
        $model = $this->embeddings->model();
        for ($i = 0; $i < $batches && $this->embeddings->isConfigured($model); $i++) {
            $rows = $this->db->fetchAllAssociative(
                'SELECT c.id, c.workspace_id, c.item_id, c.label, c.body, i.kind FROM kb_chunk c JOIN kb_item i ON i.id = c.item_id'
                    . ' WHERE i.active = 1 AND (c.embedding_model IS NULL OR c.embedding_model <> ?) LIMIT 64',
                [$model],
            );
            if ($rows === []) {
                return;
            }
            try {
                $vectors = $this->embeddings->embed(array_map(static fn(array $r): string => "{$r['label']}\n{$r['body']}", $rows), model: $model);
                $this->qdrant->upsert(array_map(static fn(array $r, array $vector): array => [
                    'id' => Uuid::fromBytes($r['id'])->toString(),
                    'workspace' => Uuid::fromBytes($r['workspace_id'])->toString(),
                    'item' => Uuid::fromBytes($r['item_id'])->toString(),
                    'kind' => (string) $r['kind'],
                    'meaning' => $vector,
                    'words' => Words::vector("{$r['label']}\n{$r['body']}"),
                ], $rows, $vectors));
            } catch (Throwable $failed) {
                $this->logger?->error('kb_embed_failed', ['reason' => $failed->getMessage()]);

                return;
            }
            foreach ($rows as $n => $row) {
                $this->db->update('kb_chunk', ['embedding' => Embeddings::pack($vectors[$n]), 'embedding_model' => $model, 'indexed' => 1], ['id' => $row['id']], ['embedding' => ParameterType::LARGE_OBJECT, 'id' => ParameterType::BINARY]);
            }
        }
    }

    /**
     * Rebuilds the entire Enterprise Knowledge Base Qdrant collection (`workspace_knowledge`) from MySQL `kb_chunk`,
     * reusing stored dense embeddings so disaster recovery incurs zero OpenAI re-embedding cost.
     */
    public function rebuildAll(): int
    {
        $this->qdrant->recreate();
        $this->db->executeStatement('UPDATE kb_chunk SET indexed = 0');

        $rows = $this->db->fetchAllAssociative(
            'SELECT c.id, c.workspace_id, c.item_id, c.label, c.body, c.embedding, i.kind '
            . 'FROM kb_chunk c INNER JOIN kb_item i ON i.id = c.item_id '
            . 'WHERE i.active = 1 ORDER BY c.created_at ASC',
        );
        $points = [];
        $indexedIds = [];
        foreach ($rows as $r) {
            $blob = is_resource($r['embedding']) ? stream_get_contents($r['embedding']) : $r['embedding'];
            $vec = is_string($blob) && $blob !== '' ? Embeddings::unpack($blob) : null;
            $words = Words::vector(((string) $r['label']) . "\n" . ((string) $r['body']));
            if ($vec === null && $words['indices'] === []) {
                continue;
            }
            $points[] = [
                'id' => Uuid::fromBytes((string) $r['id'])->toString(),
                'workspace' => Uuid::fromBytes((string) $r['workspace_id'])->toString(),
                'item' => Uuid::fromBytes((string) $r['item_id'])->toString(),
                'kind' => (string) $r['kind'],
                'meaning' => $vec,
                'words' => $words,
            ];
            $indexedIds[] = (string) $r['id'];
        }
        foreach (array_chunk($points, 64) as $batch) {
            $this->qdrant->upsert($batch);
        }
        foreach (array_chunk($indexedIds, 200) as $ids) {
            $this->db->executeStatement(
                'UPDATE kb_chunk SET indexed = 1 WHERE id IN (?)',
                [$ids],
                [ArrayParameterType::BINARY],
            );
        }

        return count($points);
    }

    /**
     * Fetches a web page safely via SSRF-guarded HTTP client and extracts clean text + title.
     *
     * @return array{title: string, text: string, mime: string}
     */
    private function crawlUrl(string $url): array
    {
        // Dedicated video-platform extraction (YouTube, Vimeo, Loom): clean title, chapters & public captions
        // instead of noisy SPA HTML chrome.
        if ($this->videoUrlImporter !== null && str_starts_with(strtolower($url), 'https://')) {
            try {
                $classified = VideoUrlImporter::classify($url);
                if ($classified['supports_embed']) {
                    $meta = $this->videoUrlImporter->fetchExternalVideoMetadata($url);
                    $parts = [$meta['title']];
                    if ($meta['author'] !== null) {
                        $parts[] = 'Auteur : ' . $meta['author'];
                    }
                    if ($meta['chapters'] !== []) {
                        $parts[] = "Chapitres :\n" . implode("\n", array_map(
                            static fn(array $c): string => "[{$c['label']}] {$c['title']}",
                            $meta['chapters'],
                        ));
                    }
                    if ($meta['description'] !== '') {
                        $parts[] = $meta['description'];
                    }
                    if ($meta['transcript'] !== []) {
                        $parts[] = "Sous-titres horodatés :\n" . implode("\n", array_map(
                            static fn(array $t): string => "[{$t['label']}] {$t['text']}",
                            $meta['transcript'],
                        ));
                    }
                    $videoText = trim(implode("\n\n", array_filter($parts, static fn(string $p): bool => trim($p) !== '')));
                    if (mb_strlen($videoText) >= 20) {
                        if (strlen($videoText) > self::MAX_TEXT_BYTES) {
                            $videoText = mb_strcut($videoText, 0, self::MAX_TEXT_BYTES, 'UTF-8');
                        }

                        return [
                            'title' => mb_substr($meta['title'], 0, 255),
                            'text' => $videoText,
                            'mime' => 'text/markdown',
                        ];
                    }
                }
            } catch (Throwable) {
                // Fall through to generic HTML crawl below.
            }
        }

        $request = $this->requests->createRequest('GET', $url)
            ->withHeader('User-Agent', 'AgentFormationKnowledgeBot/1.0 (+https://agent-formation.com)')
            ->withHeader('Accept', 'text/html,text/plain,text/markdown,application/json;q=0.9,*/*;q=0.5');

        $response = $this->http
            ->withMaxBytes(self::MAX_URL_BYTES)
            ->withMaxDuration(20.0)
            ->sendRequest($request);

        $code = $response->getStatusCode();
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("Impossible de lire cette page web (HTTP {$code}).");
        }
        $mime = strtolower(trim(strtok($response->getHeaderLine('Content-Type') ?: 'text/html', ';') ?: 'text/html'));
        $raw = (string) $response->getBody();
        if (trim($raw) === '') {
            throw new RuntimeException('La page web est vide.');
        }

        $host = (string) (parse_url($url, PHP_URL_HOST) ?: $url);
        $title = $host;
        if (str_contains($mime, 'html') || str_contains(strtolower(substr($raw, 0, 512)), '<html')) {
            if (preg_match('#<title[^>]*>(.*?)</title>#is', $raw, $m) === 1) {
                $decodedTitle = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($decodedTitle !== '') {
                    $title = mb_substr(preg_replace('/\s+/u', ' ', $decodedTitle) ?: $decodedTitle, 0, 255);
                }
            }
            // Strip scripts, styles, SVGs, navigation chrome, and footers before extracting readable text.
            $cleaned = (string) preg_replace('#<(script|style|noscript|svg|iframe|nav|footer|aside)\b[^>]*>.*?</\1>#is', "\n", $raw);
            $text = KnowledgeSources::text($cleaned);
        } else {
            $text = trim($raw);
        }

        if (mb_strlen($text) < 20) {
            throw new RuntimeException('Aucun contenu texte exploitable n\'a été trouvé sur cette page.');
        }
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            $text = mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8');
        }

        return ['title' => $title, 'text' => $text, 'mime' => $mime];
    }

    /**
     * @return array{0: string, 1: list<array{page: ?int, text: string}>|null}
     */
    private function extractDocumentText(string $tmpPath, string $bytes, string $mime): array
    {
        if ($mime === 'application/pdf') {
            $pages = $this->fileTexts->pdf($tmpPath);
            if ($pages === []) {
                throw new RuntimeException('Ce PDF ne contient pas de texte sélectionnable (PDF scanné sans OCR).');
            }
            $joined = implode("\n\n", array_map(static fn(array $p): string => "--- Page {$p['page']} ---\n{$p['text']}", $pages));

            return [mb_strcut($joined, 0, self::MAX_TEXT_BYTES, 'UTF-8'), $pages];
        }

        if ($mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
            $pages = $this->fileTexts->docx($tmpPath);
            $text = $pages[0]['text'] ?? '';
            if ($text === '') {
                throw new RuntimeException('Ce document Word ne contient aucun texte.');
            }

            return [mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8'), $pages];
        }

        if ($mime === 'text/html') {
            $cleaned = (string) preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', "\n", $bytes);
            $text = KnowledgeSources::text($cleaned);

            return [mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8'), null];
        }

        // Plain text, Markdown, CSV, JSON, XML
        $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : (string) mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
        $text = trim(preg_replace("/\r\n?/", "\n", $text) ?: $text);

        return [mb_strcut($text, 0, self::MAX_TEXT_BYTES, 'UTF-8'), null];
    }

    /**
     * @param list<string> $chunkIdBytes
     * @param list<string>|null $itemIdBytes
     * @param list<string> $hidden
     * @return list<array<string,mixed>>
     */
    private function fetchChunksByIds(string $wid, array $chunkIdBytes, ?string $folderBytes, string $tag, ?array $itemIdBytes, array $hidden): array
    {
        $sql = 'SELECT c.id AS chunk_id, c.item_id, c.label, c.body, c.page,'
            . ' i.kind, i.title, i.source_url, i.mime_type, i.tags, f.name AS folder_name'
            . ' FROM kb_chunk c'
            . ' INNER JOIN kb_item i ON i.id = c.item_id'
            . ' LEFT JOIN kb_folder f ON f.id = i.folder_id'
            . ' WHERE c.id IN (?) AND c.workspace_id = ? AND i.active = 1';
        $params = [$chunkIdBytes, $wid];
        $types = [ArrayParameterType::BINARY, ParameterType::BINARY];

        if ($folderBytes !== null) {
            $sql .= ' AND i.folder_id = ?';
            $params[] = $folderBytes;
            $types[] = ParameterType::BINARY;
        }
        if ($itemIdBytes !== null) {
            $sql .= ' AND i.id IN (?)';
            $params[] = $itemIdBytes;
            $types[] = ArrayParameterType::BINARY;
        }
        if ($hidden !== []) {
            $sql .= ' AND i.id NOT IN (?)';
            $params[] = $hidden;
            $types[] = ArrayParameterType::BINARY;
        }
        if ($tag !== '') {
            $sql .= ' AND JSON_CONTAINS(COALESCE(i.tags, JSON_ARRAY()), ?)';
            $params[] = json_encode($tag, JSON_UNESCAPED_UNICODE);
            $types[] = ParameterType::STRING;
        }

        return $this->db->fetchAllAssociative($sql, $params, $types);
    }

    /**
     * Fast MySQL lexical search fallback when Qdrant is offline or not yet populated.
     *
     * @param list<string>|null $kinds
     * @param list<string>|null $itemIdBytes
     * @param list<string> $hidden
     * @return list<array<string,mixed>>
     */
    private function lexicalSearch(string $wid, string $widStr, string $query, ?array $kinds, ?string $folderBytes, string $tag, int $limit, ?array $itemIdBytes, array $hidden): array
    {
        $tokens = array_values(array_unique(Words::of($query)));
        if ($tokens === []) {
            $tokens = [mb_strtolower($query)];
        }
        $tokens = array_slice($tokens, 0, 8);

        $sql = 'SELECT c.id AS chunk_id, c.item_id, c.label, c.body, c.page,'
            . ' i.kind, i.title, i.source_url, i.mime_type, i.tags, f.name AS folder_name'
            . ' FROM kb_chunk c'
            . ' INNER JOIN kb_item i ON i.id = c.item_id'
            . ' LEFT JOIN kb_folder f ON f.id = i.folder_id'
            . ' WHERE c.workspace_id = ? AND i.active = 1';
        $params = [$wid];
        $types = [ParameterType::BINARY];

        if ($kinds !== null && $kinds !== []) {
            $sql .= ' AND i.kind IN (?)';
            $params[] = $kinds;
            $types[] = ArrayParameterType::STRING;
        }
        if ($folderBytes !== null) {
            $sql .= ' AND i.folder_id = ?';
            $params[] = $folderBytes;
            $types[] = ParameterType::BINARY;
        }
        if ($itemIdBytes !== null) {
            $sql .= ' AND i.id IN (?)';
            $params[] = $itemIdBytes;
            $types[] = ArrayParameterType::BINARY;
        }
        if ($hidden !== []) {
            $sql .= ' AND i.id NOT IN (?)';
            $params[] = $hidden;
            $types[] = ArrayParameterType::BINARY;
        }
        if ($tag !== '') {
            $sql .= ' AND JSON_CONTAINS(COALESCE(i.tags, JSON_ARRAY()), ?)';
            $params[] = json_encode($tag, JSON_UNESCAPED_UNICODE);
            $types[] = ParameterType::STRING;
        }

        $orParts = [];
        foreach ($tokens as $tok) {
            $like = '%' . addcslashes($tok, '%_\\') . '%';
            $orParts[] = '(c.label LIKE ? OR c.body LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $types[] = ParameterType::STRING;
            $types[] = ParameterType::STRING;
        }
        $sql .= ' AND (' . implode(' OR ', $orParts) . ') LIMIT 80';

        $rows = $this->db->fetchAllAssociative($sql, $params, $types);
        $scored = [];
        foreach ($rows as $row) {
            $haystack = mb_strtolower($row['label'] . ' ' . $row['body']);
            $matches = 0;
            foreach ($tokens as $tok) {
                if (str_contains($haystack, $tok)) {
                    $matches++;
                }
            }
            if ($matches > 0) {
                $score = round($matches / count($tokens), 3);
                $scored[] = ['score' => $score, 'row' => $row];
            }
        }
        usort($scored, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(
            fn(array $s): array => $this->serializeSearchHit($s['row'], $widStr, $s['score']),
            array_slice($scored, 0, $limit),
        );
    }

    /**
     * @param list<string>|null $itemIdBytes
     * @param list<string> $hidden
     * @return list<array<string,mixed>>
     */
    private function searchAssets(string $wid, string $widStr, string $query, ?string $folderBytes, string $tag, int $limit, ?array $itemIdBytes, array $hidden): array
    {
        $tokens = array_slice(array_values(array_unique(Words::of($query))), 0, 6);
        if ($tokens === []) {
            $tokens = [mb_strtolower($query)];
        }
        $sql = "SELECT i.id, i.kind, i.title, i.description, i.original_name, i.mime_type, i.size_bytes, i.width, i.height, i.tags, f.name AS folder_name"
            . " FROM kb_item i LEFT JOIN kb_folder f ON f.id = i.folder_id"
            . " WHERE i.workspace_id = ? AND i.active = 1 AND i.kind IN ('image', 'audio', 'video')";
        $params = [$wid];
        $types = [ParameterType::BINARY];

        if ($folderBytes !== null) {
            $sql .= ' AND i.folder_id = ?';
            $params[] = $folderBytes;
            $types[] = ParameterType::BINARY;
        }
        if ($itemIdBytes !== null) {
            $sql .= ' AND i.id IN (?)';
            $params[] = $itemIdBytes;
            $types[] = ArrayParameterType::BINARY;
        }
        if ($hidden !== []) {
            $sql .= ' AND i.id NOT IN (?)';
            $params[] = $hidden;
            $types[] = ArrayParameterType::BINARY;
        }
        if ($tag !== '') {
            $sql .= ' AND JSON_CONTAINS(COALESCE(i.tags, JSON_ARRAY()), ?)';
            $params[] = json_encode($tag, JSON_UNESCAPED_UNICODE);
            $types[] = ParameterType::STRING;
        }
        $orParts = [];
        foreach ($tokens as $tok) {
            $like = '%' . addcslashes($tok, '%_\\') . '%';
            $orParts[] = '(i.title LIKE ? OR i.description LIKE ? OR i.original_name LIKE ? OR CAST(i.tags AS CHAR) LIKE ?)';
            array_push($params, $like, $like, $like, $like);
            array_push($types, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING);
        }
        $sql .= ' AND (' . implode(' OR ', $orParts) . ') ORDER BY i.pinned DESC, i.updated_at DESC LIMIT ' . $limit;

        $rows = $this->db->fetchAllAssociative($sql, $params, $types);

        return array_map(static fn(array $r): array => [
            'id' => Uuid::fromBytes($r['id'])->toString(),
            'kind' => (string) $r['kind'],
            'title' => (string) $r['title'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'folder' => $r['folder_name'] === null ? null : (string) $r['folder_name'],
            'mime_type' => $r['mime_type'] === null ? null : (string) $r['mime_type'],
            'width' => $r['width'] === null ? null : (int) $r['width'],
            'height' => $r['height'] === null ? null : (int) $r['height'],
            'tags' => self::decodeTags($r['tags'] ?? null),
            'file_url' => sprintf('/api/workspaces/%s/knowledge/items/%s/file', $widStr, Uuid::fromBytes($r['id'])->toString()),
        ], $rows);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,string> $folderNames
     * @return array<string,mixed>
     */
    private function serializeItem(array $row, string $widStr, array $folderNames): array
    {
        $idStr = Uuid::fromBytes($row['id'])->toString();
        $folderId = $row['folder_id'] === null ? null : Uuid::fromBytes($row['folder_id'])->toString();
        $creatorName = trim(($row['creator_first'] ?? '') . ' ' . ($row['creator_last'] ?? ''));

        return [
            'id' => $idStr,
            'folder_id' => $folderId,
            'folder_name' => $folderId !== null ? ($folderNames[$folderId] ?? null) : null,
            'created_by' => $row['created_by'] === null ? null : Uuid::fromBytes($row['created_by'])->toString(),
            'creator_name' => $creatorName !== '' ? $creatorName : null,
            'kind' => (string) $row['kind'],
            'title' => (string) $row['title'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'source_url' => $row['source_url'] === null ? null : (string) $row['source_url'],
            'original_name' => $row['original_name'] === null ? null : (string) $row['original_name'],
            'mime_type' => $row['mime_type'] === null ? null : (string) $row['mime_type'],
            'size_bytes' => (int) $row['size_bytes'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
            'height' => $row['height'] === null ? null : (int) $row['height'],
            'text_length' => (int) ($row['text_length'] ?? 0),
            'tags' => self::decodeTags($row['tags'] ?? null),
            'sop_meta' => self::readerMeta(self::decodeJsonAssoc($row['sop_meta'] ?? null)),
            'published_version' => (int) ($row['published_version'] ?? 0),
            'learner_visible' => (bool) ($row['learner_visible'] ?? false),
            'has_unpublished_changes' => (bool) ($row['has_unpublished_changes'] ?? false),
            'rag_status' => (string) $row['rag_status'],
            'rag_error' => $row['rag_error'] === null ? null : (string) $row['rag_error'],
            'chunk_count' => (int) $row['chunk_count'],
            'active' => (bool) $row['active'],
            'pinned' => (bool) $row['pinned'],
            'has_file' => !in_array($row['kind'], ['text', 'url', 'sop'], true),
            'file_url' => !in_array($row['kind'], ['text', 'url', 'sop'], true)
                ? sprintf('/api/workspaces/%s/knowledge/items/%s/file', $widStr, $idStr)
                : null,
            'synced_at' => $row['synced_at'] === null ? null : (string) $row['synced_at'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'preview_lines' => self::extractPreviewLines(
                (string) ($row['preview_source'] ?? ''),
                (string) ($row['description'] ?? ''),
            ),
        ];
    }

    /**
     * Extract up to 6 clean, entity-decoded preview lines from Markdown/extracted text
     * for the Claude Artifacts–style two-sheet paper miniature on Knowledge Base cards.
     *
     * @return list<array{type: string, text: string}>
     */
    private static function extractPreviewLines(string $source, string $fallbackDescription = ''): array
    {
        $raw = trim($source) !== '' ? $source : $fallbackDescription;
        if (trim($raw) === '') {
            return [];
        }

        $out = [];
        $inFence = false;
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, '```')) {
                $inFence = !$inFence;
                continue;
            }
            if ($inFence || preg_match('/^[-*_]{3,}$/', $trimmed) === 1 || str_starts_with($trimmed, '![') || str_starts_with($trimmed, '|')) {
                continue;
            }

            $type = 'p';
            if (preg_match('/^#{1,4}\s+(.+)$/', $trimmed, $m) === 1) {
                $type = 'h';
                $trimmed = $m[1];
            } elseif (preg_match('/^(?:[-*+]\s+\[[ xX]\]|[-*+]|\d+\.)\s+(.+)$/', $trimmed, $m) === 1) {
                $type = 'li';
                $trimmed = $m[1];
            } elseif (str_starts_with($trimmed, '>')) {
                $trimmed = ltrim(substr($trimmed, 1));
            }

            $clean = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $trimmed) ?? $trimmed;
            $clean = preg_replace('/[*_`~]+/', '', $clean) ?? $clean;
            $clean = html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
            if ($clean === '' || mb_strlen($clean) < 2) {
                continue;
            }

            $out[] = [
                'type' => $type,
                'text' => mb_strlen($clean) > 84 ? mb_substr($clean, 0, 81) . '…' : $clean,
            ];
            if (count($out) >= 6) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function serializeSearchHit(array $row, string $widStr, float $score): array
    {
        $itemId = Uuid::fromBytes($row['item_id'])->toString();

        return [
            'chunk_id' => Uuid::fromBytes($row['chunk_id'])->toString(),
            'item_id' => $itemId,
            'kind' => (string) $row['kind'],
            'title' => (string) $row['title'],
            'folder' => $row['folder_name'] === null ? null : (string) $row['folder_name'],
            'label' => (string) $row['label'],
            'excerpt' => (string) $row['body'],
            'page' => $row['page'] === null ? null : (int) $row['page'],
            'source_url' => $row['source_url'] === null ? null : (string) $row['source_url'],
            'tags' => self::decodeTags($row['tags'] ?? null),
            'file_url' => !in_array($row['kind'], ['text', 'url', 'sop'], true)
                ? sprintf('/api/workspaces/%s/knowledge/items/%s/file', $widStr, $itemId)
                : null,
            'score' => round($score, 4),
        ];
    }

    /** @return list<string>|null */
    private function resolveSearchKinds(?string $kind): ?array
    {
        return match (trim((string) $kind)) {
            'assets', 'asset' => ['image', 'audio', 'video'],
            'knowledge' => ['document', 'text', 'url', 'sop'],
            // What a public agent may quote: the documents, texts and pages, never a process.
            'documents' => ['document', 'text', 'url'],
            'process', 'sop' => ['sop'],
            'document', 'text', 'url', 'image', 'audio', 'video' => [trim((string) $kind)],
            default => null,
        };
    }

    /**
     * Lists published SOPs marked visible to company learners.
     *
     * @return list<array<string,mixed>>
     */
    public function listLearnerSops(WorkspaceEntity $workspace): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            'SELECT i.id, i.title, i.description, i.tags, i.sop_meta, i.published_version, i.synced_at, i.updated_at,'
            . ' f.name AS folder_name'
            . ' FROM kb_item i LEFT JOIN kb_folder f ON f.id = i.folder_id'
            . " WHERE i.workspace_id = ? AND i.kind = 'sop' AND i.active = 1 AND i.learner_visible = 1 AND i.published_version > 0"
            . ' ORDER BY i.pinned DESC, i.updated_at DESC LIMIT 100',
            [$wid],
            [ParameterType::BINARY],
        );

        return array_map(static fn(array $r): array => [
            'id' => Uuid::fromBytes($r['id'])->toString(),
            'title' => (string) $r['title'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'folder_name' => $r['folder_name'] === null ? null : (string) $r['folder_name'],
            'tags' => self::decodeTags($r['tags'] ?? null),
            'sop_meta' => self::readerMeta(self::decodeJsonAssoc($r['sop_meta'] ?? null)),
            'published_version' => (int) $r['published_version'],
            'updated_at' => (string) ($r['synced_at'] ?: $r['updated_at']),
        ], $rows);
    }

    /**
     * Returns one published learner-visible SOP (read-only), to a member only: external marketplace
     * buyers (`$workspaceRole === null`) never read internal company SOPs.
     *
     * @return array<string,mixed>
     */
    public function getLearnerSop(
        WorkspaceEntity $workspace,
        string $itemId,
        ?UserEntity $user = null,
        ?string $workspaceRole = null,
        ?OrganizationRoles $orgRoles = null,
    ): array {
        if ($workspaceRole === null || trim($workspaceRole) === '' || !Uuid::isValid($itemId)) {
            throw new RuntimeException('Process introuvable.');
        }
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();
        $row = $this->db->fetchAssociative(
            'SELECT i.id, i.title, i.description, i.extracted_text, i.published_deck, i.tags, i.sop_meta, i.published_version, i.learner_visible, i.created_by, i.synced_at, i.updated_at,'
            . ' f.name AS folder_name'
            . ' FROM kb_item i LEFT JOIN kb_folder f ON f.id = i.folder_id AND f.workspace_id = i.workspace_id'
            . " WHERE i.id = ? AND i.workspace_id = ? AND i.kind = 'sop' AND i.active = 1 AND i.published_version > 0",
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            throw new RuntimeException('Process introuvable ou non partagé.');
        }

        if ($user !== null && $orgRoles !== null) {
            $acc = $orgRoles->resolveSopAccess(
                $workspace,
                $user,
                $itemId,
                $workspaceRole,
                is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
                (bool) ($row['learner_visible'] ?? false),
                (int) ($row['published_version'] ?? 0),
            );
            if ($acc === 'none') {
                throw new RuntimeException('Process introuvable ou non partagé.');
            }
        } elseif (!(bool) ($row['learner_visible'] ?? false)) {
            throw new RuntimeException('Process introuvable ou non partagé.');
        }

        return [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'title' => (string) $row['title'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'folder_name' => $row['folder_name'] === null ? null : (string) $row['folder_name'],
            'content_markdown' => SlideDeck::join((string) ($row['extracted_text'] ?? ''), $row['published_deck'] ?? null),
            'tags' => self::decodeTags($row['tags'] ?? null),
            'sop_meta' => self::readerMeta(self::decodeJsonAssoc($row['sop_meta'] ?? null)),
            'published_version' => (int) $row['published_version'],
            'updated_at' => (string) ($row['synced_at'] ?: $row['updated_at']),
        ];
    }

    /**
     * Resolves the exact list of published, active SOP IDs that a user is allowed to consult
     * via the Learner Assistant, strictly enforcing `OrganizationRoles::resolveSopAccess()`.
     *
     * External marketplace buyers (`$workspaceRole === null`) NEVER receive access to internal
     * company SOPs.
     *
     * @param ?string $showing keeps only the documents whose published text or slides hold this item
     * @return list<string>
     */
    public function accessibleLearnerSopIds(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?string $workspaceRole,
        OrganizationRoles $orgRoles,
        ?string $showing = null,
    ): array {
        if ($workspaceRole === null || trim($workspaceRole) === '') {
            return [];
        }

        $wid = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, created_by, learner_visible, published_version FROM kb_item"
            . " WHERE workspace_id = ? AND kind = 'sop' AND active = 1 AND published_version > 0"
            . ($showing === null ? '' : ' AND (extracted_text LIKE ? OR published_deck LIKE ?)'),
            $showing === null ? [$wid] : [$wid, "%$showing/file%", "%$showing%"],
            [ParameterType::BINARY],
        );

        $allowed = [];
        foreach ($rows as $row) {
            $id = Uuid::fromBytes((string) $row['id'])->toString();
            $access = $orgRoles->resolveSopAccess(
                $workspace,
                $user,
                $id,
                $workspaceRole,
                is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
                (bool) ($row['learner_visible'] ?? false),
                (int) ($row['published_version'] ?? 0),
            );
            if ($access !== 'none') {
                $allowed[] = $id;
            }
        }

        return $allowed;
    }

    /**
     * Reads the published version of one SOP strictly if its ID is in `$allowedSopIds`.
     *
     * @param list<string> $allowedSopIds
     * @return array{id:string,title:string,description:?string,content_markdown:string,published_version:int}|null
     */
    public function readPublishedSop(WorkspaceEntity $workspace, string $sopId, array $allowedSopIds): ?array
    {
        $cleanId = strtolower(trim($sopId));
        if ($cleanId === '' || !Uuid::isValid($cleanId) || !in_array($cleanId, array_map('strtolower', $allowedSopIds), true)) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            "SELECT id, title, description, extracted_text, published_version FROM kb_item"
            . " WHERE id = ? AND workspace_id = ? AND kind = 'sop' AND active = 1 AND published_version > 0",
            [Uuid::fromString($cleanId)->getBytes(), $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            return null;
        }

        return [
            'id' => Uuid::fromBytes((string) $row['id'])->toString(),
            'title' => (string) $row['title'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'content_markdown' => (string) ($row['extracted_text'] ?? ''),
            'published_version' => (int) ($row['published_version'] ?? 0),
        ];
    }

    /**
     * Searches ONLY published, active SOPs the learner is entitled to read (used by LearnerAssistant).
     * When `$allowedSopIds` is provided (always enforced by `LearnerAssistant`), restricts strictly
     * to those ACL-verified SOP IDs (returning empty immediately for marketplace buyers or restricted roles).
     *
     * @param ?list<string> $allowedSopIds
     * @return array{mode?: string, chunks?: list<array<string,mixed>>, assets?: list<array<string,mixed>>}
     */
    public function searchLearnerSops(WorkspaceEntity $workspace, string $query, int $limit = 4, ?array $allowedSopIds = null): array
    {
        if ($allowedSopIds !== null) {
            if ($allowedSopIds === []) {
                return [];
            }

            return $this->search($workspace, $query, null, ['kind' => 'sop', 'item_ids' => $allowedSopIds], $limit);
        }

        $wid = $workspace->getId()->getValue()->getBytes();
        $ids = $this->db->fetchFirstColumn(
            "SELECT id FROM kb_item WHERE workspace_id = ? AND kind = 'sop' AND active = 1 AND learner_visible = 1 AND published_version > 0",
            [$wid],
            [ParameterType::BINARY],
        );
        if ($ids === []) {
            return [];
        }
        $itemIds = array_map(static fn(string $b): string => Uuid::fromBytes($b)->toString(), $ids);

        return $this->search($workspace, $query, null, ['kind' => 'sop', 'item_ids' => $itemIds], $limit);
    }

    /**
     * Splits a Markdown SOP into heading-anchored sections so Qdrant RAG chunks carry exact section titles.
     *
     * @return list<array{heading: string, body: string}>
     */
    public static function splitMarkdownSections(string $markdown): array
    {
        $lines = preg_split('/\R/', trim($markdown)) ?: [];
        $sections = [];
        $heading = '';
        $buf = [];
        $inFence = false;

        foreach ($lines as $line) {
            if (preg_match('/^\s*```/', $line)) {
                $inFence = !$inFence;
            }
            if (!$inFence && preg_match('/^(#{1,3})\s+(.+?)\s*#*$/', $line, $m)) {
                $text = trim(implode("\n", $buf));
                if ($text !== '') {
                    $sections[] = ['heading' => $heading, 'body' => $text];
                }
                $heading = trim($m[2]);
                $buf = [$line];
                continue;
            }
            $buf[] = $line;
        }
        $tail = trim(implode("\n", $buf));
        if ($tail !== '') {
            $sections[] = ['heading' => $heading, 'body' => $tail];
        }

        return $sections;
    }

    /**
     * The settings of a document for someone who reads it: without the working boards of its authors, their drafts and
     * the text they started from.
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    public static function readerMeta(array $meta): array
    {
        unset($meta['visual_boards']);

        return $meta;
    }

    /** @return array<string,mixed> */
    public static function decodeJsonAssoc(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function assertQuota(WorkspaceEntity $workspace, int $incomingBytes): void
    {
        $used = (int) $this->db->fetchOne(
            'SELECT COALESCE(SUM(size_bytes), 0) FROM kb_item WHERE workspace_id = ?',
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        if ($used + $incomingBytes > self::QUOTA_BYTES) {
            throw new RuntimeException('Quota de stockage de la base de connaissances atteint (250 Mo). Supprimez des fichiers inutilisés avant d\'en ajouter.');
        }
    }

    private function resolveFolderBytes(string $wid, ?string $folderId): ?string
    {
        if ($folderId === null || trim($folderId) === '') {
            return null;
        }

        return $this->requireFolderBytes($wid, $folderId);
    }

    private function requireFolderBytes(string $wid, string $folderId): string
    {
        if (!Uuid::isValid($folderId)) {
            throw new RuntimeException('Dossier introuvable.');
        }
        $bytes = Uuid::fromString($folderId)->getBytes();
        $exists = $this->db->fetchOne('SELECT 1 FROM kb_folder WHERE id = ? AND workspace_id = ?', [$bytes, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
        if (!$exists) {
            throw new RuntimeException('Dossier introuvable.');
        }

        return $bytes;
    }

    private function requireItemBytes(string $wid, string $itemId): string
    {
        if (!Uuid::isValid($itemId)) {
            throw new RuntimeException('Élément introuvable.');
        }
        $bytes = Uuid::fromString($itemId)->getBytes();
        $exists = $this->db->fetchOne('SELECT 1 FROM kb_item WHERE id = ? AND workspace_id = ?', [$bytes, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
        if (!$exists) {
            throw new RuntimeException('Élément introuvable.');
        }

        return $bytes;
    }

    private function isDescendantFolder(string $wid, string $candidateBytes, string $ancestorBytes): bool
    {
        $cursor = $candidateBytes;
        for ($depth = 0; $depth < 16; $depth++) {
            $parent = $this->db->fetchOne('SELECT parent_id FROM kb_folder WHERE id = ? AND workspace_id = ?', [$cursor, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
            if (!is_string($parent) || $parent === '') {
                return false;
            }
            if ($parent === $ancestorBytes) {
                return true;
            }
            $cursor = $parent;
        }

        return false;
    }

    private function writeBinary(string $key, string $bytes, string $mime): void
    {
        if ($this->store->isConfigured()) {
            $this->store->put($key, $bytes, $mime);

            return;
        }
        $path = $this->localPath($key);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents($path, $bytes);
    }

    private function readBinary(string $key): string
    {
        if ($this->store->isConfigured()) {
            return $this->store->read($key);
        }
        $path = $this->localPath($key);
        if (!is_file($path)) {
            throw new RuntimeException('Le fichier stocké est introuvable.');
        }

        return (string) file_get_contents($path);
    }

    private function deleteBinary(string $key): void
    {
        if ($this->store->isConfigured()) {
            $this->store->delete($key);

            return;
        }
        @unlink($this->localPath($key));
    }

    private function localPath(string $key): string
    {
        $clean = ltrim(str_replace(['..', '\\'], ['', '/'], $key), '/');

        return rtrim($this->root, '/\\') . '/var/private/uploads/' . $clean;
    }

    /**
     * @param list<mixed> $tags
     * @return list<string>
     */
    public static function normalizeTags(array $tags): array
    {
        $seen = [];
        $out = [];
        foreach ($tags as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $clean = mb_substr(trim(preg_replace('/\s+/u', ' ', $raw) ?: ''), 0, 36);
            $key = mb_strtolower($clean);
            if ($clean === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $clean;
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function decodeTags(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }
}
