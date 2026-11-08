<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\ScenarioPreviews;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use User\Domain\Entities\UserEntity;

/**
 * The temporary encrypted store of the previews (brief, differentiator 3):
 * only this workstation's running run puts a PNG in it, only the company reads
 * it back, and nothing stays once the scenario is validated and filmed.
 */
final class ScenarioPreviewsTest extends AgentTestCase
{
    private const STEPS = [['action' => 'left_click', 'cible' => 'Nouvelle facture'], ['action' => 'type', 'cible' => 'Montant', 'valeur' => '120']];

    private string $token;
    private string $id;
    private string $exploration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->paired()['token'];
        $this->id = $this->trainingRequest();
        $this->exploration = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]))['id'];
    }

    public function testAnExplorationsPreviewsBelongToItsFirstVersionEncrypted(): void
    {
        $png = self::png('écran de la facture');
        self::assertSame(201, $this->upload($this->exploration, 1, $png)->getStatusCode());
        self::assertSame(404, $this->preview(1, 1)->getStatusCode(), 'no version before the scenario is proposed');

        $this->propose();
        $response = $this->preview(1, 1);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($png, (string) $response->getBody());
        self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('private', $response->getHeaderLine('Cache-Control'));
        self::assertSame(404, $this->preview(1, 2)->getStatusCode());

        $key = (string) $this->connection()->fetchOne('SELECT f.object_key FROM scenario_preview p JOIN file f ON f.id = p.file_id');
        $stored = $this->service(PrivateStorageInterface::class)->read($key);
        self::assertStringNotContainsString('écran de la facture', $stored, 'only the ciphertext is stored');
        self::assertStringNotContainsString("\x89PNG", $stored);
        self::assertSame(hash('sha256', $png), $this->connection()->fetchOne('SELECT sha256 FROM scenario_preview'));

        self::assertSame([1], $this->progress()['previews'], 'the canvas knows which steps have one');
    }

    public function testOnlyTheCompanysCreatorsReadAPreview(): void
    {
        $this->upload($this->exploration, 1, self::png('a'));
        $this->propose();
        $other = $this->company('autre');

        self::assertSame(403, $this->preview(1, 1, $this->c->learner)->getStatusCode(), 'a learner never sees the scenario');
        self::assertContains($this->preview(1, 1, $other->creator)->getStatusCode(), [403, 404], 'another company never');
        $path = "/api/workspaces/{$other->id()}/training-requests/{$this->id}/previews/1/1";
        self::assertSame(404, $this->request('GET', $path, $other->creator)->getStatusCode(), 'nor through its own company');
    }

    public function testAPreviewIsAPngWithinItsSizeOnARunningRunOfThisWorkstation(): void
    {
        self::assertSame(415, $this->upload($this->exploration, 1, 'GIF89a pas un png')->getStatusCode());
        self::assertSame(413, $this->upload($this->exploration, 1, self::png(str_repeat('x', ScenarioPreviews::MAX_BYTES)))->getStatusCode());
        self::assertSame(400, $this->upload($this->exploration, 0, self::png('a'))->getStatusCode());
        self::assertSame(400, $this->upload($this->exploration, 101, self::png('a'))->getStatusCode());

        $other = $this->paired(name: 'Autre poste')['token'];
        self::assertSame(404, $this->request('PUT', "/api/agent/runs/{$this->exploration}/previews/1", null, self::png('a'), ['Authorization' => "Bearer $other", 'Content-Type' => 'image/png'])->getStatusCode());

        $this->agent('PATCH', "/api/agent/runs/{$this->exploration}", $this->token, ['status' => 'failed']);
        self::assertSame(409, $this->upload($this->exploration, 1, self::png('a'))->getStatusCode(), 'nothing once the run is over');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM scenario_preview'));
    }

    public function testTheSameStepIsReplacedNotAdded(): void
    {
        $this->upload($this->exploration, 1, self::png('premier'));
        $this->upload($this->exploration, 1, self::png('second'));
        $this->propose();

        self::assertSame(self::png('second'), (string) $this->preview(1, 1)->getBody());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM scenario_preview'));
        self::assertSame(1, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM file WHERE object_key LIKE 'previews/%'"));
    }

    public function testValidatingKeepsOnlyTheVersionToFilmAndTheFilmErasesIt(): void
    {
        $this->upload($this->exploration, 1, self::png('v1'));
        $this->propose();

        // A correction, rehearsed: version 2 gets its own previews.
        $this->correct();
        $rehearsal = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]));
        self::assertSame('rehearsal', $rehearsal['kind']);
        self::assertSame(201, $this->upload($rehearsal['id'], 2, self::png('v2'))->getStatusCode());
        $this->agent('PATCH', "/api/agent/runs/{$rehearsal['id']}", $this->token, ['status' => 'succeeded']);
        self::assertSame(200, $this->preview(1, 1)->getStatusCode(), 'the history keeps its previews until a decision');
        self::assertSame([2], $this->progress()['previews']);

        $requests = "/api/workspaces/{$this->c->id()}/training-requests/{$this->id}";
        self::assertSame(200, $this->request('PATCH', $requests, $this->c->creator, ['decision' => 'validated'])->getStatusCode());
        self::assertSame(404, $this->preview(1, 1)->getStatusCode(), 'validated: the other versions go');
        self::assertSame(200, $this->preview(2, 2)->getStatusCode(), 'the validated one stays until the film');

        $this->request('PATCH', $requests, $this->c->creator, ['decision' => 'recording']);
        $recording = $this->json($this->agent('POST', '/api/agent/runs', $this->token, ['request_id' => $this->id]))['id'];
        $this->agent('PATCH', "/api/agent/runs/$recording", $this->token, ['status' => 'succeeded']);

        self::assertSame(404, $this->preview(2, 2)->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM scenario_preview'));
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM file WHERE object_key LIKE 'previews/%'"));
    }

    public function testARejectedRequestKeepsNoPreview(): void
    {
        $this->upload($this->exploration, 1, self::png('a'));
        $this->propose();
        $key = (string) $this->connection()->fetchOne('SELECT f.object_key FROM scenario_preview p JOIN file f ON f.id = p.file_id');

        $this->request('PATCH', "/api/workspaces/{$this->c->id()}/training-requests/{$this->id}", $this->c->creator, ['decision' => 'rejected']);

        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM scenario_preview'));
        self::assertFalse($this->service(PrivateStorageInterface::class)->fileExists($key), 'the object goes with its row');
    }

    public function testWhatIsLeftGoesAfterThirtyDays(): void
    {
        $this->upload($this->exploration, 1, self::png('ancien'));
        $this->upload($this->exploration, 2, self::png('récent'));
        $this->connection()->executeStatement('UPDATE scenario_preview SET created_at = NOW() - INTERVAL 31 DAY WHERE step = 1');

        self::assertSame(1, $this->service(ScenarioPreviews::class)->eraseIdle());
        self::assertSame([2], array_map('intval', $this->connection()->fetchFirstColumn('SELECT step FROM scenario_preview')));
    }

    private function upload(string $run, int $step, string $body): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('PUT', "/api/agent/runs/$run/previews/$step", null, $body, ['Authorization' => "Bearer {$this->token}", 'Content-Type' => 'image/png']);
    }

    private function preview(int $version, int $step, ?UserEntity $user = null): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('GET', "/api/workspaces/{$this->c->id()}/training-requests/{$this->id}/previews/$version/$step", $user ?? $this->c->creator);
    }

    private function propose(): void
    {
        $response = $this->agent('PUT', "/api/agent/runs/{$this->exploration}/scenario", $this->token, ['scenario' => ['etapes' => self::STEPS]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->agent('PATCH', "/api/agent/runs/{$this->exploration}", $this->token, ['status' => 'succeeded']);
    }

    private function correct(): void
    {
        $this->em()->clear();
        $this->scope()->disable();
        $request = $this->em()->find(TrainingRequestEntity::class, new Id($this->id));
        $creator = $this->em()->find(UserEntity::class, $this->c->creator->getId());
        $this->service(TrainingRequests::class)->correct($request, $creator, self::STEPS);
        $this->em()->flush();
    }

    /** @return array<string,mixed> */
    private function progress(): array
    {
        $this->em()->clear();
        $this->scope()->disable();

        return $this->service(TrainingRequests::class)->progress($this->em()->find(TrainingRequestEntity::class, new Id($this->id)));
    }

    /** Enough of a PNG for the signature check; the store keeps the bytes as they are. */
    private static function png(string $content): string
    {
        return "\x89PNG\r\n\x1a\n" . $content;
    }
}
