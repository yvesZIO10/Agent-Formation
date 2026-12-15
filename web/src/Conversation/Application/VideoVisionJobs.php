<?php

declare(strict_types=1);

namespace Conversation\Application;

use Ai\Application\VideoVision\VideoVisionEngine;
use Ai\Application\VideoVision\VideoVisionPrompts;
use Ai\Application\VideoVision\VideoVisionRequest;
use Billing\Application\Services\Credits;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use Conversation\Infrastructure\AfterResponse;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * Asynchronous lifecycle manager for `VideoVisionJobEntity`:
 * - Enqueues a video watching job from Creator Chat (`watch_video`), checks credits,
 *   fires immediately in `AfterResponse::later()` (non-blocking for HTTP turn).
 * - Polls long-running/persistent OpenAI Responses jobs (`background: true`) via cron (`PollVideoVisionJobs`)
 *   and recovers jobs interrupted by container restarts.
 * - Cleans up temporary provider files, charges exact credits in `CreditMeter`, caches the
 *   dossier on `ConversationAttachmentEntity::keepText()`, and notifies the chat thread.
 */
class VideoVisionJobs
{
    private const MAX_ATTEMPTS = 5;
    private const POLL_BATCH = 6;
    private const STALE_UPLOADING_SECONDS = 900;

    public function __construct(
        private EntityManagerInterface $em,
        private VideoVisionEngine $engine,
        private ConversationAttachments $attachments,
        private ConversationEvents $events,
        private ConversationTurns $turns,
        private Credits $credits,
        private AfterResponse $afterResponse,
        private WorkspaceScope $scope,
        private ?VideoVisionAssetBridge $bridge = null,
    ) {
    }

    /**
     * Enqueues (or returns existing active) video vision job for an attachment and schedules background execution.
     */
    public function enqueue(
        ConversationEntity $conversation,
        ConversationAttachmentEntity $attachment,
        UserEntity $user,
        string $mode = VideoVisionJobEntity::MODE_TRAINING,
        ?string $instructions = null,
        ?bool $persistentOverride = null,
    ): VideoVisionJobEntity {
        if ($attachment->getKind() !== 'video') {
            throw new RuntimeException('Cette pièce jointe n’est pas une vidéo.');
        }

        $workspace = $conversation->getWorkspace();
        // Unified credit check (company pool + member/default learner cap) — throws 402 InsufficientCreditsException if exhausted.
        $this->credits->assertCanConsume($workspace, null, $user->getId());

        $cfg = $this->engine->config();
        if (!$cfg['configured']) {
            throw new RuntimeException('Aucun moteur de visionnage vidéo n’est configuré dans l’administration.');
        }

        // Reuse any active job already running for the same attachment & mode (idempotent).
        $existing = $this->em->getRepository(VideoVisionJobEntity::class)->findBy(
            ['conversation' => $conversation, 'attachment' => $attachment, 'mode' => $mode],
            ['createdAt' => 'DESC'],
            1,
        );
        if ($existing !== [] && $existing[0]->isActive()) {
            return $existing[0];
        }

        $driver = $this->engine->driver($cfg['provider']);
        $initialPersistent = $persistentOverride ?? ($cfg['persistent_mode'] === 'always' && $driver->supportsPersistentMode());

        $job = new VideoVisionJobEntity(
            conversation: $conversation,
            attachment: $attachment,
            requestedBy: $user,
            mode: $mode,
            provider: $cfg['provider'],
            model: $cfg['model'],
            execution: $cfg['execution'],
            persistent: $initialPersistent,
            instructions: $instructions,
        );
        $this->em->persist($job);
        $this->em->flush();

        $this->events->append($conversation, 'video-job', $job->toView());

        $jobId = (string) $job->getId();
        $this->afterResponse->later(function () use ($jobId, $persistentOverride): void {
            $this->processById($jobId, $persistentOverride);
        });

        return $job;
    }

