<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Cron\Domain\Events\CronEvent;
use Learning\Application\WebinarBroadcastService;
use Learning\Application\WebinarDeckService;

/** The live sessions show the last published version of their presentation, and say it with the voice they had. */
class FollowPresentations
{
    public function __construct(private WebinarDeckService $decks, private WebinarBroadcastService $broadcast)
    {
    }

    public function __invoke(CronEvent $event): void
    {
        foreach ($this->decks->followPublications() as $session) {
            $this->broadcast->renderSlideAudio($session['workspace'], $session['webinar_id']);
        }
    }
}
