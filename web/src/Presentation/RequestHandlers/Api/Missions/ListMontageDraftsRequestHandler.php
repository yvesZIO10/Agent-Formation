<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionMedia;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The edits to finish (t30), for the Library's « Montages » tab: those never rendered, and those a person left
 * unrendered changes on. An edit whose latest version is rendered and has nothing pending is not one.
 */
#[Route('/missions/montage-drafts', RequestMethod::GET)]
final class ListMontageDraftsRequestHandler extends Api implements RequestHandlerInterface
{
    private const LIMIT = 30;

    public function __construct(private MissionStore $store, private MissionAccess $access, private MissionMedia $media, private EntityManagerInterface $em)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $user = $request->getAttribute(UserEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
            return new JsonResponse(['code' => 'authentication_required'], \Easy\Http\Message\StatusCode::UNAUTHORIZED);
        }
        $ws = (string) $workspace->getId();

        // The newest version of each edit (one per mission and name).
        $latest = [];
        foreach ($this->store->all('timeline', $ws) as $row) {
            $key = $row['parent_id'] . '|' . ($row['payload']['name'] ?? '');
            if (!isset($latest[$key]) || (int) ($row['payload']['revision'] ?? 0) > (int) ($latest[$key]['payload']['revision'] ?? 0)) { $latest[$key] = $row; }
        }
        $drafts = [];
        foreach ($this->store->all(MissionMedia::DRAFT, $ws) as $draft) {
            $drafts[$draft['parent_id'] . '|' . ($draft['payload']['name'] ?? '')] = $draft;
        }

        $found = [];
        $allowed = [];
        foreach ($latest as $key => $version) {
            $draft = $drafts[$key] ?? null;
            // A draft belongs to the version it started from: a newer one makes it obsolete.
            if ($draft !== null && ($draft['payload']['base_id'] ?? null) !== $version['id']) { $draft = null; }
            $new = ($version['payload']['take_id'] ?? null) === null;
            if ($draft === null && !$new) { continue; }

            $missionId = (string) $version['parent_id'];
            if (!array_key_exists($missionId, $allowed)) { $allowed[$missionId] = $this->mayEdit($missionId, $ws, $workspace, $user); }
            if ($allowed[$missionId] === null) { continue; }

            $timeline = $draft['payload']['timeline'] ?? $version['payload']['timeline'] ?? [];
            $found[] = [
                'mission_id' => $missionId,
                'timeline_id' => $version['id'],
                'name' => (string) ($version['payload']['name'] ?? ''),
                'kind' => $new ? 'new' : 'edits',
                'saved_at' => (int) ($draft['payload']['saved_at'] ?? $version['created_at']),
                'clips' => count($timeline['clips'] ?? []),
                'cover' => $this->cover($timeline),
                // What « Delete » would do here: '' when the person may not (an Agent's prepared montage).
                'discard' => MissionMedia::discardable($allowed[$missionId], $version),
            ];
        }
        usort($found, fn (array $a, array $b): int => $b['saved_at'] <=> $a['saved_at']);

        return new JsonResponse(['object' => 'montage_drafts', 'data' => array_slice($found, 0, self::LIMIT)], headers: ['Cache-Control' => 'private, no-store']);
    }

    /** The work when it is the person's to change and is not being deleted; null otherwise. */
    private function mayEdit(string $missionId, string $ws, WorkspaceEntity $workspace, UserEntity $user): ?array
    {
        try {
            $mission = $this->store->get($missionId, $ws);
            if (!empty($mission['payload']['delete_requested']) || $mission['status'] === 'deleted') { return null; }
            $this->access->assert($mission, $workspace, $user);

            return $this->access->canWrite($mission, $workspace, $user) ? $mission : null;
        } catch (MissionException) {
            return null;
        }
    }

    /** The first shot's picture, when it has one the library can show. */
    private function cover(array $timeline): ?string
    {
        $take = $timeline['clips'][0]['take'] ?? null;
        if (!is_string($take) || $take === '') { return null; }
        try { $item = $this->em->find(AbstractLibraryItemEntity::class, $take); } catch (\Throwable) { return null; }
        $file = match (true) {
            $item instanceof VideoEntity => $item->getCoverImage(),
            $item instanceof ImageEntity => $item->getOutputFile(),
            default => null,
        };
        $url = $file?->getUrl()->value;

        return is_string($url) && $url !== '' ? $url : null;
    }
}
