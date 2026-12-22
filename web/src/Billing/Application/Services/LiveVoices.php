<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Infrastructure\LiveSessions;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 3d: a live voice (gpt-live, the dictation) is paid by the minute it lasts, measured here. The
 * server notes when it opens; the screen signals each minute and when it hangs up, and each signal pays the time
 * since the last one, at the line « openai/{model}:minute » of « Coûts et crédits ». The id is the call's secret:
 * only the screen that opened it knows it. A company whose credit runs out mid-call is told so (402), and the call ends.
 *
 * Audit sécurité du 11/12: the time is the server's, and so is the end. The provider's call is hung up from here when
 * the screen ends it, at its cap, when the credit runs out, or once the screen stops signalling (the cron, each
 * minute): a screen that says « ended » and keeps talking, or that never signals, no longer talks for free.
 */
class LiveVoices
{
    /** The longest call: past it, it ends and is hung up, even while its screen still signals. */
    public const MAX_MINUTES = 180;
    /** The screen signals each minute: silent longer than this, its call is paid up to now and hung up. */
    public const STALE_MINUTES = 3;
    /** Calls a person may open in OPENS_WINDOW seconds: a mic pressed now and then, not a script on the company's credit. */
    public const OPENS_LIMIT = 30;
    public const OPENS_WINDOW = 600;

    public function __construct(
        private EntityManagerInterface $em,
        private CreditMeter $meter,
        private Credits $credits,
        private WorkspaceScope $scope,
        // Read when needed, to hang up: the voice sessions are a large graph, and a signal rarely ends a call.
        private ?ContainerInterface $container = null,
    ) {
    }

    /**
     * Pre-flight credit check before opening any upstream voice provider session (OpenAI/Google/ElevenLabs).
     * Throws InsufficientCreditsException (402) without wasting an external session or rate-limit slot.
     */
    public function assertCanOpen(WorkspaceEntity $payer, ?UserEntity $by = null): void
    {
        $this->scope->within($payer, function () use ($payer, $by): void {
            $this->credits->assertCanConsume($payer, null, $by?->getId());
        });
    }

