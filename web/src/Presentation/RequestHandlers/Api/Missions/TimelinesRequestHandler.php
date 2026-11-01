<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionMedia;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The edit of an Agent's film, for the person to retouch (t16 lot 2, 28/09): read a
 * version of the timeline with the takes it may use, and render a new version.
 * Same access as the work itself; rendering is free, like the Agent's own.
 */
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]', RequestMethod::DELETE)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/render', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/regenerate', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/subtitles', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/export', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/preview', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/lut', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/upscale', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/generate', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/takes/[uuid:takeId]', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/takes/[uuid:takeId]/file', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/import', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/timelines/[uuid:timelineId]/draft', RequestMethod::POST)]
final class TimelinesRequestHandler extends Api implements RequestHandlerInterface
{
    private const VARIANTS = ['16:9' => [1920, 1080], '9:16' => [1080, 1920], '1:1' => [1080, 1080], '4:5' => [1080, 1350]];

    public function __construct(private MissionStore $store, private MissionAccess $access, private MissionMedia $media, private EntityManagerInterface $em,
        private ?\Ai\Infrastructure\Services\Editing\TimelineExport $export = null, private ?\File\Infrastructure\FileService $files = null,
        private ?\AgentWork\Application\MissionArtifacts $artifacts = null,
        #[\Easy\Container\Attributes\Inject('config.dirs.cache')] private string $cacheDir = '',
        private ?\Psr\Log\LoggerInterface $logger = null,
        private ?SafeFileRemover $removal = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class);
            $user = $request->getAttribute(UserEntity::class);
            if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) { throw new MissionException('authentication_required', 401); }
            $ws = (string) $workspace->getId();
            $mission = $this->store->get((string) $request->getAttribute('missionId'), $ws);
            $this->access->assert($mission, $workspace, $user);
            // Reading the edit asks to read the work; changing it or spending on it, to be allowed to change it (t24).
            $writable = $this->access->canWrite($mission, $workspace, $user);
            if ($request->getMethod() !== 'GET' && !$writable) {
                throw new MissionException('mission_write_forbidden', 403, __('You can watch this edit but not change it: ask the owner of the work to share it with you as an editor.'));
            }
            $row = $this->store->get((string) $request->getAttribute('timelineId'), $ws);
            if ($row['kind'] !== 'timeline' || ($row['parent_id'] ?? null) !== $mission['id']) { throw new MissionException('timeline_not_found', 404); }

            if ($request->getMethod() === 'DELETE') {
                // Thrown away from the list of drafts (t30): the unrendered changes, or a montage never rendered.
                return new JsonResponse($this->media->discard($mission, $row));
            }
            if (str_ends_with($request->getUri()->getPath(), '/export')) {
                return $this->exported($mission, $row);
            }
            if ($request->getAttribute('takeId') && str_ends_with($request->getUri()->getPath(), '/file')) {
                // A brand's typeface or logo from private storage (t24), for the editor's pickers and stage. Sandboxed:
                // opened on its own, a file of the person's is never a page of the app.
                $taken = $this->media->takeFile($mission, (string) $request->getAttribute('takeId'));
                $stream = new \Laminas\Diactoros\Stream('php://temp', 'w+');
                $stream->write($taken['bytes']);
                $stream->rewind();
                return new \Presentation\Response\Response($stream, StatusCode::OK, ['Content-Type' => $taken['type'], 'Content-Length' => (string) strlen($taken['bytes']),
                    'Cache-Control' => 'private, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
            }
            if ($request->getAttribute('takeId')) {
                // A take as the editor draws it (t24): length, a strip of frames, a waveform. Kept: a take never changes.
                return new JsonResponse($this->media->takePreview($mission, (string) $request->getAttribute('takeId'), $this->cacheDir ?: sys_get_temp_dir()),
                    headers: ['Cache-Control' => 'private, max-age=31536000, immutable']);
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/draft')) {
                // The edit as it stands, kept apart from its versions (t30): « Save the draft » and the automatic save.
                $body = (array) $request->getParsedBody();
                return new JsonResponse($this->media->saveDraft($mission, $row, json_decode((string) json_encode($body['timeline'] ?? null), true), (string) $user->getId()));
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/generate')) {
                // A new take with the Studio's engine (t24): its cost first, then, confirmed, paid by the workspace.
                $body = json_decode((string) json_encode($request->getParsedBody()), true) ?: [];
                $launch = ($body['launch'] ?? false) === true;
                return new JsonResponse($this->media->generation($mission, $body, $launch), $launch ? StatusCode::CREATED : StatusCode::OK);
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/preview')) {
                // A quick low-definition look (t16): rendered on the spot, sent back, never saved.
                $body = (array) $request->getParsedBody();
                $stream = new \Laminas\Diactoros\Stream('php://temp', 'w+');
                $stream->write($this->media->preview($mission, json_decode((string) json_encode($body['timeline'] ?? null), true)));
                $stream->rewind();
                return new \Presentation\Response\Response($stream, StatusCode::OK, ['Content-Type' => 'video/mp4', 'Content-Length' => (string) $stream->getSize(), 'Cache-Control' => 'no-store']);
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/upscale')) {
                // The version's film in 4K (t18): its cost first, then, confirmed, paid by the workspace.
                $launch = (((array) $request->getParsedBody())['launch'] ?? false) === true;
                return new JsonResponse($this->media->upscaleFilm($mission, $row, $launch), $launch ? StatusCode::CREATED : StatusCode::OK);
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/lut')) {
                // A LUT brought by the person (t16 lot 3), kept with the work; the editor puts it in the timeline.
                $upload = $request->getUploadedFiles()['file'] ?? null;
                if (!$upload instanceof \Psr\Http\Message\UploadedFileInterface || $upload->getError() !== UPLOAD_ERR_OK || !$this->artifacts) { throw new MissionException('timeline_lut_invalid', 422, 'Choisissez un fichier .cube.'); }
                $document = $this->artifacts->lut($mission, (string) $upload->getClientFilename(), (string) $upload->getStream());
                return new JsonResponse(['id' => (string) $document->getId(), 'kind' => 'lut', 'title' => $document->getTitle()?->value], StatusCode::CREATED);
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/subtitles')) {
                // Subtitles from the edit's voices (t16 lot 3): transcribed, paid by the workspace, returned to the editor.
                $body = (array) $request->getParsedBody();
                return new JsonResponse($this->media->subtitles($mission, json_decode((string) json_encode($body['timeline'] ?? null), true), (string) ($body['mode'] ?? 'lines')));
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/import')) {
                // A sound recorded or chosen, a typeface or a picture the person brings to the edit (t24).
                $upload = $request->getUploadedFiles()['file'] ?? null;
                if (!$upload instanceof \Psr\Http\Message\UploadedFileInterface) { throw new MissionException('timeline_import_invalid', 422, 'Choisissez un fichier.'); }
                $body = (array) $request->getParsedBody();
                $voice = in_array($body['voice'] ?? null, [true, '1', 'true'], true);
                [$item, $kind] = $this->media->import($mission, $upload, (string) ($body['kind'] ?? 'audio'), $voice);
                $file = method_exists($item, 'getOutputFile') ? $item->getOutputFile() : null;
                $file ??= iterator_to_array($item->getFiles(), false)[0] ?? null;
                return new JsonResponse(['id' => (string) $item->getId(), 'kind' => $kind, 'title' => $item->getTitle()?->value,
                    'url' => $file?->getUrl()->value ?: '/api/missions/' . $mission['id'] . '/timelines/' . $row['id'] . '/takes/' . $item->getId() . '/file']
                    + ($voice && $kind === 'audio' ? ['voice' => true] : []), StatusCode::CREATED);
            }
            if ($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/regenerate')) {
                // A shot made again (t16 lot 3): its cost first, then, confirmed, paid by the workspace.
                $body = (array) $request->getParsedBody();
                $seconds = isset($body['seconds']) && is_numeric($body['seconds']) ? max(0.5, min(30.0, (float) $body['seconds'])) : null;
                return new JsonResponse($this->media->regeneration($mission, (string) ($body['take_id'] ?? ''), isset($body['prompt']) ? mb_substr((string) $body['prompt'], 0, 4000) : null,
                    $seconds, ($body['launch'] ?? false) === true, ($body['detour'] ?? false) === true), ($body['launch'] ?? false) === true ? StatusCode::CREATED : StatusCode::OK);
            }
            if ($request->getMethod() === 'POST') {
                $body = (array) $request->getParsedBody();
                $timeline = json_decode((string) json_encode($body['timeline'] ?? null), true);
                $name = $row['payload']['name'];
                // A format variant (t16 lot 3) is its own edit, « nom-9x16 », with its own versions.
                $variant = (string) ($body['variant'] ?? '');
                if (isset(self::VARIANTS[$variant]) && is_array($timeline)) {
                    if (!is_array($timeline['format'] ?? null)) { $timeline['format'] = []; }
                    $portrait = ($timeline['format']['height'] ?? 1080) > ($timeline['format']['width'] ?? 1920);
                    [$timeline['format']['width'], $timeline['format']['height']] = self::VARIANTS[$variant];
                    // Another format: a shot whose framing was not set follows its subject (t18); when the film turns
                    // from vertical to horizontal or back, it stays whole on a blurred copy of itself (t09 idea).
                    $turns = $portrait !== ($timeline['format']['height'] > $timeline['format']['width']);
                    foreach ($timeline['clips'] ?? [] as $n => $clip) {
                        if (!is_array($clip) || ($clip['focus'] ?? null) !== null || ($clip['fit'] ?? null) !== null) { continue; }
                        if ($turns) { $timeline['clips'][$n]['fit'] = 'blur'; } else { $timeline['clips'][$n]['focus'] = 'auto'; }
                    }
                    $name = preg_replace('/-(16x9|9x16|1x1|4x5)$/', '', $name) . '-' . str_replace(':', 'x', $variant);
                } elseif (isset($body['base_revision']) && ($body['force'] ?? false) !== true
                    && ($newer = $this->media->newerThan($mission, $name, (int) $body['base_revision'])) !== null) {
                    // Someone rendered this edit while the person retouched it (t24): the Agent, or another tab.
                    // Said before a render, so their version is not replaced unseen.
                    return new JsonResponse(['code' => 'timeline_moved', 'message' => 'Une version plus récente de ce montage existe.', 'id' => $newer['id'],
                        'revision' => $newer['payload']['revision'], 'author' => $newer['payload']['author'] ?? 'agent'], StatusCode::CONFLICT);
                }
                $result = json_decode($this->media->execute($mission, MissionMedia::RENDER, ['name' => $name, 'timeline' => $timeline], MissionMedia::PERSON_EDIT)['output'], true);
                return new JsonResponse(['id' => $result['version_id'] ?? ($this->versions($mission, $name)[0]['id'] ?? null), 'revision' => $result['revision'] ?? null], StatusCode::CREATED);
            }

            $versions = $this->versions($mission, $row['payload']['name']);
            $takes = [];
            $records = iterator_to_array($this->store->all('regeneration', $ws, $mission['id']), false);
            $rows = array_column($records, 'payload');
            // When each new take was asked for: one made after the version shown goes back in place on load.
            $madeAt = array_combine(array_column($rows, 'take_id'), array_column($records, 'created_at')) ?: [];
            $regenerated = array_column($rows, 'take_id');
            // Which shot a new take was made for, so the editor can put it in place after a reload (t24).
            $replaces = array_filter(array_column($rows, 'replaces', 'take_id'));
            // What the person gave the work (t24): a brand's typeface, a logo, a picture -- while they may still read it.
            $sources = array_values(array_filter(array_map(fn ($source) => ($source['type'] ?? '') === 'library_item' ? (string) ($source['id'] ?? '') : '', $mission['payload']['sources'] ?? [])));
            $used = \Ai\Application\Editing\Timeline::takes($row['payload']['timeline']);
            // What the person brought in the editor (t24): a voice recorded, a sound, a typeface, a logo.
            $imports = array_column(iterator_to_array($this->store->all('timeline_import', $ws, $mission['id']), false), 'payload');
            $imported = array_column($imports, 'take_id');
            $recorded = array_column(array_filter($imports, fn ($import) => ($import['voice'] ?? false) === true), 'take_id');
            foreach ([...$used, ...array_column($this->media->creations($mission), 'library_item_id'), ...$regenerated, ...$imported, ...$sources] as $id) {
                if (!is_string($id) || $id === '' || isset($takes[$id])) { continue; }
                if (!in_array($id, $used, true) && in_array($id, $sources, true) && $this->media->sourceKind($mission, $id) === null) { continue; }
                $item = $this->em->find(AbstractLibraryItemEntity::class, $id);
                // A take being made is asked where it stands (t24): without webhooks it would wait for the hourly cron.
                if ($item && in_array($id, $regenerated, true)) { $item = $this->media->refreshTake($item); }
                $file = $item && method_exists($item, 'getOutputFile') ? $item->getOutputFile() : null;
                // A shot being made again shows while it renders, then as a take like the others.
                if ($item && in_array($id, $regenerated, true) && !$item->getState()->isSuccess()) {
                    $takes[$id] = ['id' => $id, 'kind' => $item instanceof ImageEntity ? 'image' : 'video', 'title' => $item->getTitle()?->value, 'url' => null,
                        'replaces' => $replaces[$id] ?? null, 'detour' => (bool) (array_values(array_filter($rows, fn ($r) => ($r['take_id'] ?? null) === $id))[0]['detour'] ?? false),
                        'status' => $item->getState() === \Ai\Domain\ValueObjects\State::FAILED ? 'failed' : 'pending'];
                    continue;
                }
                if ($item instanceof \Ai\Domain\Entities\DocumentEntity && $item->getMeta('timeline_lut')) {
                    $takes[$id] = ['id' => $id, 'kind' => 'lut', 'title' => $item->getTitle()?->value, 'url' => null];
                    continue;
                }
                // A file the person gave is kept as a document, with no output file of its own.
                $file ??= $item ? (iterator_to_array($item->getFiles(), false)[0] ?? null) : null;
                $kind = $item && $file ? MissionMedia::editKind($item, $file) : null;
                if ($kind === null) { continue; }
                $takes[$id] = ['id' => $id, 'kind' => $kind, 'title' => $item->getTitle()?->value,
                    // Private storage has no public address: the app serves the file itself.
                    'url' => $file->getUrl()->value ?: '/api/missions/' . $mission['id'] . '/timelines/' . $row['id'] . '/takes/' . $id . '/file']
                    // A voice-over, or a voice recorded in the editor: heard over the music, written into subtitles (t24).
                    + ($item instanceof \Ai\Domain\Entities\SpeechEntity || in_array($id, $recorded, true) ? ['voice' => true] : [])
                    + (isset($replaces[$id]) ? ['replaces' => $replaces[$id], 'made_at' => (int) ($madeAt[$id] ?? 0)] : []);
            }
            // What was left unrendered on this very version (t30): a newer version makes it obsolete. Writers only.
            $draft = $writable ? $this->media->draftOf($mission, $row['payload']['name']) : null;
            $draft = $draft !== null && ($draft['payload']['base_id'] ?? null) === $row['id'] ? ['timeline' => $draft['payload']['timeline'], 'saved_at' => (int) $draft['payload']['saved_at']] : null;
            // A montage started without a render (t27) has no film yet.
            $film = ($row['payload']['take_id'] ?? null) ? $this->em->find(AbstractLibraryItemEntity::class, (string) $row['payload']['take_id']) : null;

            return new JsonResponse(['id' => $row['id'], 'mission_id' => $mission['id'],
                // Made without an Agent (a page's film, « Monter en vidéo », t27): no work to go back to.
                'standalone' => !empty($mission['payload']['montage']) || !empty($mission['payload']['page_film']), 'name' => $row['payload']['name'], 'revision' => $row['payload']['revision'], 'created_at' => $row['created_at'],
                'duration' => $row['payload']['duration'], 'loudness' => $row['payload']['loudness'] ?? null, 'timeline' => $row['payload']['timeline'], 'draft' => $draft,
                'film' => $film && $film->getOutputFile() ? ['id' => (string) $film->getId(), 'url' => $film->getOutputFile()->getUrl()->value, 'light_url' => $film->getMeta('light_url')] : null,
                'upscale' => $this->media->upscaleState($mission, $row),
                // This server's pace, for the time a render is announced to take (t24).
                'render_rate' => $this->media->renderRate(),
                // What this person may do here (t24): change the edit, and with which of the workspace's Studios.
                'can' => ['edit' => $writable] + $this->media->studios($mission),
                'versions' => array_map(fn ($v) => ['id' => $v['id'], 'revision' => $v['payload']['revision'], 'duration' => $v['payload']['duration'], 'created_at' => $v['created_at']], $versions),
                'takes' => array_values($takes)], headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason, 'message' => $error->message()], StatusCode::from($error->httpStatus));
        }
    }

    /**
     * The edit for an editor (t16 lot 5): prepared shots, transitions and graphics layer, the original
     * takes, OTIO and MLT projects, SRT, the look as a LUT and the rendered film, zipped in a temporary
     * folder and sent as a stream (a film's takes weigh tens of MB).
     */
    private function exported(array $mission, array $row): ResponseInterface
    {
        if (!$this->export || !$this->files) { throw new MissionException('timeline_export_unavailable', 503); }
        // Each shot, transition and the graphics layer are rendered on the spot: about 20 s for a 8 s film.
        @set_time_limit(300);
        $removal = $this->removal ??= new SafeFileRemover();
        $dir = $removal->temporaryDirectory() . DIRECTORY_SEPARATOR . 'timeline-export-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $clean = function () use ($removal, $dir): void { $removal->removeDirectory($dir, FileRemovalPurpose::TEMPORARY); };
        try {
            $timeline = \Ai\Application\Editing\Timeline::normalize($row['payload']['timeline']);
            $media = $this->media->timelineMedia($mission, $timeline, $dir);
            $film = null;
            $take = ($row['payload']['take_id'] ?? null) ? $this->em->find(AbstractLibraryItemEntity::class, (string) $row['payload']['take_id']) : null;
            if ($take && $take->getOutputFile()) { $film = $dir . DIRECTORY_SEPARATOR . 'film.mp4'; file_put_contents($film, $this->files->getFileContents($take->getOutputFile())); }
            $name = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $row['payload']['name']), '-') . '-v' . $row['payload']['revision'];
            $zip = $this->export->archive($timeline, $media, $dir, $name, $film);
        } catch (\Throwable $error) {
            $clean();
            if ($error instanceof MissionException) { throw $error; }
            // The cause (a file path, an ffmpeg line) goes to the log, never to the screen.
            $this->logger?->error('Timeline export failed', ['mission' => $mission['id'], 'error' => $error->getMessage()]);
            throw new MissionException('timeline_export_failed', 422, __('The export could not be made. Try again in a moment.'));
        }
        // ponytail: the temporary folder goes once the answer is sent; a server killed mid-send leaves it to the OS.
        register_shutdown_function($clean);
        return new \Presentation\Response\Response(new \Laminas\Diactoros\Stream($zip, 'r'), StatusCode::OK, [
            'Content-Type' => 'application/zip', 'Content-Length' => (string) filesize($zip),
            'Content-Disposition' => 'attachment; filename="' . $name . '.zip"', 'Cache-Control' => 'no-store']);
    }

    /** @return list<array> newest first */
    private function versions(array $mission, string $name): array
    {
        $rows = array_values(array_filter(iterator_to_array($this->store->all('timeline', $mission['workspace_id'], $mission['id']), false),
            fn ($row) => ($row['payload']['name'] ?? '') === $name));
        usort($rows, fn ($a, $b) => ($b['payload']['revision'] ?? 0) <=> ($a['payload']['revision'] ?? 0));
        return $rows;
    }
}
