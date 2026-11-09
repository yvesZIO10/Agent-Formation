<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\Narrations;
use Application;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Voice\Speech;
use Ai\Application\Voice\Voices;
use Ai\Application\Voice\VoiceUnavailable;
use Ai\Infrastructure\Voice\ElevenLabsVoice;
use Ai\Infrastructure\Voice\OpenAiVoice;
use Ai\Infrastructure\Voice\PiperVoice;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\FakeGuardedClient;
use User\Domain\ValueObjects\Role;

/**
 * Lot 5, A : the voice-over. The back office lists the voices and reads the
 * same lines with one of them, for the administrators only; the tracks of a
 * video are made from its texts, kept in the bucket, and a track whose text
 * did not change is not asked again. No test reaches OpenAI: a fake server.
 */
final class VoiceOverTest extends AgentTestCase
{
    private FakeGuardedClient $openAi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openAi = new FakeGuardedClient([]);
        $this->voices($this->openAi);
    }

    public function testTheBackOfficeListsTheVoicesAndReadsASample(): void
    {
        $admin = $this->user('root@platform.test');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $this->openAi->answers[] = self::sound(1000);

        $list = $this->json($this->request('GET', '/admin/api/voices', $admin));
        self::assertSame(['openai', 'elevenlabs', 'piper'], array_column($list['data'], 'key'));
        self::assertSame([true, false, false], array_column($list['data'], 'configured'));
        self::assertSame(Voices::SAMPLE, $list['sample']);
        self::assertStringNotContainsString('sk-test', json_encode($list) ?: '', 'Never the key.');

        $sample = $this->request('POST', '/admin/api/voices/sample', $admin, ['provider' => 'openai', 'voice' => 'nova']);
        self::assertSame(200, $sample->getStatusCode(), (string) $sample->getBody());
        self::assertSame('audio/wav', $sample->getHeaderLine('Content-Type'));
        self::assertSame(1000, Speech::fromWav((string) $sample->getBody())->durationMs);
        self::assertSame('nova', json_decode((string) $this->openAi->requests[0]->getBody(), true)['voice']);

        self::assertSame(422, $this->request('POST', '/admin/api/voices/sample', $admin, ['provider' => 'robot'])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/admin/api/voices/sample', $admin, ['provider' => 'piper'])->getStatusCode());
        $this->openAi->answers[] = new RuntimeException('down');
        self::assertSame(502, $this->request('POST', '/admin/api/voices/sample', $admin, ['provider' => 'openai'])->getStatusCode());
    }

    public function testOnlyAnAdministratorListensToTheVoices(): void
    {
        foreach ([$this->c->owner, $this->c->creator, null] as $user) {
            self::assertContains($this->request('GET', '/admin/api/voices', $user)->getStatusCode(), [401, 403, 404]);
            self::assertContains($this->request('POST', '/admin/api/voices/sample', $user, ['provider' => 'openai'])->getStatusCode(), [401, 403, 404]);
        }
        self::assertSame([], $this->openAi->requests, 'Nothing paid for them.');
    }

    public function testTheTracksOfAVideoAreMadeOnceThenKept(): void
    {
        $asset = $this->filmed();
        $narrations = $this->service(Narrations::class);
        array_push($this->openAi->answers, self::sound(2000), self::sound(1500), self::sound(1200), self::sound(800));

        $made = $narrations->prepare($asset);
        self::assertSame(['openai', 'coral'], [$made['provider'], $made['voice']]);
        self::assertSame(['introduction', 'step', 'step', 'conclusion'], array_column($made['tracks'], 'part'));
        self::assertSame([null, 1, 2, null], array_column($made['tracks'], 'step'));
        self::assertSame([2000, 1500, 1200, 800], array_column($made['tracks'], 'duration_ms'));
        self::assertSame('Ouvrez la facture.', $made['tracks'][1]['text'], 'Read as plain text, no Markdown.');
        self::assertStringStartsWith($asset->prefix() . 'voice/', $made['tracks'][0]['key']);
        self::assertSame(2000, Speech::fromWav($this->service(MediaStore::class)->read($made['tracks'][0]['key']))->durationMs);
        self::assertCount(4, $this->openAi->requests);

        // One comment corrected: only its track is asked again.
        $scenario = $asset->getScenario();
        self::assertNotNull($scenario);
        $text = $scenario->getScenario();
        $text['etapes'][1]['commentaire'] = 'Tapez le nom du client.';
        $scenario->rewrite($text);
        $this->openAi->answers[] = self::sound(1000);
        $again = $narrations->prepare($asset);
        self::assertCount(5, $this->openAi->requests);
        self::assertSame('Tapez le nom du client.', json_decode((string) $this->openAi->requests[4]->getBody(), true)['input']);
        self::assertSame($made['tracks'][0]['key'], $again['tracks'][0]['key']);
        self::assertSame([2000, 1500, 1000, 800], array_column($again['tracks'], 'duration_ms'));

        $this->em()->clear();
        $stored = $this->em()->find(MediaAssetEntity::class, $asset->getId());
        self::assertEquals($again, $stored?->getNarration(), "Kept on the video.");
    }

    public function testNoVoiceWithoutAKey(): void
    {
        $this->voices(null);
        $this->expectException(VoiceUnavailable::class);
        $this->service(Narrations::class)->prepare($this->filmed());
    }

    /** OpenAI with a fake server (or no key), the others without settings. */
    private function voices(?FakeGuardedClient $openAi): void
    {
        $requests = new RequestFactory();
        $streams = new StreamFactory();
        $voices = new Voices(
            new OpenAiVoice($openAi ?? new FakeGuardedClient([]), $requests, $streams, $openAi ? 'sk-test-voice' : null),
            new ElevenLabsVoice(new FakeGuardedClient([]), $requests, $streams),
            new PiperVoice($this->service(ClientInterface::class), $requests, $streams),
            'openai',
        );
        $app = $this->service(Application::class);
        $app->set(Voices::class, $voices);
        $app->set(Narrations::class, new Narrations($this->em(), $this->service(MediaStore::class), $voices));
    }

    /** A filmed video of two steps with an introduction, comments and a conclusion. */
    private function filmed(): MediaAssetEntity
    {
        $agent = $this->paired()['token'];
        $requestId = $this->trainingRequest();
        $requests = "/api/workspaces/{$this->c->id()}/training-requests";
        $exploration = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $requestId]))['id'];
        $this->agent('PUT', "/api/agent/runs/$exploration/scenario", $agent, ['scenario' => ['etapes' => [
            ['action' => 'left_click', 'cible' => 'Nouvelle facture'],
            ['action' => 'type', 'cible' => 'Client', 'valeur' => 'Diallo'],
        ]]]);
        $this->agent('PATCH', "/api/agent/runs/$exploration", $agent, ['status' => 'succeeded']);
        $this->request('PATCH', "$requests/$requestId", $this->c->creator, ['decision' => 'validated']);
        $this->request('PATCH', "$requests/$requestId", $this->c->creator, ['decision' => 'recording']);
        $recording = $this->json($this->agent('POST', '/api/agent/runs', $agent, ['request_id' => $requestId]))['id'];
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recording/video", $agent, [
            'size' => 6, 'sha256' => hash('sha256', 'source'), 'duration_ms' => 9000,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 4000], ['step' => 2, 'start_ms' => 4000, 'end_ms' => 9000]],
        ]));

        $asset = $this->em()->find(MediaAssetEntity::class, new Id($upload['asset_id']));
        self::assertNotNull($asset);
        $scenario = $asset->getScenario();
        self::assertNotNull($scenario);
        $text = $scenario->getScenario();
        $text['introduction'] = 'Voici comment **saisir** une facture.';
        $text['conclusion'] = 'La facture est enregistrée.';
        $text['etapes'][0]['commentaire'] = 'Ouvrez *la facture*.';
        $text['etapes'][1]['commentaire'] = 'Saisissez le client.';
        $scenario->rewrite($text);
        $this->em()->flush();

        return $asset;
    }

    private static function sound(int $ms): Response
    {
        return new Response\TextResponse(Speech::fromPcm(str_repeat("\0\0", 24 * $ms), 24000)->wav, 200);
    }
}
