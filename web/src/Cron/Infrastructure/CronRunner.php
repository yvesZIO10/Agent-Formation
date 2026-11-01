<?php

declare(strict_types=1);

namespace Cron\Infrastructure;

use Cron\Domain\Events\CronEvent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Lance les tâches planifiées une par une. Une tâche qui échoue est journalisée
 * et les suivantes tournent quand même : avant, la première exception arrêtait
 * tout le passage, dont la libération des crédits réservés (audit C2-36).
 *
 * Après un échec, les écritures à moitié faites de la tâche sont oubliées
 * (sinon la tâche suivante les enregistrait). Si l'erreur a fermé la connexion
 * à la base, les tâches restantes attendent le passage suivant, une minute plus
 * tard, au lieu d'échouer toutes à leur tour (relecture du 15/10).
 */
final class CronRunner
{
    public function __construct(
        private ListenerProviderInterface $listeners,
        private ?LoggerInterface $logger = null,
        private ?EntityManagerInterface $em = null,
    ) {
    }

    /** @return list<string> Les tâches en échec, vide si tout a tourné. */
    public function run(CronEvent $event): array
    {
        $failed = [];

        foreach ($this->listeners->getListenersForEvent($event) as $listener) {
            if ($this->em !== null && !$this->em->isOpen()) {
                $failed[] = $name = self::nameOf($listener);
                $this->logger?->critical('Scheduled task deferred to the next run: the database connection was closed by an earlier failure.', [
                    'event' => 'cron_listener_deferred',
                    'listener' => $name,
                ]);
                continue;
            }

            try {
                $listener($event);
            } catch (Throwable $error) {
                $failed[] = $name = self::nameOf($listener);
                $this->logger?->critical('Scheduled task failed, the next tasks still run.', [
                    'event' => 'cron_listener_failed',
                    'listener' => $name,
                    'exception' => $error,
                ]);
                if ($this->em?->isOpen()) {
                    $this->em->clear();
                }
            }
        }

        return $failed;
    }

    private static function nameOf(callable $listener): string
    {
        if (is_array($listener)) {
            return (is_object($listener[0]) ? $listener[0]::class : $listener[0]) . '::' . $listener[1];
        }

        if (is_object($listener) && !$listener instanceof \Closure) {
            return get_class($listener);
        }

        return is_string($listener) ? $listener : get_debug_type($listener);
    }
}
