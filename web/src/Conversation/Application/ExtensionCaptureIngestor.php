<?php

declare(strict_types=1);

namespace Conversation\Application;

use Billing\Application\Services\PlanEntitlements;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Domain\ValueObjects\MessageStatus;
use Conversation\Infrastructure\VideoUrlImporter;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Ingests a direct Chrome tab video capture (+ optional click/DOM telemetry recorded by the
 * DemoBox Chrome Extension) into a Creator Chat thread ready for Video Vision (Astra 6.3)
 * and Studio montage.
 */
final class ExtensionCaptureIngestor
{
    public const MAX_CAPTURE_BYTES = 250 * 1024 * 1024;
    private const MAX_STEPS = 150;

    public function __construct(
        private EntityManagerInterface $em,
        private ConversationAttachments $attachments,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    /**
     * @param list<array<string,mixed>> $rawSteps
     * @return array{conversation_id:string,chat_url:string,attachment_id:string,steps_count:int,size_bytes:int,title:string}
     */
    public function ingest(
        WorkspaceEntity $workspace,
        UserEntity $user,
        UploadedFileInterface $videoFile,
        string $targetUrl = '',
        string $title = '',
        array $rawSteps = [],
    ): array {
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_CHROME_CAPTURE);
        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur ou administrateur de cet espace peut importer une capture Chrome.');
        }

        if ($videoFile->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Le fichier vidéo de capture est manquant ou incomplet.');
        }
        $size = (int) ($videoFile->getSize() ?? 0);
        if ($size <= 0 || $size > self::MAX_CAPTURE_BYTES) {
            throw new InvalidArgumentException('La capture doit peser entre 1 o et 250 Mo.');
        }

