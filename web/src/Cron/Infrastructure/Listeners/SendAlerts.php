<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Shared\Infrastructure\Alerts\Alerts;
use Shared\Infrastructure\Email\EmailService;
use Throwable;

/**
 * The serious errors of the last minutes, in one e-mail to ADMIN_EMAIL: 15 minutes at least between two, the same
 * error counted once (mise en service pilote, PR 4). A stopped service is told by the outside monitor (/health).
 */
class SendAlerts
{
    private const LISTED = 20;

    public function __construct(private Alerts $alerts, private EmailService $email)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        $to = trim((string) env('ADMIN_EMAIL'));
        if ($to === '') {
            return;
        }
        $alerts = $this->alerts->take();
        if ($alerts === []) {
            return;
        }
        try {
            $this->email->sendTextOrFail([$to], self::subject(count($alerts)), self::text($alerts));
        } catch (Throwable $error) {
            $this->alerts->giveBack($alerts);
            throw $error;
        }
    }

    private static function subject(int $count): string
    {
        $site = trim((string) env('SITE_DOMAIN')) ?: 'Agent-Formation';

        return $count === 1 ? "{$site} : 1 erreur grave" : "{$site} : {$count} erreurs graves";
    }

    /** @param list<array{at:int,text:string}> $alerts */
    public static function text(array $alerts): string
    {
        $groups = [];
        foreach ($alerts as $alert) {
            $groups[$alert['text']] = ['count' => ($groups[$alert['text']]['count'] ?? 0) + 1, 'at' => $alert['at']];
        }
        uasort($groups, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        $lines = [];
        foreach (array_slice($groups, 0, self::LISTED, true) as $text => $group) {
            $lines[] = sprintf('- %d × %s (dernière : %s UTC)', $group['count'], $text, gmdate('d/m H:i', $group['at']));
        }
        $rest = count($groups) - self::LISTED;

        return "Erreurs graves de la plateforme depuis le dernier e-mail :\n\n" . implode("\n", $lines)
            . ($rest > 0 ? "\n- et {$rest} autres" : '')
            . "\n\nLe détail : docker compose logs app, ou var/log/error-*.log dans le conteneur.\n";
    }
}
