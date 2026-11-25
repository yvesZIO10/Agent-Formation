<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Work that runs once the response is sent: PHP-FPM hands the answer to the
 * browser, then the same process goes on. The turn of Claude lives here, so
 * a tab that closes stops nothing: nobody is listening, nobody needs to.
 *
 * ponytail: one FPM worker per running turn (pm.max_children in the
 * Dockerfile). A queue and workers when many creators talk at once.
 */
class AfterResponse
{
    /** @var list<Closure():void> */
    private array $work = [];

    public function __construct(private LoggerInterface $logger)
    {
    }

    /** @param Closure():void $work */
    public function later(Closure $work): void
    {
        $this->work[] = $work;
    }

    /** Called by public/index.php after emit, and by the tests. */
    public function run(): void
    {
        if ($this->work === []) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        ignore_user_abort(true);
        set_time_limit(1200);
        while (($work = array_shift($this->work)) !== null) {
            try {
                $work();
            } catch (Throwable $e) {
                $this->logger->error('Work after the response failed', ['exception' => $e]);
            }
        }
    }
}
