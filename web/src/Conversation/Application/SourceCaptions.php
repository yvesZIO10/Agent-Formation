<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\DBAL\Connection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Recover the studio's original speech timings only for the creator's unchanged MP4. */
final class SourceCaptions
{
    /** @return non-empty-list<array{start_ms:int,end_ms:int,text:string}>|null */
    public static function fromStudio(
        Connection $db,
        WorkspaceEntity $workspace,
        UserEntity $author,
        string $sha256,
        int $size,
        int $durationMs,
    ): ?array {
        if ($size < 1 || $durationMs < 1 || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            return null;
        }

        // The digest is computed locally over the upload. Never trust a file name, URL or client sum.
        $raw = $db->fetchOne(
            "SELECT JSON_EXTRACT(a.narration, '$.film.cues')
             FROM media_asset a
             JOIN training_request r ON r.id=a.training_request_id AND r.workspace_id=a.workspace_id
             LEFT JOIN tutorial t ON t.training_request_id=r.id
             WHERE a.workspace_id=UUID_TO_BIN(?) AND a.sha256=? AND a.size=?
               AND a.status=? AND a.review_status IS NULL AND t.archived_at IS NULL
               AND r.requested_by_id=UUID_TO_BIN(?) AND a.duration_ms BETWEEN ? AND ?
               AND JSON_TYPE(JSON_EXTRACT(a.narration, '$.film.cues'))='ARRAY'
             ORDER BY a.created_at DESC, a.id DESC LIMIT 1",
            [(string) $workspace->getId(), $sha256, $size, MediaAssetEntity::READY, (string) $author->getId(), $durationMs - 100, $durationMs + 100],
        );
        if (!is_string($raw)) {
            return null;
        }

        $cues = json_decode($raw, true, 4);
        if (!is_array($cues) || $cues === [] || count($cues) > 2000) {
            return null;
        }

        // An invalid timeline falls back as a whole. Mixing two transcriptions can repeat or omit speech.
        $captions = [];
        $last = 0;
        foreach ($cues as $cue) {
            if (!is_array($cue) || !array_is_list($cue) || count($cue) !== 3) {
                return null;
            }
            [$start, $end, $text] = $cue;
            if (
                !is_int($start) || !is_int($end) || $start < $last || $end <= $start || $end > $durationMs
                || !is_string($text) || trim(strip_tags($text)) === '' || mb_strlen($text) > 500
            ) {
                return null;
            }
            $captions[] = ['start_ms' => $start, 'end_ms' => $end, 'text' => trim(strip_tags($text))];
            $last = $end;
        }

        return $captions;
    }
}
