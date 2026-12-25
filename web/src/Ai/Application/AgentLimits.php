<?php

declare(strict_types=1);

namespace Ai\Application;

use Ai\Domain\Exceptions\AgentStoppedException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * What holds the agents of a company: the credits one work may take, and the emergency stop, of the platform or its own.
 *
 * Read in the database each time, never in the settings a process is given when it starts: one that has worked for hours
 * must see a stop within the second.
 */
class AgentLimits
{
    /** An ordinary work takes about fifteen credits, a study with twenty searches on the web less than three hundred. */
    public const BUDGET = 500;
    public const LEAST_BUDGET = 20;
    public const MOST_BUDGET = 100_000;

    /** Who stopped the agents. */
    public const PLATFORM = 'platform';
    public const COMPANY = 'company';

    private Connection $db;

    public function __construct(EntityManagerInterface $em)
    {
        $this->db = $em->getConnection();
    }

    /** The credits one work of the agent may take in this company until its creator gives a sign. */
    public function budget(Id $workspace): float
    {
        return (float) ($this->of($workspace, 'agent_budget') ?? $this->ofPlatform());
    }

    /** The same, where the company has not set its own. */
    public function ofPlatform(): float
    {
        return (float) ($this->settings()['work_budget'] ?? self::BUDGET);
    }

    /** @return self::PLATFORM|self::COMPANY|null Null: its agents may work. */
    public function stoppedBy(?Id $workspace): ?string
    {
        if (($this->settings()['stopped_at'] ?? null) !== null) {
            return self::PLATFORM;
        }

        return $workspace !== null && $this->of($workspace, 'agent_stopped_at') !== null ? self::COMPANY : null;
    }

    /** @return array{stopped_at:?string,companies:int} What is stopped: the platform, since when, and how many companies by themselves. */
    public function stopped(): array
    {
        $at = $this->settings()['stopped_at'] ?? null;

        return [
            'stopped_at' => is_string($at) ? $at : null,
            'companies' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM workspace WHERE agent_stopped_at IS NOT NULL'),
        ];
    }

    /** @throws AgentStoppedException */
    public function assertRunning(Id $workspace): void
    {
        $by = $this->stoppedBy($workspace);
        if ($by !== null) {
            throw new AgentStoppedException($by);
        }
    }

    private function of(Id $workspace, string $column): ?string
    {
        $value = $this->db->fetchOne("SELECT $column FROM workspace WHERE id = ?", [$workspace->getValue()->getBytes()], [ParameterType::BINARY]);

        return $value === null || $value === false ? null : (string) $value;
    }

    /** @return array<string,mixed> The settings « ai » of the platform, as they are now. */
    private function settings(): array
    {
        $value = $this->db->fetchOne('SELECT value FROM `option` WHERE `key` = ?', ['ai']);

        return is_string($value) ? (array) json_decode($value, true) : [];
    }
}