        $origName = basename(str_replace('\\', '/', trim((string) $videoFile->getClientFilename()))) ?: 'capture-chrome.webm';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['webm', 'mp4', 'mov', 'mkv'], true)) {
            $ext = 'webm';
        }
        $mime = match ($ext) {
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'mkv' => 'video/x-matroska',
            default => 'video/webm',
        };

        $host = strtolower((string) (parse_url(trim($targetUrl), PHP_URL_HOST) ?? ''));
        $hostClean = preg_replace('/^www\./', '', $host) ?: '';
        $cleanTitle = trim($title) !== ''
            ? mb_substr(trim($title), 0, 140)
            : ($hostClean !== '' ? "Capture Chrome — {$hostClean}" : 'Capture Chrome');

        $steps = self::sanitizeSteps($rawSteps);

        $tmpBase = (string) tempnam(sys_get_temp_dir(), 'demobox_extcap_');
        $tmpPath = $tmpBase . '.' . $ext;
        @unlink($tmpBase);

        try {
            $videoFile->moveTo($tmpPath);
            $realSize = (int) @filesize($tmpPath);
            if ($realSize <= 0 || $realSize > self::MAX_CAPTURE_BYTES) {
                throw new InvalidArgumentException('Capture vidéo vide ou supérieure à 250 Mo.');
            }

            $conversation = new ConversationEntity($workspace, $user, $cleanTitle);
            $conversation->useCreationMode('tutorial');
            $this->em->persist($conversation);
            $this->em->flush();

            $safeFileName = preg_replace('/[^\p{L}\p{N}\s._-]+/u', '-', $cleanTitle) ?: 'capture-chrome';
            $safeFileName = trim(preg_replace('/\s+/u', '-', $safeFileName) ?: 'capture-chrome', '-') . '.' . $ext;
            $videoAttachment = $this->attachments->storeFromLocalFile($conversation, $tmpPath, $safeFileName, $mime);

            $stepsAttachment = null;
            if ($steps !== []) {
                $md = self::formatStepsMarkdown($cleanTitle, $hostClean, $steps);
                $stepsAttachment = $this->attachments->store($conversation, 'reperes-clics-chrome.md', $md);
                $stepsAttachment->keepText($md);
            }

            $summaryText = $steps !== []
                ? sprintf(
                    'Capture Chrome enregistrée (%s, %d repères de clics capturés). Analyse cette vidéo avec `watch_video` (mode `training`) en t’appuyant sur les coordonnées `[x, y]` et repères horaires ci-joints pour créer un module de formation complet.',
                    $hostClean !== '' ? $hostClean : 'onglet navigateur',
                    count($steps),
                )
                : sprintf(
                    'Capture Chrome enregistrée (%s). Que souhaites-tu faire avec cette vidéo (module de formation, analyse ou référence) ?',
                    $hostClean !== '' ? $hostClean : 'onglet navigateur',
                );

            $msg = new ConversationMessageEntity(
                $conversation,
                0,
                MessageRole::USER,
                [['type' => 'text', 'text' => $summaryText]],
                MessageStatus::COMPLETE,
            );
            $this->em->persist($msg);
            $videoAttachment->attachTo($msg);
            if ($stepsAttachment !== null) {
                $stepsAttachment->attachTo($msg);
            }
            $this->em->flush();

            $cid = (string) $conversation->getId();

            return [
                'conversation_id' => $cid,
                'chat_url' => "/app/chat/{$cid}",
                'attachment_id' => (string) $videoAttachment->getId(),
                'steps_count' => count($steps),
                'size_bytes' => $realSize,
                'title' => $cleanTitle,
            ];
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * Sanitizes Chrome extension click/navigation telemetry (strictly zero password/input values).
     *
     * @param array<int,mixed> $rawSteps
     * @return list<array{t_ms:int,x:?float,y:?float,action:string,label:string,url:string}>
     */
    public static function sanitizeSteps(array $rawSteps): array
    {
        $clean = [];
        foreach ($rawSteps as $item) {
            if (!is_array($item) || count($clean) >= self::MAX_STEPS) {
                continue;
            }
            $tMs = isset($item['t_ms']) && is_numeric($item['t_ms']) ? max(0, min(7_200_000, (int) $item['t_ms'])) : null;
            if ($tMs === null) {
                continue;
            }
            $action = strtolower(trim((string) ($item['action'] ?? 'click')));
            if (!in_array($action, ['click', 'navigate', 'submit', 'focus'], true)) {
                $action = 'click';
            }
            $x = isset($item['x']) && is_numeric($item['x']) ? round(max(0.0, min(1.0, (float) $item['x'])), 4) : null;
            $y = isset($item['y']) && is_numeric($item['y']) ? round(max(0.0, min(1.0, (float) $item['y'])), 4) : null;
            $label = trim((string) preg_replace('/\s+/u', ' ', (string) ($item['label'] ?? '')));
            $label = mb_substr($label, 0, 120);

            $rawUrl = trim((string) ($item['url'] ?? ''));
            $sanitizedUrl = '';
            if ($rawUrl !== '') {
                $parts = parse_url($rawUrl);
                if (is_array($parts) && isset($parts['host'])) {
                    $sanitizedUrl = (string) $parts['host'] . ((string) ($parts['path'] ?? ''));
                }
            }

            $clean[] = [
                't_ms' => $tMs,
                'x' => $x,
                'y' => $y,
                'action' => $action,
                'label' => $label,
                'url' => mb_substr($sanitizedUrl, 0, 240),
            ];
        }

        usort($clean, static fn(array $a, array $b): int => $a['t_ms'] <=> $b['t_ms']);

        return $clean;
    }

    /**
     * @param list<array{t_ms:int,x:?float,y:?float,action:string,label:string,url:string}> $steps
     */
    public static function formatStepsMarkdown(string $title, string $host, array $steps): string
    {
        $lines = [
            "# Repères de clics Chrome — {$title}",
            '',
            'Coordonnées normalisées `[x, y]` (0..1) et libellés capturés en direct dans le navigateur Chrome du créateur (aucune donnée sensible enregistrée).',
            'Transmets ces repères dans `instructions` lors de l’appel à `watch_video` pour aligner les chapitres et les effets visuels au pixel près.',
            '',
        ];
        if ($host !== '') {
            $lines[] = "- **Domaine** : `{$host}`";
            $lines[] = '';
        }

        foreach ($steps as $i => $s) {
            $clock = VideoUrlImporter::formatClock((int) floor($s['t_ms'] / 1000));
            $coords = ($s['x'] !== null && $s['y'] !== null)
                ? sprintf(' · point `[%.3f, %.3f]`', $s['x'], $s['y'])
                : '';
            $lbl = $s['label'] !== '' ? " « {$s['label']} »" : '';
            $page = $s['url'] !== '' ? " (`{$s['url']}`)" : '';
            $lines[] = sprintf('%d. `[%s]` **%s**%s%s%s', $i + 1, $clock, $s['action'], $lbl, $coords, $page);
        }

        return implode("\n", $lines);
    }
}
