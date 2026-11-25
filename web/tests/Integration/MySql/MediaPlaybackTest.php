<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * The player of a video: playlists whose segments are signed for a few
 * minutes, the key of the segments for the company's creators only, the
 * chapters and subtitles of the filmed steps. A learner or another company
 * finds nothing.
 */
final class MediaPlaybackTest extends AgentTestCase
{
    private string $asset;
    private string $requestId;
    private string $key;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $worker = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')));
        $agent = $this->paired()['token'];
        $this->requestId = $this->trainingRequest();
        $requests = "/api/workspaces/{$this->c->id()}/training-requests";
        $exploration = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $this->requestId]))['id'];
        $this->agent('PUT', "/api/agent/runs/$exploration/scenario", $agent, ['scenario' => ['etapes' => [
            ['action' => 'left_click', 'cible' => 'Nouvelle facture'],
            ['action' => 'type', 'cible' => 'Client', 'valeur' => 'Diallo'],
        ]]]);
        $this->agent('PATCH', "/api/agent/runs/$exploration", $agent, ['status' => 'succeeded']);
        $this->request('PATCH', "$requests/{$this->requestId}", $this->c->creator, ['decision' => 'validated']);
        $this->request('PATCH', "$requests/{$this->requestId}", $this->c->creator, ['decision' => 'recording']);
        $recording = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $this->requestId]))['id'];
        $video = 'source';
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recording/video", $agent, [
            'size' => strlen($video), 'sha256' => hash('sha256', $video), 'duration_ms' => 9000,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 4000], ['step' => 2, 'start_ms' => 4000, 'end_ms' => 9000]],
        ]));
        $http = new Client();
        $http->put($upload['parts'][0]['url'], ['body' => $video]);
        $this->agent('POST', "/api/agent/runs/$recording/video/complete", $agent);
        $this->asset = $upload['asset_id'];

        // The worker makes the video.
        $headers = ['Authorization' => "Bearer $worker"];
        $this->request('POST', '/api/media-worker/jobs/next', null, '{}', $headers);
        $urls = $this->json($this->request('POST', "/api/media-worker/jobs/{$this->asset}/uploads", null, ['files' => ['720p.m3u8', '720p_0000.ts', 'poster.jpg']], $headers))['urls'];
        $http->put($urls['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:4\n#EXT-X-KEY:METHOD=AES-128,URI=\"key\",IV=0x00112233445566778899aabbccddeeff\n#EXTINF:4.0,\n720p_0000.ts\n#EXTINF:4.0,\nhttp://ailleurs.example/vol.ts\n#EXT-X-ENDLIST\n"]);
        $http->put($urls['720p_0000.ts'], ['body' => 'segment chiffré']);
        $http->put($urls['poster.jpg'], ['body' => 'jpeg']);
        $this->key = random_bytes(16);
        $done = $this->request('POST', "/api/media-worker/jobs/{$this->asset}/complete", null, [
            'duration_ms' => 9000, 'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 800_000]],
            'poster' => 'poster.jpg', 'thumbnails' => [], 'key' => base64_encode($this->key),
        ], $headers);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        $this->base = "/api/workspaces/{$this->c->id()}/media/{$this->asset}";
    }

    public function testThePlayerReadsChaptersPlaylistsKeyAndSubtitles(): void
    {
        $view = $this->json($this->request('GET', $this->base, $this->c->creator))['data'];
        self::assertSame(['ready', 9000, "{$this->base}/hls/master"], [$view['status'], $view['duration_ms'], $view['master_url']]);
        self::assertSame(['Étape 1 · Clic sur « Nouvelle facture »', 'Étape 2 · Saisir « Diallo » dans « Client »'], array_column($view['chapters'], 'title'));
        self::assertStringContainsString('X-Amz-Signature', (string) $view['poster_url']);
        self::assertSame('jpeg', (string) (new Client())->get($view['poster_url'])->getBody());

        $master = $this->get('/hls/master');
        self::assertSame("#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-STREAM-INF:BANDWIDTH=800000,RESOLUTION=1280x720\n720p\n", (string) $master->getBody());
        self::assertSame('no-store, private', $master->getHeaderLine('Cache-Control'));

        $playlist = (string) $this->get('/hls/720p')->getBody();
        self::assertStringContainsString("URI=\"{$this->base}/key\"", $playlist, 'the key comes from the platform');
        self::assertStringNotContainsString("\n720p_0000.ts\n", $playlist);
        self::assertStringNotContainsString('ailleurs.example', $playlist, 'nothing in a playlist points elsewhere');
        preg_match('/^(http\S+720p_0000\.ts\S*)$/m', $playlist, $segment);
        self::assertStringContainsString('X-Amz-Expires=300', $segment[1], 'a segment link lives five minutes');
        self::assertSame('segment chiffré', (string) (new Client())->get($segment[1])->getBody());

        $key = $this->get('/key');
        self::assertSame($this->key, (string) $key->getBody());
        self::assertSame('no-store, private', $key->getHeaderLine('Cache-Control'));

        $vtt = (string) $this->get('/subtitles')->getBody();
        self::assertStringStartsWith("WEBVTT\n\n1\n00:00:00.000 --> 00:00:04.000\nÉtape 1 · Clic sur « Nouvelle facture »\n", $vtt);
        self::assertStringContainsString("00:00:04.000 --> 00:00:09.000\n", $vtt);

        $training = $this->em()->find(TrainingRequestEntity::class, new Id($this->requestId));
        self::assertInstanceOf(TrainingRequestEntity::class, $training);
        $videoProgress = $this->service(TrainingRequests::class)->progress($training)['video'];
        self::assertIsArray($videoProgress);
        self::assertSame($this->asset, $videoProgress['id']);
        self::assertSame('Saisir une facture', $videoProgress['title']);
        self::assertSame('ready', $videoProgress['status']);
        self::assertFalse($videoProgress['is_2d']);
        self::assertSame(1280, $videoProgress['width']);
        self::assertSame(720, $videoProgress['height']);
        self::assertSame(9000, $videoProgress['duration_ms']);
        self::assertNull($videoProgress['retouch']);
        self::assertNull($videoProgress['failure_reason']);
        self::assertNull($videoProgress['montage']);
        self::assertStringContainsString('/hls/poster.jpg', (string) $videoProgress['poster_url']);
        self::assertNull($videoProgress['preview_url']);
        self::assertSame(0, $videoProgress['preview_count']);
    }

    public function testOnlyTheCompanysCreatorsPlayIt(): void
    {
        foreach (['/hls/master', '/hls/720p', '/key', '/subtitles', ''] as $part) {
            self::assertSame(200, $this->get($part, $this->c->owner)->getStatusCode(), "owner $part");
            self::assertSame(404, $this->get($part, $this->c->learner)->getStatusCode() === 403 ? 404 : $this->get($part, $this->c->learner)->getStatusCode(), "learner $part");
        }
        $other = $this->company('autre');
        foreach (['/hls/master', '/key', ''] as $part) {
            $response = $this->request('GET', "/api/workspaces/{$other->id()}/media/{$this->asset}$part", $other->owner);
            self::assertSame(404, $response->getStatusCode(), "another company $part");
            self::assertContains($this->request('GET', "{$this->base}$part", $other->owner)->getStatusCode(), [403, 404]);
        }
        self::assertSame(404, $this->get('/hls/1080p')->getStatusCode(), 'an unknown rendition');
    }

    public function testAVideoNotReadyHasNothingToRead(): void
    {
        $this->connection()->executeStatement("UPDATE media_asset SET status = 'processing'");
        self::assertSame('processing', $this->json($this->get(''))['data']['status']);
        self::assertNull($this->json($this->get(''))['data']['master_url']);
        foreach (['/hls/master', '/key', '/subtitles'] as $part) {
            self::assertSame(404, $this->get($part)->getStatusCode(), $part);
        }
    }

    public function testACommentBecomesPlainSubtitleText(): void
    {
        self::assertSame('On ouvre une nouvelle facture, voir le guide.', MediaPlayback::plain('On ouvre une **nouvelle** _facture_, voir [le guide](https://x.test).'));
        self::assertSame("Vérifier\nEnregistrer", MediaPlayback::plain("- [ ] Vérifier\n- Enregistrer"));
        self::assertSame('‹script› a --› b', MediaPlayback::plain('<script> a --> b'), 'no tag, and never the --> that would end a cue');
    }

    private function get(string $part, mixed $user = null): ResponseInterface
    {
        return $this->request('GET', $this->base . $part, $user ?? $this->c->creator);
    }
}
