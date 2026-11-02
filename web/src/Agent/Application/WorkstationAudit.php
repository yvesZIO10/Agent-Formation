<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\WorkstationEntity;
use Shared\Infrastructure\Audit\SecurityAuditTrail;

/** What a workstation token did, in the signed ledger. Never a body. */
class WorkstationAudit
{
    public function __construct(private SecurityAuditTrail $audit)
    {
    }

    /** @param array<string,bool|int|string|null> $metadata */
    public function record(
        WorkstationEntity $workstation,
        string $event,
        string $subjectType,
        string $subjectId,
        string $outcome = 'success',
        array $metadata = [],
    ): void {
        $this->audit->recordBestEffort(
            $event,
            $outcome,
            'workstation',
            (string) $workstation->getId(),
            $subjectType,
            $subjectId,
            (string) $workstation->getWorkspace()->getId(),
            $metadata,
        );
    }
}
