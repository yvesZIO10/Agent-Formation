<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\PairingCodeEntity;
use Agent\Domain\Entities\WorkstationEntity;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

class WorkstationPairing
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
    ) {
    }

    /**
     * Spends the code by a conditional UPDATE: of two concurrent exchanges
     * only one finds it unused. Only the code names its workspace, hence the
     * global read.
     */
    public function exchange(string $code): ?WorkstationEntity
    {
        $hash = PairingCodeEntity::hashCode($code);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $spent = $this->em->getConnection()->executeStatement(
            'UPDATE workstation_pairing_code SET used_at = ?'
            . ' WHERE code_hash = ? AND used_at IS NULL AND expires_at > ?',
            [$now, $hash, $now],
        );

        if ($spent !== 1) {
            return null;
        }

        return $this->scope->global(function () use ($hash): WorkstationEntity {
            $pairing = $this->em->getRepository(PairingCodeEntity::class)->findOneBy(['codeHash' => $hash]);
            $workstation = new WorkstationEntity($pairing->getWorkspace(), $pairing->getName(), $pairing->getUser());
            $this->em->persist($workstation);

            return $workstation;
        });
    }
}