    /**
     * Starts a queued job or polls a running persistent job. Safe to call from both `AfterResponse` and `cron.php`.
     */
    public function processById(string $jobId, ?bool $persistentOverride = null): void
    {
        $uuid = Uuid::fromString($jobId);
        $conn = $this->em->getConnection();

        // Atomic lease: flips queued -> uploading & increments attempts so MySQL ALWAYS reports
        // affected_rows=1 (even inside the same second as enqueue) and two workers never race.
        $now = new DateTimeImmutable();
        $staleCutoff = $now->modify('-' . self::STALE_UPLOADING_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        $claimed = $conn->executeStatement(
            "UPDATE video_vision_job
             SET status = CASE WHEN status = 'queued' THEN 'uploading' ELSE status END,
                 attempts = attempts + 1,
                 updated_at = ?
             WHERE id = ?
               AND (
                   status = 'queued'
                   OR (status = 'running' AND provider_response_id IS NOT NULL)
                   OR (status = 'uploading' AND updated_at < ? AND attempts < ?)
               )",
            [$now->format('Y-m-d H:i:s'), $uuid->getBytes(), $staleCutoff, self::MAX_ATTEMPTS],
        );
        if ($claimed !== 1) {
            return;
        }

        @set_time_limit(0);

        $this->scope->disable();
        $job = $this->em->find(VideoVisionJobEntity::class, new Id($jobId));
        if (!$job instanceof VideoVisionJobEntity) {
            return;
        }
        $this->em->refresh($job);
        if (!$job->isActive()) {
            return;
        }

        $conversation = $job->getConversation();
        $attachment = $job->getAttachment();
        $workspace = $job->getWorkspace();
        $user = $job->getRequestedBy();
        $driver = $this->engine->driver($job->getProvider());
        $cfg = $this->engine->config();

        $localPath = null;
        try {
            // Re-check workspace credit before starting/resuming work (polling an already-paid response still completes).
            if ($job->getProviderResponseId() === null) {
                $this->credits->assertCanConsume($workspace, null, $user?->getId());
            }

            $needsLocalFile = $job->getProviderResponseId() === null || $job->getExecution() === 'client';
            if ($needsLocalFile) {
                $localPath = $this->attachments->localCopy($attachment);
            }

            $facts = $job->getFacts();
            if ($facts === null && $localPath !== null) {
                $job->markUploading('Mesure de la vidéo (durée, scènes, audio)…');
                $this->em->flush();
                $this->events->append($conversation, 'video-job', $job->toView());

                $facts = $this->engine->inspector()->measure($localPath);
                $durationMs = $facts['duration'] !== null ? (int) round(((float) $facts['duration']) * 1000.0) : null;
                $usePersistent = $this->engine->shouldUsePersistent(
                    $job->getProvider(),
                    $facts['duration'],
                    $persistentOverride ?? ($job->isPersistent() ? true : null),
                );
                $job->setPersistent($usePersistent);
                $job->markUploading(
                    $job->getExecution() === 'server'
                        ? 'Envoi sécurisé de la vidéo au moteur de visionnage…'
                        : 'Préparation du visionnage local (vidéo conservée sur nos serveurs)…',
                    $facts,
                    $durationMs,
                );
                $this->em->flush();
                $this->events->append($conversation, 'video-job', $job->toView());
            }

            $facts = $facts ?? ['duration' => null, 'size' => null, 'fps' => null, 'has_audio' => false, 'cuts' => []];

            $transcript = '';
            if (!$driver->supportsNativeAudio() && $localPath !== null) {
                try {
                    $transcript = $this->attachments->transcribeLocalFile($localPath);
                } catch (Throwable) {
                    $transcript = '';
                }
            }

            $req = new VideoVisionRequest(
                localPath: $localPath ?? '',
                mimeType: $attachment->getMediaType(),
                fileName: $attachment->getName(),
                mode: $job->getMode(),
                model: $job->getModel(),
                execution: $job->getExecution(),
                persistent: $job->isPersistent(),
                persistentDeadline: $cfg['persistent_deadline'],
                instructions: $job->getInstructions(),
                facts: $facts,
                transcript: $transcript,
                videoId: (string) $attachment->getId(),
            );

            if ($job->getProviderResponseId() !== null) {
                $result = $driver->poll($job->getProviderResponseId(), $req);
            } else {
                $result = $driver->start($req);
            }

            if (!$result->isCompleted()) {
                $job->markRunning(
                    $result->providerResponseId,
                    $result->providerFileId ?? $job->getProviderFileId(),
                    $result->progressLabel ?: 'Visionnage approfondi en cours…',
                );
                $this->em->flush();
                $this->events->append($conversation, 'video-job', $job->toView());

                return;
            }

            // Completed: clean up any remote file immediately!
            $fileToClean = $result->providerFileId ?? $job->getProviderFileId();
            if ($fileToClean !== null) {
                $driver->cleanup($fileToClean);
                $job->clearProviderFileId();
            }

            $charged = $this->engine->chargeUsage($job->getProvider(), $job->getModel(), $result->usage, $workspace, $user);
            $job->markCompleted($result->structured, $result->markdown, $charged);

            // Cache dossier on attachment so all subsequent turns in this thread read it immediately.
            $attachment->keepText(mb_convert_encoding($result->markdown, 'UTF-8', 'UTF-8'));
            $this->em->flush();

            // Step 2 bridge: materialize completed `training` dossier into a real MediaAssetEntity
            // with Full-HD keyframes (`avant_K.jpg`), chapters, [x, y] targets, VisualEffects and narration.
            $bridged = null;
            if ($job->getMode() === VideoVisionJobEntity::MODE_TRAINING && $this->bridge !== null) {
                try {
                    if ($localPath === null || !is_file($localPath)) {
                        $localPath = $this->attachments->localCopy($attachment);
                    }
                    $bridged = $this->bridge->bridge($job, $localPath);
                } catch (Throwable) {
                    // Never lose the paid vision dossier if S3/quota prevents materializing the MediaAsset.
                    $bridged = null;
                }
            }

            $this->events->append($conversation, 'video-job', $job->toView());
            $this->turns->note($conversation, self::completionNote($job, $bridged));
        } catch (Throwable $e) {
            if ($job->getProviderFileId() !== null) {
                $driver->cleanup($job->getProviderFileId());
                $job->clearProviderFileId();
            }
            $cleanError = ProviderNames::hide($e->getMessage());
            $job->markFailed($cleanError);
            $this->em->flush();
            $this->events->append($conversation, 'video-job', $job->toView());
            $this->turns->note(
                $conversation,
                "Le visionnage de « {$attachment->getName()} » n’a pas pu aboutir : {$cleanError}",
            );
        } finally {
            if ($localPath !== null) {
                @unlink($localPath);
            }
        }
    }

    /** Called every minute by `PollVideoVisionJobs` cron listener to advance background/persistent jobs. */
    public function pollActiveJobs(): int
    {
        $conn = $this->em->getConnection();
        $staleCutoff = (new DateTimeImmutable())->modify('-' . self::STALE_UPLOADING_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        $rows = $conn->fetchFirstColumn(
            "SELECT id FROM video_vision_job
             WHERE status = 'queued'
                OR (status = 'running' AND provider_response_id IS NOT NULL)
                OR (status = 'uploading' AND updated_at < ? AND attempts < ?)
             ORDER BY updated_at ASC
             LIMIT " . self::POLL_BATCH,
            [$staleCutoff, self::MAX_ATTEMPTS],
        );

        $count = 0;
        foreach ($rows as $rawId) {
            $id = Uuid::fromBytes((string) $rawId)->toString();
            $this->processById($id);
            $count++;
        }

        return $count;
    }

    /** @return list<array<string,mixed>> */
    public function forConversation(ConversationEntity $conversation): array
    {
        $jobs = $this->em->getRepository(VideoVisionJobEntity::class)->findBy(
            ['conversation' => $conversation],
            ['createdAt' => 'DESC'],
            20,
        );

        return array_map(static fn(VideoVisionJobEntity $j): array => $j->toView(), $jobs);
    }

    /** @param array{asset:\Agent\Domain\Entities\MediaAssetEntity,request:\Agent\Domain\Entities\TrainingRequestEntity,keyframes:int,effects:int}|null $bridged */
    private static function completionNote(VideoVisionJobEntity $job, ?array $bridged = null): string
    {
        $name = $job->getAttachment()->getName();
        $structured = $job->getStructuredResult();

        if ($job->getMode() === VideoVisionJobEntity::MODE_TRAINING && is_array($structured)) {
            $steps = count((array) ($structured['steps'] ?? []));
            $warnings = count((array) ($structured['errors_and_pitfalls'] ?? []));
            $quiz = count((array) ($structured['quiz'] ?? []));
            $audio = count((array) ($structured['audio_highlights'] ?? []));
            $title = trim((string) ($structured['summary']['title'] ?? $name));
            $duration = $job->getDurationMs() !== null ? ' (' . VideoVisionPrompts::msToClock($job->getDurationMs()) . ')' : '';

            $parts = [
                "{$steps} étape" . ($steps > 1 ? 's' : '') . ' découpée' . ($steps > 1 ? 's' : ''),
            ];
            if ($bridged !== null && $bridged['keyframes'] > 0) {
                $kf = $bridged['keyframes'];
                $parts[] = "{$kf} capture" . ($kf > 1 ? 's' : '') . ' HD extraite' . ($kf > 1 ? 's' : '');
            }
            if ($audio > 0) {
                $parts[] = "{$audio} repère" . ($audio > 1 ? 's' : '') . ' sonore' . ($audio > 1 ? 's' : '');
            }
            if ($warnings > 0) {
                $parts[] = "{$warnings} point" . ($warnings > 1 ? 's' : '') . ' de vigilance';
            }
            if ($bridged !== null && $bridged['effects'] > 0) {
                $fx = $bridged['effects'];
                $parts[] = "{$fx} repère" . ($fx > 1 ? 's' : '') . ' visuel' . ($fx > 1 ? 's' : '') . ' pré-positionné' . ($fx > 1 ? 's' : '');
            }
            if ($quiz > 0) {
                $parts[] = "{$quiz} question" . ($quiz > 1 ? 's' : '') . ' de quiz';
            }

            $tail = $bridged !== null
                ? ' La vidéo et ses étapes illustrées sont en cours de préparation pour le lecteur et le guide PDF. '
                    . 'Dis-moi si tu veux inspecter les captures, ajuster la voix off ou les repères visuels, ou assembler la formation complète avec le quiz.'
                : ' Dis-moi si tu veux consulter le détail, ajuster le script/les étapes, ou bâtir le module complet.';

            return "Visionnage terminé pour « {$title} »{$duration} : " . implode(', ', $parts) . '.' . $tail;
        }

        if ($job->getMode() === VideoVisionJobEntity::MODE_REFERENCE) {
            return "Fiche de référence terminée pour « {$name} » (plans, paroles, son, style visuel et rythme). Tu peux maintenant demander la création d’un film dans ce style.";
        }

        return "Analyse vidéo terminée pour « {$name} ». Demande-moi le compte rendu détaillé ou une suite précise.";
    }
}
