<?php

declare(strict_types=1);

namespace Presentation\Content;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Persistence layer for the Showcase CMS (`cms_article`): Help centre (`aide`), Guides (`guides`),
 * and What's new (`nouveautes`). Seeds once from repository Markdown files when the table is empty
 * so existing public articles are preserved seamlessly and editable in `/admin/cms`.
 */
final class CmsRepository
{
    public const SECTIONS = ['aide', 'guides', 'nouveautes'];
    public const STATUSES = ['draft', 'published'];

    private bool $seeded = false;

    public function __construct(
        private EntityManagerInterface $em,
        #[Inject('config.dirs.root')]
        private string $root,
    ) {
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }

    public function isAvailable(): bool
    {
        try {
            $this->db()->executeQuery('SELECT 1 FROM cms_article LIMIT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Seeds existing static Markdown resources into `cms_article` once when the table is empty. */
    public function seedFromDiskIfEmpty(): void
    {
        if ($this->seeded) {
            return;
        }
        $this->seeded = true;
        try {
            $count = (int) $this->db()->fetchOne('SELECT COUNT(*) FROM cms_article');
        } catch (Throwable) {
            $this->seeded = false;

            return;
        }
        if ($count > 0) {
            return;
        }
        $now = $this->now();
        foreach (self::SECTIONS as $section) {
            foreach (glob(rtrim($this->root, '/\\') . "/resources/content/{$section}/*.md") ?: [] as $file) {
                $parsed = self::parseDiskFile($file);
                try {
                    $this->db()->insert('cms_article', [
                        'id' => Uuid::uuid7()->toString(),
                        'section' => $section,
                        'slug' => $parsed['slug'],
                        'title' => mb_substr($parsed['title'], 0, 240),
                        'description' => mb_substr($parsed['description'], 0, 500),
                        'content' => $parsed['content'],
                        'status' => 'published',
                        'sort_order' => $parsed['order'],
                        'published_date' => $parsed['date'] ?: substr($now, 0, 10),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } catch (Throwable) {
                    // Ignore duplicate on concurrent first request.
                }
            }
        }
    }

    /**
     * Published articles for the public showcase (`/aide`, `/guides`, `/nouveautes`).
     *
     * @return list<array{slug:string,title:string,description:string,date:string,order:int,content:string}>
     */
    public function listPublished(string $section): array
    {
        if (!in_array($section, self::SECTIONS, true)) {
            return [];
        }
        $this->seedFromDiskIfEmpty();
        $orderBy = $section === 'aide'
            ? 'sort_order ASC, title ASC'
            : 'published_date DESC, created_at DESC';

        $rows = $this->db()->fetchAllAssociative(
            "SELECT slug, title, description, published_date, sort_order, content
             FROM cms_article
             WHERE section = :section AND status = 'published'
             ORDER BY {$orderBy}",
            ['section' => $section],
        );

        return array_map(static fn(array $r): array => [
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'description' => (string) $r['description'],
            'date' => (string) $r['published_date'],
            'order' => (int) $r['sort_order'],
            'content' => (string) $r['content'],
        ], $rows);
    }

    /**
     * Single published article for `/aide/:slug` or `/guides/:slug`.
     *
     * @return array{slug:string,title:string,description:string,date:string,order:int,content:string}|null
     */
    public function findPublished(string $section, string $slug): ?array
    {
        if (!in_array($section, self::SECTIONS, true)) {
            return null;
        }
        $this->seedFromDiskIfEmpty();
        $row = $this->db()->fetchAssociative(
            "SELECT slug, title, description, published_date, sort_order, content
             FROM cms_article
             WHERE section = :section AND slug = :slug AND status = 'published'
             LIMIT 1",
            ['section' => $section, 'slug' => $slug],
        );
        if (!is_array($row)) {
            return null;
        }

        return [
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'date' => (string) $row['published_date'],
            'order' => (int) $row['sort_order'],
            'content' => (string) $row['content'],
        ];
    }

    /**
     * Admin listing with filters and section counters.
     *
     * @return array{items:list<array<string,mixed>>,counts:array<string,int>}
     */
    public function listAdmin(?string $section = null, ?string $status = null, ?string $query = null): array
    {
        $this->seedFromDiskIfEmpty();
        $where = [];
        $params = [];
        if ($section !== null && in_array($section, self::SECTIONS, true)) {
            $where[] = 'section = :section';
            $params['section'] = $section;
        }
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        $cleanQ = trim((string) $query);
        if ($cleanQ !== '') {
            $where[] = '(title LIKE :q OR description LIKE :q OR slug LIKE :q)';
            $params['q'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanQ) . '%';
        }
        $sqlWhere = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $orderBy = $section === 'aide'
            ? 'sort_order ASC, updated_at DESC'
            : 'published_date DESC, sort_order ASC, updated_at DESC';

        $rows = $this->db()->fetchAllAssociative(
            "SELECT id, section, slug, title, description, status, sort_order, published_date, created_at, updated_at, CHAR_LENGTH(content) AS content_length
             FROM cms_article {$sqlWhere}
             ORDER BY {$orderBy}",
            $params,
        );

        $countRows = $this->db()->fetchAllAssociative('SELECT section, COUNT(*) AS c FROM cms_article GROUP BY section');
        $counts = ['all' => 0, 'aide' => 0, 'guides' => 0, 'nouveautes' => 0];
        foreach ($countRows as $cr) {
            $s = (string) $cr['section'];
            $c = (int) $cr['c'];
            $counts['all'] += $c;
            if (isset($counts[$s])) {
                $counts[$s] = $c;
            }
        }

        return [
            'items' => array_map([$this, 'formatRow'], $rows),
            'counts' => $counts,
        ];
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $this->seedFromDiskIfEmpty();
        $row = $this->db()->fetchAssociative('SELECT * FROM cms_article WHERE id = :id LIMIT 1', ['id' => $id]);

        return is_array($row) ? $this->formatRow($row) : null;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public function create(array $data): array
    {
        $this->seedFromDiskIfEmpty();
        $section = (string) ($data['section'] ?? 'aide');
        if (!in_array($section, self::SECTIONS, true)) {
            throw new InvalidArgumentException('Section invalide (aide, guides ou nouveautes).');
        }
        $title = mb_substr(trim((string) ($data['title'] ?? '')), 0, 240);
        if ($title === '') {
            $title = 'Nouvel article';
        }
        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slug = $this->uniqueSlug($section, self::slugify($rawSlug !== '' ? $rawSlug : $title));
        $status = in_array((string) ($data['status'] ?? 'draft'), self::STATUSES, true)
            ? (string) $data['status']
            : 'draft';
        $description = mb_substr(trim((string) ($data['description'] ?? '')), 0, 500);
        $content = (string) ($data['content'] ?? '');
        $now = $this->now();
        $publishedDate = $this->cleanDate((string) ($data['published_date'] ?? '')) ?: substr($now, 0, 10);

        $maxOrder = (int) $this->db()->fetchOne(
            'SELECT COALESCE(MAX(sort_order), 0) FROM cms_article WHERE section = :section',
            ['section' => $section],
        );
        $sortOrder = isset($data['sort_order']) && is_numeric($data['sort_order'])
            ? (int) $data['sort_order']
            : $maxOrder + 1;

        $id = Uuid::uuid7()->toString();
        $this->db()->insert('cms_article', [
            'id' => $id,
            'section' => $section,
            'slug' => $slug,
            'title' => $title,
            'description' => $description,
            'content' => $content,
            'status' => $status,
            'sort_order' => $sortOrder,
            'published_date' => $publishedDate,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findById($id) ?? [];
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>|null
     */
    public function update(string $id, array $data): ?array
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return null;
        }
        $section = array_key_exists('section', $data) && in_array((string) $data['section'], self::SECTIONS, true)
            ? (string) $data['section']
            : (string) $existing['section'];
        $title = array_key_exists('title', $data)
            ? mb_substr(trim((string) $data['title']), 0, 240)
            : (string) $existing['title'];
        if ($title === '') {
            throw new InvalidArgumentException('Le titre ne peut pas être vide.');
        }

        $slug = (string) $existing['slug'];
        if (array_key_exists('slug', $data) || $section !== $existing['section']) {
            $candidate = self::slugify(trim((string) ($data['slug'] ?? $slug)) ?: $title);
            $slug = $this->uniqueSlug($section, $candidate, $id);
        }

        $status = array_key_exists('status', $data) && in_array((string) $data['status'], self::STATUSES, true)
            ? (string) $data['status']
            : (string) $existing['status'];
        $description = array_key_exists('description', $data)
            ? mb_substr(trim((string) $data['description']), 0, 500)
            : (string) $existing['description'];
        $content = array_key_exists('content', $data)
            ? (string) $data['content']
            : (string) $existing['content'];
        $sortOrder = array_key_exists('sort_order', $data) && is_numeric($data['sort_order'])
            ? (int) $data['sort_order']
            : (int) $existing['sort_order'];
        $publishedDate = array_key_exists('published_date', $data)
            ? ($this->cleanDate((string) $data['published_date']) ?: (string) $existing['published_date'])
            : (string) $existing['published_date'];

        $this->db()->update('cms_article', [
            'section' => $section,
            'slug' => $slug,
            'title' => $title,
            'description' => $description,
            'content' => $content,
            'status' => $status,
            'sort_order' => $sortOrder,
            'published_date' => $publishedDate,
            'updated_at' => $this->now(),
        ], ['id' => $id]);

        return $this->findById($id);
    }

    public function delete(string $id): bool
    {
        return $this->db()->delete('cms_article', ['id' => $id]) > 0;
    }

    /** @param list<string> $orderedIds */
    public function reorder(string $section, array $orderedIds): void
    {
        if (!in_array($section, self::SECTIONS, true)) {
            throw new InvalidArgumentException('Section invalide.');
        }
        $pos = 1;
        foreach ($orderedIds as $articleId) {
            $clean = trim((string) $articleId);
            if ($clean === '') {
                continue;
            }
            $this->db()->update(
                'cms_article',
                ['sort_order' => $pos++, 'updated_at' => $this->now()],
                ['id' => $clean, 'section' => $section],
            );
        }
    }

    public static function slugify(string $input): string
    {
        $text = mb_strtolower(trim($input));
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if (is_string($ascii) && $ascii !== '') {
            $text = $ascii;
        }
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $text);
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'article';
        }

        return mb_substr($slug, 0, 140);
    }

    /**
     * @return array{slug:string,title:string,description:string,date:string,order:int,content:string}
     */
    public static function parseDiskFile(string $file): array
    {
        $text = str_replace("\r\n", "\n", (string) file_get_contents($file));
        $meta = [];
        if (preg_match('/\A---\n(.*?)\n---\n/s', $text, $m)) {
            $text = substr($text, strlen($m[0]));
            foreach (explode("\n", $m[1]) as $line) {
                if (preg_match('/^(\w+):\s*(.*)$/', $line, $kv)) {
                    $meta[$kv[1]] = trim($kv[2]);
                }
            }
        }

        return [
            'slug' => basename($file, '.md'),
            'title' => $meta['title'] ?? basename($file, '.md'),
            'description' => $meta['description'] ?? '',
            'date' => $meta['date'] ?? '',
            'order' => (int) ($meta['order'] ?? 100),
            'content' => trim($text),
        ];
    }

    private function uniqueSlug(string $section, string $base, ?string $excludeId = null): string
    {
        $candidate = $base;
        $suffix = 2;
        while (true) {
            $sql = 'SELECT id FROM cms_article WHERE section = :section AND slug = :slug';
            $params = ['section' => $section, 'slug' => $candidate];
            if ($excludeId !== null) {
                $sql .= ' AND id <> :id';
                $params['id'] = $excludeId;
            }
            $exists = $this->db()->fetchOne($sql . ' LIMIT 1', $params);
            if ($exists === false || $exists === null) {
                return $candidate;
            }
            $candidate = mb_substr($base, 0, 130) . '-' . $suffix++;
        }
    }

    private function cleanDate(string $date): string
    {
        $clean = trim($date);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) === 1 ? $clean : '';
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function formatRow(array $row): array
    {
        $out = [
            'id' => (string) $row['id'],
            'section' => (string) $row['section'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'status' => (string) $row['status'],
            'sort_order' => (int) $row['sort_order'],
            'published_date' => (string) $row['published_date'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            'public_path' => $row['section'] === 'nouveautes'
                ? '/nouveautes#' . $row['slug']
                : '/' . $row['section'] . '/' . $row['slug'],
        ];
        if (array_key_exists('content', $row)) {
            $out['content'] = (string) $row['content'];
        }
        if (array_key_exists('content_length', $row)) {
            $out['content_length'] = (int) $row['content_length'];
        }

        return $out;
    }

    private function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