    /**
     * A call has just opened: the time starts now. Returns its id, for the screen. Refused (402) when the company has
     * nothing left: the screen never gets its answer, so the call never connects.
     * Lot 17, PR 17.2: optional per-session `$maxMinutes` cap (e.g. <= 5 min for AI Oral Roleplay).
     * `$call`: the provider's handle (LiveSessions), to hang up from the server. A person has one call at a time: the
     * calls they left open that the server can hang up end here, paid up to now (one without a handle would go on
     * unpaid: it stays paid by its signals).
     */
    public function open(WorkspaceEntity $payer, ?UserEntity $by, string $model, ?int $maxMinutes = null, ?string $call = null): string
    {
        $db = $this->em->getConnection();
        try {
            $this->assertCanOpen($payer, $by);
            if ($by !== null) {
                // ponytail: two opens at the same instant may both stay open; the screens' rate limit bounds it.
                $open = $db->fetchFirstColumn(
                    'SELECT id FROM live_voice WHERE ended_at IS NULL AND user_id = ? AND provider_call IS NOT NULL',
                    [$by->getId()->getValue()->getBytes()],
                    [ParameterType::BINARY],
                );
                foreach ($open as $previous) {
                    $this->settleSignal(Uuid::fromBytes($previous)->toString(), true, null, null);
                }
            }
            $cap = $maxMinutes !== null ? max(1, min(self::MAX_MINUTES, $maxMinutes)) : self::MAX_MINUTES;
            $id = Uuid::uuid4();
            $db->executeStatement(
                'INSERT INTO live_voice (id, workspace_id, user_id, model, max_minutes, provider_call, started_at, paid_until) VALUES (?, ?, ?, ?, ?, ?, NOW(3), NOW(3))',
                [$id->getBytes(), $payer->getId()->getValue()->getBytes(), $by?->getId()->getValue()->getBytes(), $model, $cap, $call],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING],
            );

            return $id->toString();
        } catch (Throwable $e) {
            // Not counted, so never paid: the provider's call ends with the refusal.
            $this->hangUp($call);
            throw $e;
        }
    }

    /**
     * The screen's signal, each minute and at the end: pays the minutes since the last one. Refused once the company
     * has nothing left, so the screen hangs up. A call already ended, or unknown, costs nothing more.
     * Returns true when the session is now ended (either requested via `$end` or because its `max_minutes` ceiling was reached).
     */
    public function signal(string $id, bool $end, ?UserEntity $caller = null): bool
    {
        return $this->settleSignal($id, $end, null, $caller, requireMatchingUserWhenOwned: $caller !== null);
    }

    /**
     * Lot 17, PR 17.2: Scoped signal used by authenticated learner endpoints (e.g. roleplay `/finish`)
     * so a caller can only close a `live_voice` row belonging to their own `(workspace_id, user_id)`.
     */
    public function signalForOwner(string $id, WorkspaceEntity $workspace, UserEntity $user, bool $end): bool
    {
        return $this->settleSignal($id, $end, $workspace, $user, requireMatchingUserWhenOwned: true);
    }

    /** Each minute, from the cron: a call whose screen went silent, or past its cap, is paid up to now and hung up. */
    public function __invoke(CronEvent $event): void
    {
        $due = $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM live_voice WHERE ended_at IS NULL AND (paid_until < NOW(3) - INTERVAL ' . self::STALE_MINUTES . ' MINUTE'
                . ' OR NOW(3) >= started_at + INTERVAL max_minutes MINUTE)',
        );
        foreach ($due as $id) {
            try {
                $this->settleSignal(Uuid::fromBytes($id)->toString(), true, null, null);
            } catch (Throwable) {
                // One call that fails to settle leaves the others to theirs.
            }
        }
    }

    private function settleSignal(
        string $id,
        bool $end,
        ?WorkspaceEntity $ownerWorkspace,
        ?UserEntity $ownerUser,
        bool $requireMatchingUserWhenOwned = false,
    ): bool {
        $db = $this->em->getConnection();
        $bytes = Uuid::fromString($id)->getBytes();
        $row = $db->transactional(static function () use ($db, $bytes, $end, $ownerWorkspace, $ownerUser, $requireMatchingUserWhenOwned): ?array {
            $sql = 'SELECT workspace_id, user_id, model, max_minutes, provider_call,'
                . ' TIMESTAMPDIFF(MICROSECOND, paid_until, LEAST(NOW(3), started_at + INTERVAL max_minutes MINUTE)) / 60e6 AS minutes,'
                . ' (NOW(3) >= started_at + INTERVAL max_minutes MINUTE) AS cap_reached'
                . ' FROM live_voice WHERE id = ? AND ended_at IS NULL';
            $params = [$bytes];
            $types = [ParameterType::BINARY];
            if ($ownerWorkspace !== null && $ownerUser !== null) {
                $sql .= ' AND workspace_id = ? AND user_id = ?';
                $params[] = $ownerWorkspace->getId()->getValue()->getBytes();
                $params[] = $ownerUser->getId()->getValue()->getBytes();
                $types[] = ParameterType::BINARY;
                $types[] = ParameterType::BINARY;
            }
            $sql .= ' FOR UPDATE';

            $row = $db->fetchAssociative($sql, $params, $types);
            if ($row === false) {
                return null;
            }
            if ($requireMatchingUserWhenOwned && $row['user_id'] !== null) {
                $callerBytes = $ownerUser?->getId()->getValue()->getBytes();
                if ($callerBytes === null || !hash_equals((string) $row['user_id'], $callerBytes)) {
                    return ['forbidden' => true];
                }
            }
            $shouldEnd = $end || !empty($row['cap_reached']);
            $db->executeStatement(
                'UPDATE live_voice SET paid_until = GREATEST(paid_until, LEAST(NOW(3), started_at + INTERVAL max_minutes MINUTE)), ended_at = IF(?, NOW(3), NULL) WHERE id = ?',
                [$shouldEnd ? 1 : 0, $bytes],
                [ParameterType::INTEGER, ParameterType::BINARY],
            );

            $row['should_end'] = $shouldEnd;

            return $row;
        });
        if (isset($row['forbidden'])) {
            return false;
        }
        if ($row === null) {
            return $ownerWorkspace === null;
        }
        $ended = (bool) $row['should_end'];
        try {
            // A visitor of an Agent Live signs in to nothing: the call is settled within its company.
            $this->scope->within(new Id(Uuid::fromBytes($row['workspace_id'])->toString()), function () use ($row, $id, $ended): void {
                $workspace = $this->em->find(WorkspaceEntity::class, new Id(Uuid::fromBytes($row['workspace_id'])->toString()));
                if ($workspace === null) {
                    return;
                }
                $user = $row['user_id'] === null ? null : $this->em->find(UserEntity::class, new Id(Uuid::fromBytes($row['user_id'])->toString()));
                // A model named with its provider (« google/… ») keeps it; one without is OpenAI's, as before Google.
                $line = (str_contains((string) $row['model'], '/') ? $row['model'] : "openai/{$row['model']}") . ':minute';
                $this->meter->charge('voice', [$line => max(0.0, (float) $row['minutes'])], "voice:$id", $workspace, $user);
                if (!$ended) {
                    $this->credits->assertCanConsume($workspace, null, $user?->getId());
                }
            });
        } catch (InsufficientCreditsException $e) {
            // The credit is used up: the call ends here, whatever the screen does with its 402.
            $db->executeStatement('UPDATE live_voice SET ended_at = NOW(3) WHERE id = ? AND ended_at IS NULL', [$bytes], [ParameterType::BINARY]);
            $ended = true;
            throw $e;
        } finally {
            if ($ended) {
                $this->hangUp($row['provider_call']);
            }
        }

        return $ended;
    }

    /**
     * The provider's side of the call ends with ours; a socket (Google, ElevenLabs) has no handle, and ends on its own.
     * Never fails a signal nor a refusal: the provider's own limit ends what this misses.
     */
    private function hangUp(?string $call): void
    {
        if ($call === null || $this->container === null) {
            return;
        }
        try {
            $this->container->get(LiveSessions::class)->hangUp($call);
        } catch (Throwable) {
            // Best effort, as LiveSessions::hangUp itself.
        }
    }
}
