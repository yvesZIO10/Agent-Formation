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
 * The GPT models reached at OpenAI with the key of the platform, as `ClaudeCatalog` does for Claude. OpenAI's own list
 * gives only names: the efforts, the prices and the context are those of the same model in the catalog of OpenRouter,
 * and a model it does not know is left out, or its tokens would be free.
 *
 * The newest version of each line (Luna, Terra, Sol, Astra) comes in offered; the others are listed but off.
 */
class OpenAiCatalog
{
    private const EVERY = 21_600;
    /** After Claude, before what the administrator took at OpenRouter. */
    private const PLACE = 60;
    private const LAST = 210;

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
        $mark = rtrim($this->cacheDir, '/') . '/openai/synced';
        if (!$this->relay->isConfigured('openai') || (is_file($mark) && filemtime($mark) > time() - self::EVERY)) {
            return;
        }
        // Marked before trying: an unreachable API is not called again each minute.
        @mkdir(dirname($mark), 0775, true);
        touch($mark);
        try {
            $this->sync();
        } catch (Throwable $e) {
            error_log('OpenAI catalog: ' . $e->getMessage());
        }
    }

    /** @return int How many models were added. */
    public function sync(): int
    {
        $listed = array_flip(array_column($this->relay->models('openai'), 'id'));
        $known = $newest = [];
        foreach ($this->openRouter->all()['models'] as $entry) {
            $key = str_starts_with($entry['id'], 'openai/') ? substr($entry['id'], 7) : '';
            if (!isset($listed[$key]) || !self::converses($entry)) {
                continue;
            }
            $known[$key] = ['id' => $key, 'name' => (string) preg_replace('/\AOpenAI:\s*/', '', $entry['name']), 'provider' => 'openai'] + $entry;
            if (preg_match('/\Agpt-(\d+(?:\.\d+)?)-(luna|terra|sol|astra)\z/', $key, $m) === 1 && version_compare($m[1], $newest[$m[2]][0] ?? '0', '>')) {
                $newest[$m[2]] = [$m[1], $key];
            }
        }
        $newest = array_column($newest, 1);

        $added = 0;
        foreach ($this->models->all() as $model) {
            if ($model->getProvider() !== 'openai') {
                continue;
            }
            $key = $model->getModelKey();
            if (isset($known[$key])) {
                $model->refresh($known[$key]);
                unset($known[$key]);
            } elseif (!isset($listed[$key])) {
                $model->configure(null, null, false, null, null, null);
            }
        }
        foreach ($known as $key => $facts) {
            $model = new AiModelEntity('openai', $key, 'llm', $facts['name'], $facts);
            $model->configure(null, null, in_array($key, $newest, true), null, null, in_array($key, $newest, true) ? self::PLACE : self::LAST);
            $this->em->persist($model);
            $added++;
        }
        $this->em->flush();

        return $added;
    }

    /** @param array<string,mixed> $entry */
    private static function converses(array $entry): bool
    {
        return $entry['type'] === 'llm' && $entry['tools'] && !in_array('image', $entry['output'], true)
            && ($entry['reasoning']['supported_efforts'] ?? []) !== []
            && (float) $entry['prices']['prompt'] > 0 && (float) $entry['prices']['completion'] > 0;
    }
}
