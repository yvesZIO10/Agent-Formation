<?php

declare(strict_types=1);

namespace Ai\Domain\Exceptions;

use Ai\Application\AgentLimits;
use RuntimeException;

/** The emergency stop is on: no agent of this company works until a person lifts it. */
final class AgentStoppedException extends RuntimeException
{
    /** @param AgentLimits::PLATFORM|AgentLimits::COMPANY $by */
    public function __construct(public readonly string $by)
    {
        parent::__construct($by === AgentLimits::PLATFORM
            ? 'L\'agent est arrêté pour le moment, par l\'équipe de la plateforme. Vos conversations et vos contenus restent accessibles.'
            : 'L\'agent est arrêté pour toute l\'entreprise. Un responsable peut le relancer dans Configuration, onglet Paramètres.');
    }
}
