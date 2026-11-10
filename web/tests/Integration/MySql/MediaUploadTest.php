<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaAssets;
use Agent\Infrastructure\MediaStore;
use GuzzleHttp\Client;

/**
 * The video of a recording goes from the workstation to the private bucket in
 * parts, through signed links, and resumes after a cut: the platform says
 * which parts the storage holds. Against the real storage of the stack.
 */
final class MediaUploadTest extends AgentTestCase
{
    private string $token;
    private string $request;
    private string $recording;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->paired()['token'];
        $this->request = $this->trainingRequest();
        $requests = "/api/workspaces/{$this->c->id()}/training-requests";

        $exploration = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->request]))['id'];
        $this->agent('PUT', "/api/agent/runs/$exploration/scenario", $this->token, ['scenario' => ['etapes' => [
            ['action' => 'left_click', 'cible' => 'Nouvelle facture'],
            ['action' => 'type', 'cible' => 'Client', 'valeur' => 'Diallo'],
        ]]]);
        $this->agent('PATCH', "/api/agent/runs/$exploration", $this->token, ['status' => 'succeeded']);
        $this->request('PATCH', "$requests/{$this->request}", $this->c->creator, ['decision' => 'validated']);
        $this->request('PATCH', "$requests/{$this->request}", $this->c->creator, ['decision' => 'recording']);
        $this->recording = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->request]))['id'];
    }

    public function testAVideoGoesInPartsAndResumesAfterACut(): void
    {
        $video = random_bytes(MediaAssets::PART_BYTES + 1000);
        $announced = $this->announce($video);
        self::assertSame(201, $announced->getStatusCode(), (string) $announced->getBody());
        $upload = $this->json($announced);
        self::assertSame(['uploading', MediaAssets::PART_BYTES, []], [$upload['status'], $upload['part_size'], $upload['received']]);
        self::assertSame([1, 2], array_column($upload['parts'], 'n'));
        self::assertStringNotContainsString($this->token, json_encode($upload) ?: '', 'the links carry no workstation token');

        // Part 1 goes, then the line is cut.
        self::assertSame(200, $this->put($upload['parts'][0]['url'], substr($video, 0, MediaAssets::PART_BYTES)));
        $complete = $this->agent('POST', "/api/agent/runs/{$this->recording}/video/complete", $this->token);
        self::assertSame(409, $complete->getStatusCode());
        self::assertSame('parts_missing', $this->json($complete)['code']);

        // The agent comes back: only part 2 is left to send, with a fresh link.
        $resumed = $this->json($this->agent('GET', "/api/agent/runs/{$this->recording}/video", $this->token));
        self::assertSame([1], $resumed['received']);
        self::assertSame([2], array_column($resumed['parts'], 'n'));
        self::assertSame(200, $this->put($resumed['parts'][0]['url'], substr($video, MediaAssets::PART_BYTES)));

        $done = $this->agent('POST', "/api/agent/runs/{$this->recording}/video/complete", $this->token);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        self::assertSame('processing', $this->json($done)['status']);
        self::assertSame(200, $this->agent('POST', "/api/agent/runs/{$this->recording}/video/complete", $this->token)->getStatusCode(), 'twice changes nothing');

        $key = 'media/' . $this->c->id() . '/' . $upload['asset_id'] . '/source.mp4';
        self::assertSame(hash('sha256', $video), hash('sha256', $this->service(MediaStore::class)->read($key)));

        // The bucket is private: the object is not read without a signature.
        $bare = (new Client(['http_errors' => false]))->get('http://storage:8333/' . $this->service(MediaStore::class)->bucket() . '/' . $key);
        self::assertSame(403, $bare->getStatusCode());

        self::assertSame(
            ['processing', 2],
            array_values($this->connection()->fetchAssociative('SELECT status, JSON_LENGTH(chapters) FROM media_asset') ?: []),
        );
        // Lot 5 : the click of a step is kept for the image of the guide; a typing has none.
        self::assertSame(
            ['1200', null],
            array_values($this->connection()->fetchAssociative("SELECT JSON_UNQUOTE(JSON_EXTRACT(chapters, '$[0].click_ms')), JSON_EXTRACT(chapters, '$[1].click_ms') FROM media_asset") ?: []),
        );
        self::assertSame(
            [MediaAssets::PART_BYTES + 1000, 6],
            array_map('intval', [
                $this->connection()->fetchOne('SELECT storage_bytes FROM workspace_usage'),
                // The minutes of the author of the request (décision du 10/11).
                $this->connection()->fetchOne('SELECT video_seconds FROM member_usage WHERE user_id = ?', [$this->c->creator->getId()->getValue()->getBytes()], [\Doctrine\DBAL\ParameterType::BINARY]),
            ]),
            'the quota is taken when the upload starts',
        );
    }

    public function testTheSameFileResumesAnotherIsRefused(): void
    {
        $video = random_bytes(1000);
        $first = $this->json($this->announce($video));
        $again = $this->announce($video);
        self::assertSame($first['asset_id'], $this->json($again)['asset_id'], 'a workstation that restarts resumes');

        $other = $this->announce(random_bytes(1000));
        self::assertSame(409, $other->getStatusCode());
        self::assertSame('another_file', $this->json($other)['code']);
    }

    public function testOnlyTheRecordingOfThisWorkstationSendsAVideo(): void
    {
        $other = $this->paired(name: 'Autre poste')['token'];
        self::assertSame(404, $this->agent('POST', "/api/agent/runs/{$this->recording}/video", $other, $this->body(random_bytes(10)))->getStatusCode());

        $exploration = (string) $this->connection()->fetchOne("SELECT LOWER(BIN_TO_UUID(id)) FROM agent_run WHERE kind = 'exploration'");
        $refused = $this->agent('POST', "/api/agent/runs/$exploration/video", $this->token, $this->body(random_bytes(10)));
        self::assertSame(409, $refused->getStatusCode());
        self::assertSame('not_a_recording', $this->json($refused)['code']);
    }

    public function testWhatTheWorkstationSaysIsChecked(): void
    {
        $base = $this->body(random_bytes(10));
        foreach ([
            ['size' => 0] + $base,
            ['size' => MediaAssets::MAX_BYTES + 1] + $base,
            ['sha256' => 'pas une empreinte'] + $base,
            ['duration_ms' => 0] + $base,
            ['chapters' => [['step' => 2, 'start_ms' => 0, 'end_ms' => 100], ['step' => 1, 'start_ms' => -5, 'end_ms' => 10]]] + $base,
            ['chapters' => [['step' => 9, 'start_ms' => 0, 'end_ms' => 100]]] + $base,
            ['chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 999_999]]] + $base,
            ['chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 100, 'click_ms' => 999_999]]] + $base,
            ['chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 100, 'click_ms' => 'là']]] + $base,
        ] as $body) {
            $response = $this->agent('POST', "/api/agent/runs/{$this->recording}/video", $this->token, $body);
            self::assertSame(422, $response->getStatusCode(), json_encode($body) . ' ' . $response->getBody());
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM media_asset'));
    }

    public function testAVideoOverThePlanIsRefused(): void
    {
        $this->connection()->executeStatement('UPDATE plan_snapshot SET video_minutes_cap = 1');
        $response = $this->agent('POST', "/api/agent/runs/{$this->recording}/video", $this->token, ['duration_ms' => 61_000] + $this->body(random_bytes(10)));
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('video_quota_exceeded', $this->json($response)['code']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COALESCE(SUM(storage_bytes), 0) FROM workspace_usage'), 'nothing kept of a refused video');
    }

    private function announce(string $video): \Psr\Http\Message\ResponseInterface
    {
        return $this->agent('POST', "/api/agent/runs/{$this->recording}/video", $this->token, $this->body($video));
    }

    /** @return array<string,mixed> */
    private function body(string $video): array
    {
        return [
            'size' => strlen($video),
            'sha256' => hash('sha256', $video),
            'duration_ms' => 5_500,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 2_000, 'click_ms' => 1_200], ['step' => 2, 'start_ms' => 2_000, 'end_ms' => 5_500]],
        ];
    }

    private function put(string $url, string $bytes): int
    {
        return (new Client(['http_errors' => false]))->put($url, ['body' => $bytes])->getStatusCode();
    }
}
