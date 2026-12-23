<?php

declare(strict_types=1);

namespace Ai\Application;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Domain\Entities\AiModelEntity;
use Ai\Infrastructure\OpenRouterCatalog;
use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Throwable;

/**
 * Every Claude model, read from Anthropic's own list four times a day: nobody adds one by hand any more.
 *
 * A new version takes the place of the one before it in its line (Opus, Sonnet…): offered if that one is offered,
 * to the same plans, with the same efforts. An older version, or a line never offered, is listed but off. What the
 * administrator set is never changed, except for a model Anthropic no longer serves, turned off.
 *
 * Anthropic's list has no price: the catalog of OpenRouter does. A model whose price is not known yet waits for the
 * next reading, or its tokens would be free.
 */
class ClaudeCatalog
{
    private const EVERY = 21_600;

    /** The older versions, after everything offered. */
    private const LAST = 200;

    public function __construct(
        private ClaudeRelay $relay,
        private OpenRouterCatalog $openRouter,
        private AiModels $models,
        private EntityManagerInterface $em,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $mark = rtrim($this->cacheDir, '/') . '/anthropic/synced';
        if (!$this->relay->isConfigured() || (is_file($mark) && filemtime($mark) > time() - self::EVERY)) {
            return;
        }
        // Marked before trying: an unreachable API is not called again each minute.
        @mkdir(dirname($mark), 0775, true);
        touch($mark);
        try {
            $this->openRouter->all(refresh: true);
            $this->sync();
        } catch (Throwable $e) {
            error_log('Claude catalog: ' . $e->getMessage());
        }
    }

    /** @return int How many models were added. */
    public function sync(): int
    {
        $listed = $this->relay->models();
        $stored = [];
        foreach ($this->models->all() as $model) {
            if ($model->getProvider() === 'anthropic') {
                $stored[self::undated($model->getModelKey())] = $model;
            }
        }
        $prices = [];
        foreach ($this->openRouter->all()['models'] as $entry) {
            if (str_starts_with($entry['id'], 'anthropic/')) {
                $prices[str_replace('.', '-', substr($entry['id'], 10))] = $entry;
            }
        }

        // The newest version already here, by line: the list comes newest first.
        $latest = [];
        $rank = [];
        foreach ($listed as $i => $m) {
            $key = self::undated($m['id']);
            $rank[$key] = $i;
            if (isset($stored[$key])) {
                $latest[$m['line'] ?? ''] ??= $key;
            }
        }

        $added = 0;
        foreach ($listed as $m) {
            $key = self::undated($m['id']);
            $facts = self::facts($m, $prices[$key] ?? null);
            if (isset($stored[$key])) {
                $facts['prices'] ??= $stored[$key]->getFacts()['prices'] ?? null;
                $stored[$key]->refresh($facts);
                continue;
            }
            if ($facts['prices'] === null) {
                continue;
            }
            $model = new AiModelEntity('anthropic', $m['id'], 'llm', $facts['name'], $facts);
            $before = isset($m['line'], $latest[$m['line']]) ? $latest[$m['line']] : null;
            if ($before !== null && $rank[$key] < $rank[$before]) {
                $old = $stored[$before];
                $model->configure(null, null, $old->isEnabled(), $old->getEfforts(), $old->getDefaultEffort(), $old->getPosition() - 1);
                $model->offerTo($old->getPlans());
            } else {
                $model->configure(null, null, false, null, null, self::LAST);
            }
            $this->em->persist($model);
            $added++;
        }

        foreach ($stored as $key => $model) {
            if (!isset($rank[$key])) {
                $model->configure(null, null, false, null, null, null);
            }
        }
        $this->em->flush();

        return $added;
    }

    /**
     * @param array<string,mixed> $m A model of Anthropic's list.
     * @param array<string,mixed>|null $priced The same one in the catalog of OpenRouter.
     * @return array<string,mixed>
     */
    private static function facts(array $m, ?array $priced): array
    {
        $can = (array) ($m['capabilities'] ?? []);
        $on = static fn(mixed $c): bool => is_array($c) && ($c['supported'] ?? false) === true;
        $thinking = array_keys(array_filter((array) ($can['thinking']['types'] ?? []), $on));
        $prices = $priced['prices'] ?? [];
        foreach (['prompt', 'completion', 'cache_read', 'cache_write'] as $part) {
            if (!is_numeric($prices[$part] ?? null) || (float) $prices[$part] <= 0) {
                $prices = null;
                break;
            }
        }

        return [
            'id' => $m['id'],
            'name' => (string) ($m['display_name'] ?? $m['id']),
            'provider' => 'anthropic',
            'type' => 'llm',
            'input' => ['text', 'image', 'file'],
            'output' => ['text'],
            'context' => (int) ($m['max_input_tokens'] ?? 0),
            'prices' => $prices,
            'tools' => true,
            // The conversation asks for adaptive thinking and compaction: the models before Claude 4.6 refuse them.
            'messages_api' => in_array('adaptive', $thinking, true) && $on($can['context_management']['compact_20260112'] ?? null),
            'reasoning' => [
                'supported_efforts' => array_values(array_filter(AiModelEntity::EFFORTS, static fn(string $e): bool => $on($can['effort'][$e] ?? null))),
                'default_effort' => $priced['reasoning']['default_effort'] ?? null,
            ],
            'thinking' => $thinking,
            'lifecycle' => (string) ($m['lifecycle'] ?? 'active'),
            'zdr' => false,
        ];
    }

    /** `claude-haiku-4-5-20251001` is `claude-haiku-4-5` elsewhere. */
    private static function undated(string $id): string
    {
        return (string) preg_replace('/-\d{8}\z/', '', $id);
    }
}
