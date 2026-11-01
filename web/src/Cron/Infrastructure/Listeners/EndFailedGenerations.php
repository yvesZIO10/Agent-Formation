<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Ai\Application\Commands\ListLibraryItemsCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer as FalQueue;
use Ai\Infrastructure\Services\Luma\QueueItemSynchronizer as LumaQueue;
use Billing\Domain\ValueObjects\CreditCount;
use Cron\Domain\Events\CronEvent;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Traversable;

class EndFailedGenerations
{
    /**
     * Au-delà, une génération encore « en cours » chez son fournisseur est
     * abandonnée comme avant.
     * ponytail: 24 h fixes ; à régler si un fournisseur garde ses tâches plus longtemps.
     */
    private const PROVIDER_CEILING = 86400;

    public function __construct(
        private Dispatcher $dispatcher,
        private ?FalQueue $fal = null,
        private ?LumaQueue $luma = null,
    ) {}

    /**
     * @throws NoHandlerFoundException
     */
    public function __invoke(CronEvent $event)
    {
        $cmd = new ListLibraryItemsCommand();
        $cmd->setState(State::DRAFT, State::QUEUED, State::PROCESSING);

        // Temporary items get stuck too, and the purge only takes finished
        // ones: left in flight they would keep their reserved credit forever.
        $cmd->excludeTemporary = false;

        // Only end failed generations that are older than 1 hour
        $cmd->createdBefore(date('Y-m-d H:i:s', time() - 3600));
        $cmd->setLimit(20);
        // Les générations encore en cours chez leur fournisseur restent dans cette
        // liste : chaque passage les touche, elles repassent derrière les autres.
        $cmd->setOrderBy('updated_at', 'asc');

        /** @var Traversable<AbstractLibraryItemEntity> */
        $items = $this->dispatcher->dispatch($cmd);

        foreach ($items as $item) {
            // Une génération qui attend chez son fournisseur n'a pas échoué. 22/09 :
            // une vidéo d'une heure et plus, faite et facturée par fal, était
            // déclarée en échec et sa réservation rendue, sans qu'on le lui demande.
            $queue = match (true) {
                $item->hasMeta('falai_id') => $this->fal,
                $item->hasMeta('luma_id') => $this->luma,
                default => null,
            };
            if ($queue !== null) {
                $item = $queue->sync($item);
                // Le fournisseur a tranché : le résultat et sa facture sont déjà appliqués.
                if ($item->getState() === State::FAILED || $item->getState()->isSuccess()) {
                    continue;
                }
                if ($item->getCreatedAt()->getTimestamp() > time() - self::PROVIDER_CEILING) {
                    $item->addMeta('provider_checked_at', time());
                    continue;
                }
            }

            $item->setState(State::FAILED);

            $reserved = new CreditCount(
                (float) ($item->getMeta('reserved_credit') ?: 0)
            );
            $item->getWorkspace()->unallocate($reserved);
        }
    }
}
