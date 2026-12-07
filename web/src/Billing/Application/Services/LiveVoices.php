<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Crédit unifié, PR 3d: a live voice (gpt-live, the dictation) is paid by the minute it lasts, measured here. The
 * server notes when it opens; the screen signals each minute and when it hangs up, and each signal pays the time
 * since the last one, at the line « openai/{model}:minute » of « Coûts et crédits ». The id is the call's secret:
 * only the screen that opened it knows it. A company whose credit runs out mid-call is told so, and the screen hangs up.
 */
class LiveVoices
{
    /** ponytail: a call no screen ends is paid at most this long; a hang-up from OpenAI's side would end it exactly. */
    public const MAX_MINUTES = 180;

    public function __construct(
        private EntityManagerInterface $em,
        private CreditMeter $meter,
        private Credits $credits,
        private WorkspaceScope $scope,
    ) {
    }

    /**
     * A call has just opened: the time starts now. Returns its id, for the screen. Refused (402) when the company has
     * nothing left: the screen never gets its answer, so the call never connects.
     */
    public function open(WorkspaceEntity $payer, ?UserEntity $by, string $model): string
    {
        $this->credits->assertCanConsume($payer, null, $by?->getId());
        $id = Uuid::uuid4();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO live_voice (id, workspace_id, user_id, model, started_at, paid_until) VALUES (?, ?, ?, ?, NOW(3), NOW(3))',
            [$id->getBytes(), $payer->getId()->getValue()->getBytes(), $by?->getId()->getValue()->getBytes(), $model],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );

        return $id->toString();
    }

    /**
     * The screen's signal, each minute and at the end: pays the minutes since the last one. Refused once the company
     * has nothing left, so the screen hangs up. A call already ended, or unknown, costs nothing more.
     */
    public function signal(string $id, bool $end): void
    {
        $db = $this->em->getConnection();
        $bytes = Uuid::fromString($id)->getBytes();
        $row = $db->transactional(static function () use ($db, $bytes, $end): ?array {
            $row = $db->fetchAssociative(
                'SELECT workspace_id, user_id, model, TIMESTAMPDIFF(MICROSECOND, paid_until, LEAST(NOW(3), started_at + INTERVAL ' . self::MAX_MINUTES . ' MINUTE)) / 60e6 AS minutes'
                    . ' FROM live_voice WHERE id = ? AND ended_at IS NULL FOR UPDATE',
                [$bytes],
                [ParameterType::BINARY],
            );
            if ($row === false) {
                return null;
            }
            $db->executeStatement(
                'UPDATE live_voice SET paid_until = GREATEST(paid_until, LEAST(NOW(3), started_at + INTERVAL ' . self::MAX_MINUTES . ' MINUTE)), ended_at = IF(?, NOW(3), NULL) WHERE id = ?',
                [$end ? 1 : 0, $bytes],
                [ParameterType::INTEGER, ParameterType::BINARY],
            );

            return $row;
        });
        if ($row === null) {
            return;
        }
        // A visitor of an Agent Live signs in to nothing: the call is settled within its company.
        $this->scope->within(new Id(Uuid::fromBytes($row['workspace_id'])->toString()), function () use ($row, $id, $end): void {
            $workspace = $this->em->find(WorkspaceEntity::class, new Id(Uuid::fromBytes($row['workspace_id'])->toString()));
            if ($workspace === null) {
                return;
            }
            $user = $row['user_id'] === null ? null : $this->em->find(UserEntity::class, new Id(Uuid::fromBytes($row['user_id'])->toString()));
            // A model named with its provider (« google/… ») keeps it; one without is OpenAI's, as before Google.
            $line = (str_contains((string) $row['model'], '/') ? $row['model'] : "openai/{$row['model']}") . ':minute';
            $this->meter->charge('voice', [$line => max(0.0, (float) $row['minutes'])], "voice:$id", $workspace, $user);
            if (!$end) {
                $this->credits->assertCanConsume($workspace, null, $user?->getId());
            }
        });
    }
}
