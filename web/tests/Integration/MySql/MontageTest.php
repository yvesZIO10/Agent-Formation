<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaJobs;
use Agent\Application\VoiceOverTexts;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\LlmGateway;
use Ai\Application\Voice\Speech;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ShortTitles;
use Conversation\Domain\Entities\ConversationEntity;
use GuzzleHttp\Client;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 5, C : the montage with the voice-over. Once the filmed video is
 * ready and a voice is set, the worker gets a montage: the voice tracks of
 * the platform, the filmed chapters. What it makes replaces the playlists
 * and chapters; the subtitles become what the voice says. Without a voice,
 * or after the last failed try, the video stays as filmed. No test reaches
 * OpenAI: a fake server.
 */
final class MontageTest extends AgentTestCase
{
    private FakeGuardedClient $openAi;
    private string $worker;
    private string $thread;
    /** The workstation that filmed, and its recording run. */
    private string $filmedBy = '';
    private string $recording = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->worker = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN')));
        $this->openAi = new FakeGuardedClient([]);
    }

    public function testTheVoiceIsMountedThenSubtitled(): void
    {
        $this->fakeVoices($this->openAi);
        $asset = $this->ready();
        self::assertSame(MediaAssetEntity::MONTAGE_PENDING, $this->row($asset)['montage'], 'the montage waits once the video is ready');
        self::assertStringEndsWith('La voix off est en cours de montage : un message dira quand elle sera ajoutée.', $this->notes()[0]);

        array_push($this->openAi->answers, self::sound(2000), self::sound(4000), self::sound(1000), self::sound(1500));
        $job = $this->json($this->call('/jobs/next'));
        self::assertSame(['montage', 'm1_', 2], [$job['kind'], $job['prefix'], $job['attempt'] + 1]);
        self::assertSame(['introduction', 'step', 'step', 'conclusion'], array_column($job['tracks'], 'part'));
        self::assertSame([2000, 4000, 1000, 1500], array_column($job['tracks'], 'duration_ms'));
        self::assertSame(2000, Speech::fromWav((string) (new Client())->get($job['tracks'][0]['url'])->getBody())->durationMs, 'a signed link to the track');
        self::assertSame([0, 4000], array_column($job['chapters'], 'start_ms'), 'the filmed chapters');
        self::assertSame(['Saisir une facture', null], [$job['title'], $job['logo_url']], 'the title screen: what was asked, no logo yet');
        self::assertSame(204, $this->call('/jobs/next')->getStatusCode(), 'taken once');

        $made = $this->made($asset, 'm1_', [
            'duration_ms' => 16_000,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 9_000, 'click_ms' => 4_100], ['step' => 2, 'start_ms' => 9_000, 'end_ms' => 16_000]],
            'placements' => [
                ['part' => 'introduction', 'step' => null, 'start_ms' => 300, 'duration_ms' => 2000],
                ['part' => 'step', 'step' => 1, 'start_ms' => 3000, 'duration_ms' => 4000],
                ['part' => 'step', 'step' => 2, 'start_ms' => 9_300, 'duration_ms' => 1000],
                ['part' => 'conclusion', 'step' => null, 'start_ms' => 13_300, 'duration_ms' => 1500],
            ],
        ]);
        self::assertSame(200, $made->getStatusCode(), (string) $made->getBody());

        $this->em()->clear();
        $mounted = $this->em()->find(MediaAssetEntity::class, $asset->getId());
        self::assertNotNull($mounted);
        self::assertSame([MediaAssetEntity::READY, MediaAssetEntity::MONTAGE_READY, 16_000, 1], [$mounted->getStatus(), $mounted->getMontage(), $mounted->getDurationMs(), $mounted->getOutput()['montage']]);
        self::assertSame(['m1_720p.m3u8'], array_column($mounted->getOutput()['renditions'], 'playlist'));
        $base = "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}/hls";
        self::assertStringContainsString("\nm1_720p\n", (string) $this->request('GET', "$base/master", $this->c->creator)->getBody());
        self::assertSame(200, $this->request('GET', "$base/m1_720p", $this->c->creator)->getStatusCode(), 'the player reads the mounted playlist');
        self::assertSame(404, $this->request('GET', "$base/720p", $this->c->creator)->getStatusCode(), 'the filmed one is gone');
        self::assertSame([0, 9_000], array_column($mounted->getChapters(), 'start_ms'));
        self::assertSame([0, 4000], array_column($mounted->getNarration()['filmed'] ?? [], 'start_ms'), 'the filmed chapters kept for the next montage');
        self::assertSame(
            ['La vidéo est prête avec sa voix off : vous pouvez la regarder ici, les sous-titres suivent la voix.'],
            array_slice($this->notes(), 1),
            'the thread says when the voice is in',
        );
        // What the voice cost (C12): gpt-4o-mini-tts at $0.015 the minute, 8.5 s in all.
        self::assertSame(2125, $mounted->getNarration()['spent_micro_usd']);
        self::assertSame([500, 1000, 250, 375], array_column($mounted->getNarration()['tracks'], 'cost_micro_usd'));
        self::assertSame(mb_strlen('Voici comment saisir une facture.'), $mounted->getNarration()['tracks'][0]['chars']);

        $vtt = (string) $this->request('GET', "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}/subtitles", $this->c->creator)->getBody();
        self::assertStringContainsString("1\n00:00:00.300 --> 00:00:02.300\nVoici comment saisir une facture.\n", $vtt);
        // Two sentences share the 4 s of step 1 by their length.
        self::assertStringContainsString("00:00:03.000 --> 00:00:04.636\nOuvrez la facture.\n", $vtt);
        self::assertStringContainsString("00:00:04.636 --> 00:00:07.000\nPuis cliquez sur Nouvelle.\n", $vtt);
        self::assertStringNotContainsString('Étape 1', $vtt, 'the voice, not the steps');

        // A second montage (a correction, step E) starts from the filmed video, and pays nothing for a voice that did not change.
        $this->em()->find(MediaAssetEntity::class, $asset->getId())?->queueMontage();
        $this->em()->flush();
        $next = $this->call('/jobs/next');
        self::assertSame(200, $next->getStatusCode(), json_encode($this->row($asset)) . (string) $next->getBody());
        $again = $this->json($next);
        self::assertSame(['montage', 'm2_'], [$again['kind'], $again['prefix']]);
        self::assertSame([0, 4000], array_column($again['chapters'], 'start_ms'), 'the filmed chapters, not the mounted ones');
        self::assertSame([], $this->openAi->answers, 'no new call');
        $this->em()->clear();
        self::assertSame(2125, $this->em()->find(MediaAssetEntity::class, $asset->getId())?->getNarration()['spent_micro_usd']);
    }

    /** Lot 5, D: the written guide, in the page and as a PDF, with the logo of the company. */
    public function testTheGuideHasAnImagePerStepAndTheLogo(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $logo = new UploadedFile((new StreamFactory())->createStream(CompanyLogoTest::image('png', 400, 100)), null, UPLOAD_ERR_OK, 'logo.png');
        self::assertSame(200, $this->request('POST', "/api/workspaces/{$this->c->id()}/logo", $this->c->owner, [], [], ['logo' => $logo])->getStatusCode());
        $asset = $this->ready();
        $base = "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}";

        $view = $this->json($this->request('GET', $base, $this->c->creator))['data'];
        self::assertSame([true, true], array_map(static fn(array $c): bool => is_string($c['image_url']), $view['chapters']), 'an image per step');
        self::assertSame('Saisir une facture', $view['guide']['title']);
        self::assertSame(['Voici comment saisir une facture.', 'La facture est enregistrée.'], [$view['guide']['introduction'], $view['guide']['conclusion']]);
        self::assertSame("$base/guide", $view['guide']['pdf_url']);
        self::assertStringStartsWith("/api/workspaces/{$this->c->id()}/logo?v=", (string) $view['guide']['logo_url']);
        self::assertArrayNotHasKey('3', $asset->getOutput()['guide'] ?? [], 'a name that points elsewhere is not kept');

        $pdf = $this->request('GET', "$base/guide", $this->c->creator);
        self::assertSame(200, $pdf->getStatusCode());
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'));
        self::assertStringContainsString('attachment', $pdf->getHeaderLine('Content-Disposition'));
        $body = (string) $pdf->getBody();
        self::assertStringStartsWith('%PDF-1.4', $body);
        self::assertSame(3, substr_count($body, '/DCTDecode'), 'the logo and an image per step');
        foreach (['(Saisir une facture)', '(Voici comment saisir une facture.)', '(Ouvrez la facture. Puis cliquez sur Nouvelle.)', '(La facture est enregistr'] as $text) {
            self::assertStringContainsString($text, $body);
        }

        // The montage that follows puts the logo on its title screen.
        $this->em()->find(MediaAssetEntity::class, $asset->getId())?->queueMontage();
        $this->em()->flush();
        $this->fakeVoices($this->openAi);
        array_push($this->openAi->answers, self::sound(2000), self::sound(4000), self::sound(1000), self::sound(1500));
        $job = $this->json($this->call('/jobs/next'));
        self::assertSame('image/png', (new Client())->get((string) $job['logo_url'])->getHeaderLine('Content-Type'), 'a signed link to the logo');

        self::assertSame(404, $this->request('GET', "$base/guide", $this->c->learner)->getStatusCode(), 'a learner reads it only through a published course (lot 6, palier 2)');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}/guide", $this->company('autre')->owner)->getStatusCode());
    }

    /** Asked without a conversation, a tutorial gets a short title from Claude, once: its sentence is too long for a title. */
    public function testARequestWithoutAConversationGetsAShortTitle(): void
    {
        $claude = new FakeGuardedClient([new Response\JsonResponse(['content' => [['type' => 'text', 'text' => '« Saisie de facture. »']]])]);
        $titles = $this->service(ShortTitles::class);
        $relay = new ReflectionProperty(ShortTitles::class, 'relay');
        $real = $relay->getValue($titles);
        $relay->setValue($titles, new ClaudeRelay($claude, new RequestFactory(), new StreamFactory(), 'sk-ant-only-for-this-test'));
        try {
            $this->fakeVoices($this->openAi, configured: false);
            $asset = $this->ready();
            self::assertCount(1, $claude->requests);
            $asked = json_decode((string) $claude->requests[0]->getBody(), true);
            self::assertSame([ShortTitles::MODEL, "Demande du tutoriel :\nSaisir une facture"], [$asked['model'], $asked['messages'][0]['content']]);

            $view = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}", $this->c->creator))['data'];
            self::assertSame('Saisie de facture', $view['guide']['title'], 'no quotes, no final point');

            $this->em()->find(MediaAssetEntity::class, $asset->getId())?->queueMontage();
            $this->em()->flush();
            $this->fakeVoices($this->openAi);
            array_push($this->openAi->answers, self::sound(2000), self::sound(4000), self::sound(1000), self::sound(1500));
            self::assertSame('Saisie de facture', $this->json($this->call('/jobs/next'))['title'], 'on the title screen');
            self::assertCount(1, $claude->requests, 'asked once');
        } finally {
            $relay->setValue($titles, $real);
        }
    }

    /** Essai du 11/11: the scenario accepted as proposed has nothing to say; the fast model writes what is empty, once. */
    public function testAVoiceNobodyWroteIsWrittenByTheFastModel(): void
    {
        $claude = new FakeGuardedClient([new Response\JsonResponse(['content' => [['type' => 'text', 'text' => json_encode([
            'introduction' => 'Pas gardée : le créateur a écrit la sienne.',
            'etapes' => ['Cliquez sur Nouvelle facture.', 'Saisissez le nom du client.'],
            'conclusion' => 'La facture est prête.',
        ])]]])]);
        // A gateway of its own: the titles of the same work go through the shared one.
        $texts = $this->service(VoiceOverTexts::class);
        $llm = new ReflectionProperty(VoiceOverTexts::class, 'llm');
        $real = $llm->getValue($texts);
        $gateway = clone $real;
        $llm->setValue($texts, $gateway);
        (new ReflectionProperty(LlmGateway::class, 'relay'))->setValue($gateway, new ClaudeRelay($claude, new RequestFactory(), new StreamFactory(), 'sk-ant-only-for-this-test'));
        try {
            $this->fakeVoices($this->openAi);
            $asset = $this->ready(written: false);
            self::assertCount(1, $claude->requests, 'asked once');
            $asked = json_decode((string) $claude->requests[0]->getBody(), true);
            self::assertSame(ShortTitles::MODEL, $asked['model']);
            self::assertSame(['Nouvelle facture', 'Client'], array_column(json_decode($asked['messages'][0]['content'], true)['etapes'], 'cible'), 'the filmed steps, as data');
            self::assertSame(MediaAssetEntity::MONTAGE_PENDING, $this->row($asset)['montage'], 'a voice from the first montage');

            array_push($this->openAi->answers, self::sound(2000), self::sound(4000), self::sound(1000), self::sound(1500));
            $job = $this->json($this->call('/jobs/next'));
            self::assertSame(['introduction', 'step', 'step', 'conclusion'], array_column($job['tracks'], 'part'));
            $said = array_map(static fn($r): string => json_decode((string) $r->getBody(), true)['input'] ?? '', $this->openAi->requests);
            self::assertContains('Voici comment saisir une facture.', $said, 'what the creator wrote is kept');
            self::assertContains('Saisissez le nom du client.', $said);
            self::assertNotContains('Pas gardée : le créateur a écrit la sienne.', $said);
        } finally {
            $llm->setValue($texts, $real);
        }
    }

    /** Lot 5, E: « refais la voix de l'étape 1 », « prends une autre voix », « ralentis l'étape 2 », without filming again. */
    public function testTheVideoIsCorrectedInPlainWords(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        $this->fakeVoices($this->openAi);
        self::assertFalse($this->service(ConversationToolbox::class)->needsConfirmation('edit_video'), 'it publishes nothing: no card');

        $status = $this->tool('get_job_status');
        self::assertSame(['Voici comment saisir une facture.', 'Ouvrez la facture. Puis cliquez sur Nouvelle.', 'Saisissez le client.', 'La facture est enregistrée.'], array_column($status['voice_over']['said'], 'text'));
        self::assertSame(['coral', [1, 2]], [$status['voice_over']['voice'], $status['voice_over']['steps']]);

        $result = $this->tool('edit_video', [
            'texts' => [['part' => 'step', 'step' => 1, 'text' => 'Cliquez sur **Nouvelle**.']],
            'voice' => 'nova',
            'pauses' => [['step' => 2, 'seconds' => 1.5]],
        ]);
        self::assertSame(['step:1', 'voice', 'pause:2'], $result['changed']);
        self::assertNotSame(MediaAssetEntity::MONTAGE_PENDING, $this->row($asset)['montage'], 'nothing mounted before the click (23/11)');
        self::assertTrue($this->service(ConversationToolbox::class)->needsConfirmation('mount_video'), 'the montage replaces what learners see: a card');
        self::assertTrue($this->tool('mount_video')['mounted']);
        self::assertSame(MediaAssetEntity::MONTAGE_PENDING, $this->row($asset)['montage'], 'a new montage, from the filmed video');

        // A step that does not exist, an unknown voice, too long a pause or text, nothing at all: refused, in words.
        foreach ([
            [['pauses' => [['step' => 9, 'seconds' => 1]]], "n'a pas d'étape 9"],
            [['voice' => 'robot'], "Cette voix n'existe pas"],
            [['pauses' => [['step' => 1, 'seconds' => 11]]], 'de 0 à 10 secondes'],
            [['texts' => [['part' => 'conclusion', 'text' => str_repeat('a', 1001)]]], '1000 caractères'],
            [[], 'Rien à retoucher'],
            [['tempo' => 3], 'Le rythme va de 0.75 à 1.5'],
            [['captions' => ['size' => 'huge']], 'size vaut small, medium, large'],
            [['remove_steps' => [1, 2]], 'au moins une étape'],
            [['title' => ''], 'Un titre fait de 1 à 80 caractères'],
        ] as [$input, $why]) {
            self::assertStringContainsString($why, $this->tool('edit_video', $input, fails: true)['error']);
        }

        array_push($this->openAi->answers, self::sound(2000), self::sound(1500), self::sound(1000), self::sound(1500));
        $job = $this->json($this->call('/jobs/next'));
        self::assertSame([0, 1500], array_column($job['chapters'], 'pause_ms'));
        $asked = array_map(static fn($r): array => json_decode((string) $r->getBody(), true), $this->openAi->requests);
        self::assertSame(['nova'], array_values(array_unique(array_column($asked, 'voice'))), 'the voice chosen');
        self::assertContains('Cliquez sur Nouvelle.', array_column($asked, 'input'), 'the new text, as plain words');

        $view = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}", $this->c->creator))['data'];
        self::assertSame('Cliquez sur Nouvelle.', $view['chapters'][0]['comment'], 'the guide says what the voice says');

        // The worker has it: wait for its message, never two montages at once.
        self::assertStringContainsString('déjà en cours', $this->tool('edit_video', ['voice' => 'coral'], fails: true)['error']);
        self::assertStringContainsString('Seul le créateur', $this->tool('edit_video', ['voice' => 'coral'], $this->c->learner, fails: true)['error']);
    }

    /**
     * Essai du 23/11: the title screen said the greeting of the thread, the subtitles were too big. The title, the
     * style of the subtitles, the pace of the voice and a step taken out: a preview in seconds, then the montage on a
     * click, with the subtitles burned in.
     */
    public function testTheVideoIsRetouchedWithAPreviewBeforeItsMontage(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        $this->fakeVoices($this->openAi);
        $id = (string) $asset->getId();

        $result = $this->tool('edit_video', [
            'title' => 'Prise en main de Word',
            'captions' => ['size' => 'small', 'position' => 'top', 'plate' => 'none', 'burned' => true],
            'tempo' => 0.9,
            'remove_steps' => [2],
        ]);
        self::assertSame(['title', 'tempo', 'remove:2', 'captions'], $result['changed']);
        self::assertSame([0.9, [2]], [$result['voice_over']['tempo'], $result['voice_over']['removed_steps']]);

        // The preview goes first, from the filmed video: the new title, a sentence of a step kept, in the style chosen.
        $job = $this->json($this->call('/jobs/next'));
        self::assertSame(['preview', 'p1_', 'Prise en main de Word'], [$job['kind'], $job['prefix'], $job['title']]);
        self::assertSame(['size_px' => 36, 'color' => '#ffffff', 'plate' => 'none', 'position' => 'top'], $job['captions']);
        self::assertSame('Ouvrez la facture.', $job['sample']);
        $files = ['p1_title.png', 'p1_caption.png'];
        foreach ($this->json($this->call("/jobs/$id/uploads", ['files' => $files]))['urls'] as $url) {
            (new Client())->put($url, ['body' => CompanyLogoTest::image('png', 640, 360)]);
        }
        self::assertSame(422, $this->call("/jobs/$id/complete", ['files' => ['p2_title.png']])->getStatusCode(), 'only the names of this preview');
        self::assertSame(200, $this->call("/jobs/$id/complete", ['files' => $files])->getStatusCode());

        $view = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id", $this->c->creator))['data'];
        self::assertSame('ready', $view['retouch']['status']);
        self::assertNotNull($view['retouch']['title_url']);
        self::assertNotNull($view['retouch']['caption_url']);
        self::assertSame('Prise en main de Word', $view['guide']['title'], 'the title of the tutorial everywhere');
        self::assertSame(['small', 'top', true, 36], [$view['captions']['size'], $view['captions']['position'], $view['captions']['burned'], $view['captions']['size_px']]);
        self::assertNotNull($view['subtitles_url'], 'the filmed video has no subtitles burned in yet');

        // The montage, on the click of its card: step 2 out, the voice slower, its sentences burned in.
        $this->tool('mount_video');
        array_push($this->openAi->answers, self::sound(2000), self::sound(4000), self::sound(1500));
        $job = $this->json($this->call('/jobs/next'));
        self::assertSame('montage', $job['kind']);
        self::assertSame([1], array_column($job['chapters'], 'step'));
        self::assertSame(['introduction', 'step', 'conclusion'], array_column($job['tracks'], 'part'), 'no voice for the step taken out');
        self::assertSame('Ouvrez la facture. Puis cliquez sur Nouvelle.', $job['tracks'][1]['text']);
        self::assertSame([0.9, 36, 'Prise en main de Word'], [$job['tempo'], $job['captions']['size_px'], $job['title']]);

        $made = $this->made($asset, 'm1_', [
            'duration_ms' => 12_000,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 12_000]],
            'placements' => [['part' => 'step', 'step' => 1, 'start_ms' => 300, 'duration_ms' => 4000]],
        ]);
        self::assertSame(200, $made->getStatusCode(), (string) $made->getBody());
        $view = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id", $this->c->creator))['data'];
        self::assertNull($view['subtitles_url'], 'burned into the image: the player draws none');

        // Put back, the step has its voice again at the next montage.
        $this->tool('edit_video', ['restore_steps' => [2]]);
        self::assertSame([1, 2], $this->tool('get_job_status')['voice_over']['steps']);
    }

    /**
     * Retouches of 23/11, PR 2: the picture retouched in OpenScreen by the workstation that filmed, never another one.
     * The video it sends back keeps the voice-over and the retouches of the former one, and costs no filmed minute.
     */
    public function testTheWorkstationThatFilmedRetouchesTheProject(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        $this->fakeVoices($this->openAi);
        $this->tool('edit_video', ['voice' => 'nova', 'texts' => [['part' => 'step', 'step' => 1, 'text' => 'Cliquez sur Nouvelle.']]]);
        self::assertStringContainsString("n'est pas filmé", $this->tool('retouch_in_openscreen', ['ops' => [['kind' => 'clear']]], fails: true)['error'], 'the film still runs');
        $this->agent('PATCH', "/api/agent/runs/{$this->recording}", $this->filmedBy, ['status' => 'succeeded']);

        foreach ([
            [['ops' => [['kind' => 'arrow', 'step' => 9, 'target' => 'le bouton']]], "n'a pas d'étape 9"],
            [['ops' => [['kind' => 'arrow', 'step' => 1]]], 'target est un texte'],
            [['ops' => [['kind' => 'zoom', 'step' => 1, 'depth' => 9]]], 'depth va de 0'],
            [['ops' => [['kind' => 'look']]], 'Un look change au moins'],
            [['ops' => [['kind' => 'cut']]], 'kind vaut text'],
        ] as [$input, $why]) {
            self::assertStringContainsString($why, $this->tool('retouch_in_openscreen', $input, fails: true)['error']);
        }
        $ops = [
            ['kind' => 'arrow', 'step' => 1, 'target' => 'le bouton Nouvelle facture', 'color' => '#FF0000', 'text' => 'ignoré'],
            ['kind' => 'blur', 'target' => "l'adresse e-mail"],
            ['kind' => 'text', 'step' => 2, 'text' => 'Saisissez le client', 'place' => 'top'],
            ['kind' => 'look', 'padding' => 8, 'frame' => 'laptop'],
        ];
        self::assertSame(4, $this->tool('retouch_in_openscreen', ['ops' => $ops])['queued']);
        self::assertStringContainsString('déjà en cours', $this->tool('retouch_in_openscreen', ['ops' => $ops], fails: true)['error']);

        // Another workstation of the creator skips it; the one that filmed takes it, with what to do.
        $other = $this->paired(null, 'Autre poste')['token'];
        self::assertSame(204, $this->agent('GET', '/api/agent/requests/next', $other)->getStatusCode());
        $requestId = (string) $asset->getTrainingRequest()->getId();
        self::assertSame(409, $this->agent('POST', '/api/agent/runs', $other, ['request_id' => $requestId])->getStatusCode());
        self::assertSame($requestId, $this->json($this->agent('GET', '/api/agent/requests/next', $this->filmedBy))['id']);
        $run = $this->json($this->agent('POST', '/api/agent/runs', $this->filmedBy, ['request_id' => $requestId]));
        self::assertSame('retouch', $run['kind']);
        self::assertEquals(['kind' => 'arrow', 'step' => 1, 'target' => 'le bouton Nouvelle facture', 'color' => '#ff0000'], $run['request']['retouch']['ops'][0], 'only its own fields, in any order');
        self::assertEquals(['kind' => 'blur', 'step' => null, 'target' => "l'adresse e-mail", 'style' => 'blur'], $run['request']['retouch']['ops'][1]);
        self::assertSame([[1, 0, 4000], [2, 4000, 9000]], array_map(static fn(array $c): array => [$c['step'], $c['start_ms'], $c['end_ms']], $run['request']['retouch']['chapters']));
        self::assertSame(9000, $run['request']['retouch']['duration_ms']);
        self::assertSame('retouching', $this->connection()->fetchOne('SELECT status FROM training_request WHERE id = ?', [(new Id($requestId))->getValue()->getBytes()]));

        // The video retouched: the voice-over and its corrections come with it.
        $upload = $this->json($this->agent('POST', "/api/agent/runs/{$run['id']}/video", $this->filmedBy, [
            'size' => 9, 'sha256' => hash('sha256', 'retouchee'), 'duration_ms' => 9000,
            'chapters' => $run['request']['retouch']['chapters'],
        ]));
        $this->em()->clear();
        $retouched = $this->em()->find(MediaAssetEntity::class, new Id($upload['asset_id']));
        self::assertNotNull($retouched);
        self::assertSame('nova', $retouched->getNarration()['edits']['voice']);
        self::assertSame('Cliquez sur Nouvelle.', $retouched->getNarration()['edits']['texts']['step:1']);
        self::assertArrayNotHasKey('openscreen', $retouched->getNarration());

        $this->agent('PATCH', "/api/agent/runs/{$run['id']}", $this->filmedBy, ['status' => 'succeeded']);
        self::assertSame('completed', $this->connection()->fetchOne('SELECT status FROM training_request WHERE id = ?', [(new Id($requestId))->getValue()->getBytes()]));
        self::assertContains('La retouche est faite sur le poste : la vidéo retouchée arrive, avec sa voix off.', $this->notes(), json_encode($this->notes(), JSON_UNESCAPED_UNICODE));
    }

    /** Seen by voice on 10/11: a filmed request said « l'agent travaille » to a correction, and the model waited for nothing. */
    public function testAFilmedRequestSaysItIsFinishedNotBusy(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        // Filmed and closed, as the request of the founder's thread.
        $this->connection()->executeStatement("UPDATE training_request SET status = 'completed' WHERE id = ?", [$asset->getTrainingRequest()->getId()->getValue()->getBytes()]);
        $result = $this->tool('update_scenario', ['steps' => [['action' => 'left_click', 'cible' => 'Nouvelle facture']]], fails: true);
        $error = $result['error'];
        self::assertStringContainsString('Cette demande est terminée', $error);
        self::assertStringContainsString('edit_video', $error, 'the way to correct the video');
        self::assertStringNotContainsString("L'agent travaille", $error);
        // The card shows the creator a plain sentence: the names of the tools are for the model only.
        self::assertSame('Cette demande est terminée : son scénario ne change plus.', $result['shown']);
    }

    public function testASecondRequestInAThreadIsRefusedPlainly(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $this->ready();
        $result = $this->tool('create_training_request', ['prompt' => 'Créer une facture', 'software' => 'word'], fails: true);
        self::assertSame('Ce fil a déjà une production en cours.', $result['shown']);
        self::assertStringContainsString('get_job_status', $result['error'], 'the model is told what to do next');
    }

    /**
     * A tool of the conversation, called as Claude would.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function tool(string $name, array $input = [], ?UserEntity $as = null, bool $fails = false): array
    {
        $this->em()->clear();
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread)) ?? throw new RuntimeException('no thread');
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId()) ?? throw new RuntimeException('no user');
        [$result, $failed] = $this->service(ConversationToolbox::class)->call($name, $conversation, $user, $input);
        $this->em()->flush();
        self::assertSame($fails, $failed, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result;
    }

    public function testAMontageIsCheckedLikeAVideo(): void
    {
        $this->fakeVoices($this->openAi);
        $asset = $this->ready();
        array_push($this->openAi->answers, self::sound(2000), self::sound(4000), self::sound(1000), self::sound(1500));
        $this->call('/jobs/next');
        foreach ([
            ['chapters' => [['step' => 9, 'start_ms' => 0, 'end_ms' => 100]]],
            ['chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 99_999]]],
            ['placements' => [['part' => 'chanson', 'start_ms' => 0, 'duration_ms' => 100]]],
            ['placements' => [['part' => 'step', 'step' => 1, 'start_ms' => 0, 'duration_ms' => 99_999]]],
        ] as $wrong) {
            $response = $this->made($asset, 'm1_', $wrong + ['duration_ms' => 16_000, 'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 16_000]], 'placements' => []]);
            self::assertSame(422, $response->getStatusCode(), json_encode($wrong));
        }
        self::assertSame(MediaAssetEntity::MONTAGE_PENDING, $this->row($asset)['montage']);
    }

    public function testWithoutAVoiceTheVideoStaysAsFilmed(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        self::assertNull($this->row($asset)['montage']);
        // No montage: the staged guide comes at once, without any voice.
        self::assertSame('render', $this->json($this->call('/jobs/next'))['kind']);
        self::assertSame([], $this->openAi->requests);
    }

    public function testAVoiceThatKeepsFailingLeavesTheVideoPlayable(): void
    {
        $this->fakeVoices($this->openAi);
        $asset = $this->ready();
        for ($try = 1; $try <= MediaJobs::MAX_ATTEMPTS; $try++) {
            $this->openAi->answers[] = new RuntimeException('OpenAI down');
            self::assertSame(204, $this->call('/jobs/next')->getStatusCode(), "try $try: nothing to mount without the voice");
            // Retried at once, as a failed try is.
        }
        $row = $this->row($asset);
        self::assertSame([MediaAssetEntity::READY, MediaAssetEntity::MONTAGE_FAILED], [$row['status'], $row['montage']]);
        $view = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}", $this->c->creator))['data'];
        self::assertNotNull($view['master_url'], 'still playable');
        $notes = $this->notes();
        self::assertStringStartsWith("La voix off n'a pas pu être ajoutée : Ce service est momentanément indisponible.", end($notes));
        self::assertStringNotContainsString('OpenAI', end($notes) . $view['progress']['reason'], 'a supplier is never named to a company');
        self::assertSame('montage_failed', $view['progress']['phase']);
    }

    public function testAnotherCompanyFindsNoMontage(): void
    {
        $this->fakeVoices($this->openAi);
        $asset = $this->ready();
        $other = $this->company('autre');
        foreach (['', '/subtitles', '/hls/master', '/key'] as $part) {
            $status = $this->request('GET', "/api/workspaces/{$other->id()}/media/{$asset->getId()}$part", $other->owner)->getStatusCode();
            self::assertSame(404, $status, $part);
        }
    }

    /**
     * The staged guide (retours d'essai du 10/11): the worker gets signed pages to render with Chromium and the
     * animations to make; only what it rendered is kept, and served in place of the guide the platform draws.
     */
    public function testTheGuideIsRenderedFromSignedPages(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        $id = (string) $asset->getId();
        $job = $this->json($this->call('/jobs/next'));
        self::assertSame(['render', 'r1_', 1], [$job['kind'], $job['prefix'], $job['version']]);
        $names = array_column($job['pages'], 'name');
        foreach (['r1_guide.pdf', 'r1_slides.pdf', 'r1_mask.png', 'r1_step_1.png', 'r1_background_2.png'] as $name) {
            self::assertContains($name, $names);
        }
        self::assertSame(['r1_clip_1.mp4', 'r1_clip_2.mp4'], array_column($job['clips'], 'name'));
        self::assertSame([0, 4000], [$job['clips'][0]['start_ms'], $job['clips'][1]['start_ms']], 'from the filmed video');
        self::assertContains('app', $job['hosts']);

        // A page opens only by its signed link: the guide, its steps, its text.
        $guide = $job['pages'][0]['path'];
        $page = $this->request('GET', $guide, null);
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString('Saisir une facture', $html);
        self::assertStringContainsString('Ouvrez la facture. Puis cliquez sur Nouvelle.', $html);
        self::assertStringContainsString("default-src 'none'", $page->getHeaderLine('Content-Security-Policy'));
        self::assertSame(404, $this->request('GET', substr($guide, 0, -4) . '0000', null)->getStatusCode(), 'a signature changed');
        self::assertSame(404, $this->request('GET', str_replace('/guide?', '/slides?', $guide), null)->getStatusCode(), 'the signature of another page');
        self::assertSame(404, $this->request('GET', explode('?', $guide)[0], null)->getStatusCode(), 'no signature');

        // Only names of this rendering, in the storage.
        self::assertSame(422, $this->call("/jobs/$id/complete", ['files' => ['r2_guide.pdf']])->getStatusCode());
        self::assertSame(422, $this->call("/jobs/$id/complete", ['files' => ['r1_guide.pdf']])->getStatusCode(), 'not in the storage');
        $files = ['r1_guide.pdf' => '%PDF-1.7 rendu', 'r1_slides.pdf' => '%PDF-1.7 diapos', 'r1_step_1.png' => 'png', 'r1_clip_1.mp4' => 'mp4'];
        $urls = $this->json($this->call("/jobs/$id/uploads", ['files' => array_keys($files)]))['urls'];
        foreach ($files as $name => $body) {
            (new Client())->put($urls[$name], ['body' => $body]);
        }
        self::assertSame(200, $this->call("/jobs/$id/complete", ['files' => array_keys($files)])->getStatusCode());
        self::assertSame('ready', $this->connection()->fetchOne('SELECT render FROM media_asset'));

        $base = "/api/workspaces/{$this->c->id()}/media/{$id}";
        self::assertSame(1, $this->json($this->request('GET', $base, $this->c->creator))['data']['presentation']['version']);
        self::assertSame('%PDF-1.7 rendu', (string) $this->request('GET', "$base/guide", $this->c->creator)->getBody(), 'the rendered guide');
        self::assertSame('%PDF-1.7 diapos', (string) $this->request('GET', "$base/slides", $this->c->creator)->getBody());
        $zip = $this->request('GET', "$base/steps", $this->c->creator);
        self::assertSame(['application/zip', 'attachment; filename="captures.zip"'], [$zip->getHeaderLine('Content-Type'), $zip->getHeaderLine('Content-Disposition')]);
        $path = (string) tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($path, (string) $zip->getBody());
        $archive = new \ZipArchive();
        $archive->open($path);
        self::assertSame('png', $archive->getFromName('etape-01.png'));
        $archive->close();
        unlink($path);
        self::assertSame(200, $this->request('GET', "$base/clips", $this->c->creator)->getStatusCode());
        $view = $this->json($this->request('GET', $base, $this->c->creator))['data']['presentation'];
        self::assertSame(['ready', "$base/slides", "$base/steps"], [$view['render'], $view['exports']['slides'], $view['exports']['steps']]);
        self::assertContains($this->request('GET', "$base/slides", $this->c->learner)->getStatusCode(), [403, 404], 'a learner cannot download creator-only slides');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id/slides", $this->company('autre')->owner)->getStatusCode());
    }

    public function testTheCreatorChangesALayoutAndTheGuideIsRenderedAgain(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready();
        $base = "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}";
        $this->connection()->executeStatement("UPDATE media_asset SET render = 'ready'");

        $changed = $this->request('PUT', "$base/layouts", $this->c->creator, ['layouts' => ['1' => 'sequence']]);
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        self::assertSame(['kind' => 'sequence', 'group' => [1, 2]], $this->json($changed)['layouts']['1'], 'the click, then its typing, together');
        self::assertSame('pending', $this->connection()->fetchOne('SELECT render FROM media_asset'), 'rendered again');
        $back = $this->json($this->request('PUT', "$base/layouts", $this->c->creator, ['layouts' => ['1' => 'auto']]));
        self::assertSame(['kind' => 'full'], $back['layouts']['1']);
        foreach ([['1' => 'paillettes'], ['9' => 'full'], []] as $wrong) {
            self::assertSame(400, $this->request('PUT', "$base/layouts", $this->c->creator, ['layouts' => $wrong])->getStatusCode(), json_encode($wrong) ?: '');
        }
        self::assertSame(404, $this->request('PUT', "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}/layouts", $this->company('autre')->owner, ['layouts' => ['1' => 'full']])->getStatusCode());

        // The very page the worker renders, for the canvas: inside this application's frames only.
        $preview = $this->request('GET', "$base/preview/step-1", $this->c->creator);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('class="scene', (string) $preview->getBody());
        self::assertStringContainsString("frame-ancestors 'self'", $preview->getHeaderLine('Content-Security-Policy'));
        self::assertSame(404, $this->request('GET', "$base/preview/autre-chose", $this->c->creator)->getStatusCode());
    }

    public function testTheStyleIsTheCompanysAndRendersItsGuidesAgain(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $this->ready();
        $this->connection()->executeStatement("UPDATE media_asset SET render = 'ready'");
        $path = "/api/workspaces/{$this->c->id()}/guide-theme";

        self::assertSame('auto', $this->json($this->request('GET', $path, $this->c->creator))['theme']['background']);
        self::assertSame(403, $this->request('PUT', $path, $this->c->creator, ['theme' => ['background' => 'ocean']])->getStatusCode(), 'a creator does not set the style');
        self::assertSame(400, $this->request('PUT', $path, $this->c->owner, ['theme' => ['color' => 'rouge']])->getStatusCode());
        $saved = $this->request('PUT', $path, $this->c->owner, ['theme' => ['background' => 'ocean', 'corners' => 'round', 'shadow' => 'strong']]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(['ocean', 'round'], [$this->json($saved)['theme']['background'], $this->json($saved)['theme']['corners']]);
        self::assertSame('pending', $this->connection()->fetchOne('SELECT render FROM media_asset'), 'its guides follow');

        $preview = $this->request('GET', $path . '/preview?theme=' . rawurlencode('{"background":"aurore"}'), $this->c->owner);
        self::assertSame(200, $preview->getStatusCode());
        self::assertStringContainsString('#e0607e', (string) $preview->getBody(), 'the style being chosen, not yet saved');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$this->c->id()}/guide-theme", $this->company('autre')->owner)->getStatusCode());
    }

    /**
     * What the workstation captured (PR 46): the screen before and after a step, the point clicked. A capture that
     * never comes holds nothing back; the guide shows the point with a magnifier.
     */
    public function testTheCapturesOfTheWorkstationStageTheGuide(): void
    {
        $this->fakeVoices($this->openAi, configured: false);
        $asset = $this->ready(captures: true);
        self::assertEquals(['point' => [0.5, 0.25], 'change' => 0.05, 'before' => 'avant_1.jpg', 'after' => 'apres_1.jpg'], $asset->getSteps()['1'] ?? null);
        self::assertArrayNotHasKey('point', $asset->getSteps()['2'] ?? [], 'a typing has no point');

        $base = "/api/workspaces/{$this->c->id()}/media/{$asset->getId()}";
        $view = $this->json($this->request('GET', $base, $this->c->creator))['data']['presentation'];
        self::assertSame('zoom', $view['layouts']['1']['kind'], 'a click with its point: a magnifier');
        $html = (string) $this->request('GET', "$base/preview/step-1", $this->c->creator)->getBody();
        self::assertStringContainsString('class="loupe"', $html);
        self::assertStringContainsString('avant_1.jpg', $html, 'the clean capture, not the frame of the video');
    }

    /** A filmed video of two steps, sent, then prepared by the worker as in lot 4. */
    private function ready(bool $captures = false, bool $written = true): MediaAssetEntity
    {
        $agent = $this->paired()['token'];
        $requestId = $this->trainingRequest();
        // The thread of the request, where the platform writes what happens.
        $thread = new ConversationEntity(
            $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId()) ?? throw new RuntimeException('no workspace'),
            $this->em()->find(UserEntity::class, $this->c->creator->getId()) ?? throw new RuntimeException('no creator'),
        );
        $thread->attach($this->em()->find(TrainingRequestEntity::class, new Id($requestId)));
        $this->em()->persist($thread);
        $this->em()->flush();
        $this->thread = (string) $thread->getId();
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
        $announce = [
            'size' => 6, 'sha256' => hash('sha256', 'source'), 'duration_ms' => 9000,
            'chapters' => [['step' => 1, 'start_ms' => 0, 'end_ms' => 4000, 'click_ms' => 1500], ['step' => 2, 'start_ms' => 4000, 'end_ms' => 9000]],
        ];
        if ($captures) {
            $bad = $this->agent('POST', "/api/agent/runs/$recording/video", $agent, $announce + ['captures' => ['../ailleurs.jpg']]);
            self::assertSame(422, $bad->getStatusCode(), 'a capture is named as a file of the video');
            $announce['chapters'][0] += ['point' => [0.5, 0.25], 'ecart' => 0.05, 'avant' => 'avant_1.jpg', 'apres' => 'apres_1.jpg'];
            $announce['chapters'][1] += ['point' => [7, 7], 'ecart' => 0.6, 'avant' => 'avant_2.jpg', 'apres' => 'pas_annoncee.jpg'];
            $announce['captures'] = ['avant_1.jpg', 'apres_1.jpg', 'avant_2.jpg'];
        }
        [$this->filmedBy, $this->recording] = [$agent, $recording];
        $upload = $this->json($this->agent('POST', "/api/agent/runs/$recording/video", $agent, $announce));
        (new Client())->put($upload['parts'][0]['url'], ['body' => 'source']);
        if ($captures) {
            self::assertSame(['avant_1.jpg', 'apres_1.jpg', 'avant_2.jpg'], array_column($upload['captures'], 'name'), 'only what was announced');
            (new Client())->put($upload['captures'][0]['url'], ['body' => CompanyLogoTest::image('jpeg', 640, 360), 'headers' => ['Content-Type' => 'application/octet-stream']]);
            $again = $this->json($this->agent('GET', "/api/agent/runs/$recording/video", $agent));
            self::assertSame(['apres_1.jpg', 'avant_2.jpg'], array_column($again['captures'], 'name'), 'only those not received');
        }
        $this->agent('POST', "/api/agent/runs/$recording/video/complete", $agent);

        $asset = $this->em()->find(MediaAssetEntity::class, new Id($upload['asset_id']));
        self::assertNotNull($asset);
        $scenario = $asset->getScenario();
        self::assertNotNull($scenario);
        $text = $scenario->getScenario();
        $text['introduction'] = 'Voici comment **saisir** une facture.';
        if ($written) {
            $text['conclusion'] = 'La facture est enregistrée.';
            $text['etapes'][0]['commentaire'] = 'Ouvrez la facture. Puis cliquez sur Nouvelle.';
            $text['etapes'][1]['commentaire'] = 'Saisissez le client.';
        }
        $scenario->rewrite($text);
        $this->em()->flush();

        $job = $this->json($this->call('/jobs/next'));
        self::assertArrayNotHasKey('kind', $job, 'first the filmed video, as in lot 4');
        $done = $this->made($asset, '', ['duration_ms' => 9000]);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        $this->em()->clear();

        return $this->em()->find(MediaAssetEntity::class, $asset->getId()) ?? throw new RuntimeException('no asset');
    }

    /**
     * The worker writes a playlist and an image of each step for the guide
     * under its prefix, then gives its result.
     *
     * @param array<string,mixed> $extra
     */
    private function made(MediaAssetEntity $asset, string $prefix, array $extra): ResponseInterface
    {
        $id = (string) $asset->getId();
        $files = ["{$prefix}720p.m3u8", "{$prefix}guide_1.jpg", "{$prefix}guide_2.jpg"];
        $urls = $this->json($this->call("/jobs/$id/uploads", ['files' => $files]))['urls'];
        (new Client())->put($urls["{$prefix}720p.m3u8"], ['body' => "#EXTM3U\n#EXT-X-ENDLIST\n"]);
        foreach ([1, 2] as $step) {
            (new Client())->put($urls["{$prefix}guide_{$step}.jpg"], ['body' => CompanyLogoTest::image('jpeg', 640, 360)]);
        }

        return $this->call("/jobs/$id/complete", $extra + [
            'renditions' => [['playlist' => "{$prefix}720p.m3u8", 'height' => 720, 'width' => 1280, 'bandwidth' => 800_000]],
            'poster' => null, 'thumbnails' => [], 'key' => base64_encode(random_bytes(16)),
            'guide' => ['1' => "{$prefix}guide_1.jpg", '2' => "{$prefix}guide_2.jpg", '3' => '../ailleurs.jpg'],
        ]);
    }

    /** @param array<string,mixed> $body */
    private function call(string $path, array $body = []): ResponseInterface
    {
        return $this->request('POST', "/api/media-worker$path", null, $body === [] ? '{}' : $body, ['Authorization' => "Bearer {$this->worker}"]);
    }

    /** @return array<string,mixed> */
    private function row(MediaAssetEntity $asset): array
    {
        return $this->connection()->fetchAssociative('SELECT status, montage FROM media_asset WHERE id = ?', [$asset->getId()->getValue()->getBytes()]) ?: [];
    }

    /** @return list<string> What the platform wrote in the thread about the video and its voice, oldest first. */
    private function notes(): array
    {
        $texts = array_map(
            fn(string $data): string => json_decode($data, true)['text'],
            $this->connection()->fetchFirstColumn(
                "SELECT data FROM conversation_event WHERE type = 'note' AND conversation_id = UNHEX(?) ORDER BY seq",
                [str_replace('-', '', $this->thread)],
            ),
        );

        return array_values(array_filter($texts, static fn(string $t): bool => preg_match('/^La (vidéo|voix|retouche)/u', $t) === 1));
    }

    private static function sound(int $ms): Response
    {
        return new Response\TextResponse(Speech::fromPcm(str_repeat("\0\0", 24 * $ms), 24000)->wav, 200);
    }
}
