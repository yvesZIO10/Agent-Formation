<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Alerts;

use Easy\Container\Attributes\Inject;

/**
 * The serious errors waiting for the e-mail of the operator (mise en service pilote, PR 4): written by AlertHandler
 * as they happen, sent together by the scheduled task SendAlerts, one e-mail every 15 minutes at most.
 *
 * ponytail: files of one server; a table when the platform runs on several.
 */
final class Alerts
{
    public const EVERY_SECONDS = 900;

    public function __construct(
        #[Inject('config.dirs.log')]
        private string $dir,
    ) {
    }

    public function add(string $text): void
    {
        $line = json_encode(['at' => time(), 'text' => mb_substr($text, 0, 500)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        @file_put_contents($this->file('alerts.jsonl'), $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * The alerts waiting, taken out of the file, when the last try is 15 minutes old at least.
     *
     * @return list<array{at:int,text:string}>
     */
    public function take(?int $now = null): array
    {
        $now ??= time();
        $file = $this->file('alerts.jsonl');
        clearstatcache();
        if (!is_file($file) || filesize($file) === 0 || $now - (int) @filemtime($this->file('alerts.sent')) < self::EVERY_SECONDS) {
            return [];
        }
        @touch($this->file('alerts.sent'), $now);
        $taken = $file . '.taken';
        if (!@rename($file, $taken)) {
            return [];
        }
        $alerts = [];
        foreach (file($taken, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $alert = json_decode($line, true);
            if (is_array($alert) && is_int($alert['at'] ?? null) && is_string($alert['text'] ?? null)) {
                $alerts[] = ['at' => $alert['at'], 'text' => $alert['text']];
            }
        }
        @unlink($taken);

        return $alerts;
    }

    /** @param list<array{at:int,text:string}> $alerts Not sent: they wait for the next try. */
    public function giveBack(array $alerts): void
    {
        $lines = array_map(static fn(array $a): string => (string) json_encode($a, JSON_UNESCAPED_UNICODE) . "\n", $alerts);
        @file_put_contents($this->file('alerts.jsonl'), implode('', $lines), FILE_APPEND | LOCK_EX);
    }

    private function file(string $name): string
    {
        return rtrim($this->dir, '/') . '/' . $name;
    }
}
