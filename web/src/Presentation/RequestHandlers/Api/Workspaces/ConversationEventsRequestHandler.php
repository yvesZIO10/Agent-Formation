<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationWorks;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The events of a thread as server-sent events, from `Last-Event-ID` (or
 * `?after`) on: what was missed first, then what comes, for `wait` seconds
 * at most. The browser reconnects by itself and reads on from the last id,
 * as the missions of Avatawork did. Closing it changes nothing to the turn.
 *
 * `idle` ends it: the agent has nothing left to do in the thread, and all it wrote up to `after` was sent. It is not an
 * event of the thread. A `finish` does not say as much: what the creator wrote meanwhile may be next.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/events', method: RequestMethod::GET)]
class ConversationEventsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    /** Kept short so PHP-FPM workers are released rapidly under concurrent streams. */
    private const MAX_WAIT = 12;
    private const POLL_MICROSECONDS = 350_000;
    private const PING_SECONDS = 8;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationEvents $events,
        private ConversationWorks $works,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $conversation = $this->conversation($this->em, $request, $this->workspace($this->ac, $request));
        $query = $request->getQueryParams();
        $after = max(0, (int) ($request->getHeaderLine('Last-Event-ID') ?: ($query['after'] ?? 0)));
        $wait = min(self::MAX_WAIT, max(0, (int) ($query['wait'] ?? self::MAX_WAIT)));

        $response = (new Response())
            ->withHeader('Content-Type', 'text/event-stream; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Accel-Buffering', 'no');

        if ($wait === 0) {
            // What was missed, at once: for a page that only catches up, and for the tests.
            $frames = '';
            foreach ($this->events->after($conversation, $after) as $event) {
                $frames .= self::frame($event);
            }
            $response->getBody()->write($frames);

            return $response;
        }

        // The session is written and released: a long read must not lock the other requests of this person.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $response->withBody(new CallbackStream(fn() => $this->stream($conversation, $after, $wait)));
    }

    private function stream(ConversationEntity $conversation, int $after, int $wait): string
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        foreach ($this->frames($conversation, $after, $wait) as $frames) {
            echo $frames;
            flush();
            if (connection_aborted()) {
                break;
            }
        }

        return '';
    }

    /** @return iterable<string> */
    public function frames(ConversationEntity $conversation, int $after, int $wait): iterable
    {
        $end = microtime(true) + $wait;
        $ping = microtime(true) + self::PING_SECONDS;
        // Looked at first: the agent may have ended while the page was away.
        $look = true;
        yield "retry: 1000\n\n";
        while (microtime(true) < $end) {
            // The work, then its events: found over, all it wrote is there to read.
            $over = $look && !$this->works->isActive($conversation);
            $events = $this->events->after($conversation, $after);
            if ($events !== []) {
                yield implode('', array_map(self::frame(...), $events));
                [$after, $look] = [end($events)['seq'], in_array(end($events)['type'], ['finish', 'agent-progress', 'tool-result'], true)];
                $ping = microtime(true) + self::PING_SECONDS;
                continue;
            }
            if ($over) {
                yield "event: idle\ndata: {\"after\":{$after}}\n\n";

                return;
            }
            $look = microtime(true) >= $ping;
            if ($look) {
                yield ": ping\n\n";
                $ping = microtime(true) + self::PING_SECONDS;
            }
            usleep(self::POLL_MICROSECONDS);
        }
    }

    /** @param array{seq:int,type:string,data:array<string,mixed>} $event */
    private static function frame(array $event): string
    {
        // One line of JSON: U+2028 and U+2029 are escaped by json_encode without JSON_UNESCAPED_LINE_TERMINATORS.
        return 'id: ' . $event['seq'] . "\n"
            . 'event: ' . $event['type'] . "\n"
            . 'data: ' . json_encode($event['data'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n\n";
    }
}
