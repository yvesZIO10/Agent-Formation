<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/** Adds what a Claude call used to its run, counted in the database. */
class RunUsage
{
    /**
     * Micro-dollars per million tokens, first-party prices known on 02/11/2026.
     * Cache writes at 1.25x the input are supposed, as in the agent.
     */
    private const PRICES = [
        'claude-sonnet-5-5' => [
            'input' => 2_000_000,
            'output' => 10_000_000,
            'cache_read' => 200_000,
            'cache_write' => 2_500_000,
        ],
        'claude-haiku-5-5' => [
            'input' => 100_000,
            'output' => 500_000,
            'cache_read' => 10_000,
            'cache_write' => 125_000,
        ],
    ];

    /** Haiku costs five times more above this prompt; cache prices supposed to follow. */
    private const HAIKU_LONG_PROMPT = 100_000;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public static function isAllowedModel(mixed $model): bool
    {
        return is_string($model) && isset(self::PRICES[$model]);
    }

    /**
     * Rounded up: many small calls never add up to less than they cost.
     *
     * @param array{input:int,output:int,cache_read:int,cache_write:int} $tokens
     */
    public static function costMicroUsd(string $model, array $tokens): int
    {
        $prompt = $tokens['input'] + $tokens['cache_read'] + $tokens['cache_write'];
        $factor = $model === 'claude-haiku-5-5' && $prompt > self::HAIKU_LONG_PROMPT ? 5 : 1;

        $total = 0;
        foreach (self::PRICES[$model] as $kind => $price) {
            $total += $tokens[$kind] * $price * $factor;
        }

        return intdiv($total + 999_999, 1_000_000);
    }

    /** @param array{input:int,output:int,cache_read:int,cache_write:int} $tokens */
    public function add(AgentRunEntity $run, string $model, array $tokens): int
    {
        $cost = self::costMicroUsd($model, $tokens);

        $this->em->getConnection()->executeStatement(
            'UPDATE agent_run SET input_tokens = input_tokens + ?, output_tokens = output_tokens + ?,'
            . ' cache_read_tokens = cache_read_tokens + ?, cache_write_tokens = cache_write_tokens + ?,'
            . ' cost_micro_usd = cost_micro_usd + ? WHERE id = ?',
            [
                $tokens['input'],
                $tokens['output'],
                $tokens['cache_read'],
                $tokens['cache_write'],
                $cost,
                $run->getId()->getValue()->getBytes(),
            ],
            [
                ParameterType::INTEGER,
                ParameterType::INTEGER,
                ParameterType::INTEGER,
                ParameterType::INTEGER,
                ParameterType::INTEGER,
                ParameterType::BINARY,
            ],
        );

        return $cost;
    }
}
