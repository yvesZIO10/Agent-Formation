<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Api\Missions;
use AgentWork\Application\MissionAccess;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Easy\Router\Attributes\Route;
use Easy\Http\Message\RequestMethod;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Http\Message\CallbackStream;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
#[Route('/missions/[uuid:missionId]/events', RequestMethod::GET)]
final class MissionEventsRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private MissionStore $store, private MissionAccess $access) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class); $user = $request->getAttribute(UserEntity::class);
        $mission = $this->store->get($request->getAttribute('missionId'), (string) $workspace->getId());
        $this->access->assert($mission, $workspace, $user);
        $after = max(0, (int) ($request->getHeaderLine('Last-Event-ID') ?: ($request->getQueryParams()['after'] ?? 0)));
        $stream = new CallbackStream(function () use ($mission, $workspace, $user, $after) {
            $until = time() + 15;
            do {
                try { $this->access->assert($this->store->get($mission['id']), $workspace, $user); } catch (\Throwable) { break; }
                foreach ($this->store->events($mission['id'], $after) as $event) {
                    $after = (int) $event['sequence'];
                    echo 'id: ' . $after . "\nevent: mission\ndata: " . MissionStore::json(['type' => $event['type'], 'payload' => $event['payload']]) . "\n\n";
                }
                echo ": heartbeat\n\n"; if (ob_get_level() > 0) { @ob_flush(); } flush();
                if (connection_aborted()) { break; } usleep(500000);
            } while (time() < $until);
        });
        return (new \Laminas\Diactoros\Response())->withHeader('Content-Type', 'text/event-stream')->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Accel-Buffering', 'no')->withBody($stream);
    }
}
