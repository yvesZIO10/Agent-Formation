<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Workspace\Domain\Entities\WorkspaceEntity;

/** An optional export of an already paid film, independent from its MP4, streaming and billing. */
final class FilmColorExports
{
    private const WAITING = "(e.status='queued' OR (e.status='encoding' AND e.updated_at < UTC_TIMESTAMP() - INTERVAL 65 MINUTE))";

    public function __construct(private Connection $db, private MediaStore $store)
    {
    }

    /** @return array<string,string> */
    public static function palette(WorkspaceEntity $workspace): array
    {
        $roles = [];
        foreach ($workspace->getBrandKit()['colors'] ?? [] as $color) {
            $hex = $color['hex'] ?? null;
            $role = $color['role'] ?? null;
            if (
                in_array($role, ['primary', 'secondary', 'accent', 'background', 'surface', 'text'], true)
                && is_string($hex) && preg_match('/\A#[a-f0-9]{6}\z/i', $hex)
            ) {
                $roles[$role] ??= strtolower($hex);
            }
        }

        return $roles;
    }

    private function targets(MediaAssetEntity $asset): array
    {
        if (
            !$asset->isFilm() || $asset->getStatus() !== MediaAssetEntity::READY
            || ($asset->getOutput()['mp4'] ?? null) !== FilmJobs::DOWNLOAD
        ) {
            return [];
        }

        return $asset->getNarration()['film']['palette'] ?? self::palette($asset->getWorkspace());
    }

    public function request(MediaAssetEntity $asset): void
    {
        $palette = $this->targets($asset);
        if (!$palette) {
            throw new InvalidArgumentException('Film terminé et palette de marque requis.');
        }
        // Double clicks and lost acknowledgements reuse the same job and final object.
        $this->db->executeStatement(
            "INSERT INTO film_rgb_export(media_id, status, updated_at, palette)
             VALUES (UUID_TO_BIN(?), 'queued', UTC_TIMESTAMP(), ?)
             ON DUPLICATE KEY UPDATE updated_at=IF(status='failed',UTC_TIMESTAMP(),updated_at),
                status=IF(status='failed','queued',status)",
            [(string) $asset->getId(), json_encode($palette, JSON_THROW_ON_ERROR)],
        );
    }

    public function view(MediaAssetEntity $asset, string $base): ?array
    {
        $palette = $this->targets($asset);
        if (!$palette) {
            return null;
        }
        $row = $this->db->fetchAssociative(
            'SELECT status, size_bytes, palette, pixels FROM film_rgb_export WHERE media_id=UUID_TO_BIN(?)',
            [(string) $asset->getId()],
        );
        $status = $row['status'] ?? 'available';
        $counts = isset($row['pixels']) ? json_decode($row['pixels'], true) : null;

        return [
            'status' => $status,
            'palette' => $row ? json_decode($row['palette'], true) : $palette,
            'pixels' => $counts['colors'] ?? $counts,
            'frames' => $counts['frames'] ?? null,
            'together' => $counts['together'] ?? null,
            'size_bytes' => (int) ($row['size_bytes'] ?? 0),
            'url' => $status === 'ready' ? "{$base}/download?format=rgb" : null,
        ];
    }

    /** The copies a studio could take right now. */
    public function ready(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM film_rgb_export e JOIN media_asset m ON m.id=e.media_id WHERE ' . self::WAITING);
    }

    /** Only called by an RGB-capable studio. The leased output key cannot overwrite a newer attempt. */
    public function next(): ?array
    {
        $where = self::WAITING;
        $row = $this->db->fetchAssociative(
            "SELECT BIN_TO_UUID(e.media_id) mid, BIN_TO_UUID(m.workspace_id) wid, e.revision, e.palette
             FROM film_rgb_export e JOIN media_asset m ON m.id=e.media_id
             WHERE {$where} ORDER BY e.updated_at LIMIT 1",
        );
        if (!$row) {
            return null;
        }
        $id = $row['mid'];
        $revision = (int) $row['revision'] + 1;
        $prefix = "media/{$row['wid']}/{$id}/";
        $studio = $this->store->forFilmStudio();
        $job = [
            'id' => $id,
            'stage' => 'rgb',
            'attempt' => $revision,
            'palette' => array_values(json_decode($row['palette'], true, flags: JSON_THROW_ON_ERROR)),
            'source_url' => $studio->getUrl($prefix . 'hls/' . FilmJobs::DOWNLOAD, 600),
            'upload_url' => $studio->putUrl($prefix . "rgb/{$revision}.webm", 4200, public: true),
        ];
        $taken = $this->db->executeStatement(
            "UPDATE film_rgb_export e SET status='encoding', revision=revision+1, updated_at=UTC_TIMESTAMP()
             WHERE e.media_id=UUID_TO_BIN(?) AND e.revision=? AND {$where}",
            [$id, $row['revision']],
        );

        return $taken ? $job : null;
    }

    public function finish(string $id, array $data, bool $failed): bool
    {
        $revision = (int) ($data['attempt'] ?? 0);
        $row = $this->db->fetchAssociative(
            "SELECT BIN_TO_UUID(m.workspace_id) wid, e.palette FROM film_rgb_export e JOIN media_asset m ON e.media_id=m.id
             WHERE e.media_id=UUID_TO_BIN(?) AND e.status='encoding' AND e.revision=?",
            [$id, $revision],
        );
        if (!$row) {
            return false;
        }
        $counts = [];
        $size = null;
        if (!$failed) {
            $size = $this->store->size("media/{$row['wid']}/{$id}/rgb/{$revision}.webm");
            if (!$size || $size !== ($data['bytes'] ?? null)) {
                throw new InvalidArgumentException('Copie RVB absente ou incomplète.');
            }
            foreach (json_decode($row['palette'], true) as $hex) {
                $counts['colors'][$hex] = max(0, (int) ($data['pixels'][$hex] ?? 0));
            }
            if (
                is_int($data['frames'] ?? null) && $data['frames'] > 0
                && is_int($data['together'] ?? null) && $data['together'] >= 0 && $data['together'] <= $data['frames']
            ) {
                $counts['frames'] = $data['frames'];
                $counts['together'] = $data['together'];
            }
        }

        $status = $failed ? (($data['interrupted'] ?? false) === true ? 'queued' : 'failed') : 'ready';

        return (bool) $this->db->executeStatement(
            "UPDATE film_rgb_export SET status=?, size_bytes=?, pixels=?, updated_at=UTC_TIMESTAMP()
             WHERE media_id=UUID_TO_BIN(?) AND status='encoding' AND revision=?",
            [$status, $size, json_encode($counts, JSON_THROW_ON_ERROR), $id, $revision],
        );
    }

    public function downloadKey(MediaAssetEntity $asset): ?string
    {
        $revision = $this->db->fetchOne(
            "SELECT revision FROM film_rgb_export WHERE media_id=UUID_TO_BIN(?) AND status='ready'",
            [(string) $asset->getId()],
        );

        return $revision ? $asset->prefix() . "rgb/{$revision}.webm" : null;
    }
}
