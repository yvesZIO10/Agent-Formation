<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Adbar\Dot;
use Agent\Application\FilmJobs;
use Agent\Infrastructure\FilmStudioHeartbeat;
use Option\Application\Commands\SaveOptionCommand;
use Option\Infrastructure\OptionResolver;
use Presentation\RequestHandlers\Admin\Api\StatusApi;
use ReflectionProperty;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Agent\Application\MediaJobs;
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\MakeFilmTool;
use Conversation\Application\Tools\Studio2dProjects;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * The film studio (film-studio/). A film is made in two times, like a filmed tutorial: the studio writes its
 * scenario, the creator reads it, has it corrected, then validates it by a button; only then is the film made,
 * sent to the storage, prepared by the media worker like any video, and played with its own subtitles.
 * The studio says where it is, a creator can give a film up, and a retouch reopens the same project.
 */
final class FilmStudioTest extends AgentTestCase
{
    private const SESSION = '11111111-2222-3333-4444-555555555555';
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $_ENV['FILM_STUDIO_TOKEN'] = str_repeat('f', 40);
    }

    /** The studio is cut off from the inner storage: every address it is given is the public one. */
    public function testTheStudioIsGivenThePublicAddressesOfTheStorage(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Film adresses');
        $em->persist($conversation);
        $em->flush();
        $this->service(MakeFilmTool::class)->call($conversation, $this->c->owner, ['title' => 'Adresses', 'brief' => 'Un film court.', 'style' => 'instruction-manual']);

        $store = $this->service(MediaStore::class);
        $public = new \ReflectionProperty(MediaStore::class, 'publicEndpoint');
        $client = new \ReflectionProperty(MediaStore::class, 'outside');
        $before = $public->getValue($store);
        $public->setValue($store, 'https://storage.outside.test');
        $client->setValue($store, null);
        try {
            $job = $this->json($this->studio('/jobs/next'));
        } finally {
            $public->setValue($store, $before);
            $client->setValue($store, null);
        }
        foreach ([...array_values($job['plan_upload_urls']), $job['upload_url'], $job['download_upload_url']] as $url) {
            self::assertSame('storage.outside.test', parse_url($url, PHP_URL_HOST));
        }
    }

    /** The scenario is a document of the canvas: its creator rewrites it there, and the studio follows their text. */
    public function testTheCreatorRewritesTheScenarioAndTheStudioFollowsIt(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Film corrigé');
        $em->persist($conversation);
        $em->flush();
        /** @var MakeFilmTool $tool */
        $tool = $this->service(MakeFilmTool::class);
        $tool->call($conversation, $this->c->owner, ['title' => 'Corrigé', 'brief' => 'Un film court.', 'style' => 'instruction-manual']);
        $id = $this->json($this->studio('/jobs/next'))['id'];
        $rewrite = fn(string $text): ResponseInterface => $this->request(
            'POST',
            "/api/workspaces/{$this->c->id()}/media/$id/film/scenario",
            $this->c->owner,
            ['text' => $text],
        );
        self::assertSame(409, $rewrite('# Trop tôt')->getStatusCode(), 'no scenario to rewrite yet');
        $plan = ['treatment' => '# Écrit par l\'atelier', 'bilan' => ['session' => self::SESSION]];
        $this->studio("/jobs/$id/plan", $plan);

        self::assertSame(409, $rewrite('  ')->getStatusCode(), 'never an empty scenario');
        self::assertSame(409, $rewrite(str_repeat('a', FilmJobs::MAX_PLAN_BYTES + 1))->getStatusCode());
        self::assertSame(200, $rewrite("# Écrit par le créateur\n\nPlan 1.")->getStatusCode());
        $saved = $this->seen($id);
        self::assertSame(['review', 2, "# Écrit par le créateur\n\nPlan 1."], [$saved['stage'], $saved['plan']['version'], $saved['plan']['text']]);
        $rewrite("# Écrit par le créateur\n\nPlan 1.");
        self::assertSame(2, $this->seen($id)['plan']['version'], 'the same text is no new version');

        // A change asked in the thread after that: the studio starts from the text of the creator, then its own counts again.
        [$conversation, $owner] = $this->again($conversation);
        $tool->call($conversation, $owner, ['title' => 'Corrigé', 'brief' => 'Ajoute un plan.', 'revise_plan' => true]);
        $revise = $this->json($this->studio('/jobs/next'));
        self::assertStringStartsWith('Ajoute un plan.', $revise['brief']);
        self::assertStringContainsString("# Écrit par le créateur\n\nPlan 1.", $revise['brief']);
        $this->studio("/jobs/$id/plan", ['treatment' => '# Récrit par l\'atelier'] + $plan);

        // Rewritten once more, then validated: the film is made from that text.
        self::assertSame(200, $rewrite('# Le dernier mot du créateur')->getStatusCode());
        self::assertSame(200, $this->decide($id, 'validate')->getStatusCode());
        self::assertSame(409, $rewrite('# Trop tard')->getStatusCode(), 'validated: the scenario no longer changes');
        $make = $this->json($this->studio('/jobs/next'));
        self::assertSame(['make', 'produce', '# Le dernier mot du créateur'], [$make['stage'], $make['mode'], $make['brief']]);
    }

    public function testAFilmIsPlannedValidatedMadePreparedThenRetouched(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $this->c->workspace->setBrandKit(['colors' => [
            ['role' => 'primary', 'hex' => '#2563EB'], ['role' => 'accent', 'hex' => '#ea580c'],
        ]]);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Film sécurité');
        $em->persist($conversation);
        $em->flush();
        /** @var MakeFilmTool $tool */
        $tool = $this->service(MakeFilmTool::class);
        $order = ['title' => 'Les trois réflexes', 'brief' => 'Un film de 45 secondes sur la sécurité en entrepôt.', 'style' => 'instruction-manual', 'duration_sec' => 45];
        // A scenario is only written: no click. Making a film again is on a click.
        self::assertNotContains('make_film', ConversationToolbox::CONFIRMED);
        self::assertFalse($tool->needsConfirmation($conversation, $order));
        self::assertTrue($tool->needsConfirmation($conversation, ['retouch' => true] + $order));
        self::assertTrue($tool->call($conversation, $this->c->owner, $order)['planning']);

        /** @var MediaJobs $media */
        $media = $this->service(MediaJobs::class);
        self::assertNull($media->next(), 'the media worker has nothing to do with a film not made yet');

        self::assertSame(404, $this->studio('/jobs/next', [], str_repeat('e', 40))->getStatusCode());
        $job = $this->json($this->studio('/jobs/next'));
        $id = $job['id'];
        self::assertSame([1, 'plan', 'first', $id, null], [$job['attempt'], $job['stage'], $job['mode'], $job['job'], $job['resume']]);
        self::assertSame('standard', $job['quality'], 'the cheaper one, unless the creator says otherwise');
        self::assertStringContainsString('sécurité en entrepôt', $job['brief']);
        self::assertStringContainsString('"primary":"#2563eb"', $job['brief']);
        self::assertStringContainsString('"accent":"#ea580c"', $job['brief']);
        // « En cours » says it from the first minute, in the colours of the company.
        $work = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/work", $this->c->owner))['data'];
        self::assertSame([(string) $conversation->getId()], array_column($work, 'id'));
        self::assertSame(['plan', true], [$work[0]['request']['video']['progress']['film']['stage'], $work[0]['request']['video']['on_brand']]);
        self::assertStringContainsString('Instruction Manual Art (dossier `instruction-manual`)', $job['brief']);
        self::assertStringContainsString('1920×1080', $job['brief']);
        self::assertSame(['plan1_1.png', 'plan1_2.png', 'plan1_3.png'], array_keys($job['plan_upload_urls']));
        self::assertSame(204, $this->studio('/jobs/next')->getStatusCode(), 'taken: another studio gets nothing');

        // The studio says where it is; a step it does not have is refused; saying nothing is still a sign of life.
        self::assertSame(200, $this->studio("/jobs/$id/progress", ['step' => 'dessin', 'detail' => 'Je dessine les <b>personnages</b>.'])->getStatusCode());
        self::assertSame(422, $this->studio("/jobs/$id/progress", ['step' => 'sieste'])->getStatusCode());
        self::assertSame(200, $this->studio("/jobs/$id/progress")->getStatusCode());
        $seen = $this->seen($id);
        self::assertSame(['plan', true, 0, 'dessin', 'Je dessine les personnages.'], [$seen['stage'], $seen['working'], $seen['ahead'], $seen['progress']['step'], $seen['progress']['detail']]);

        // The words of the scenario come before its pictures: to read at once, not to validate. Too long: left out, still a sign of life.
        self::assertNull($seen['draft']);
        self::assertNull($this->under($id)['film']['draft_at']);
        self::assertSame(200, $this->studio("/jobs/$id/progress", ['step' => 'dessin', 'treatment' => "# Les trois réflexes\n\nBrouillon."])->getStatusCode());
        self::assertSame(200, $this->studio("/jobs/$id/progress", ['step' => 'dessin', 'treatment' => str_repeat('a', FilmJobs::MAX_PLAN_BYTES + 1)])->getStatusCode());
        self::assertSame("# Les trois réflexes\n\nBrouillon.", $this->seen($id)['draft']['text']);
        self::assertIsInt($this->under($id)['film']['draft_at']);
        self::assertSame(409, $this->decide($id, 'validate')->getStatusCode(), 'words alone are not validated');

        // A drawing is asked for the film being made, and only for it: never without a prompt, never for a film not taken.
        self::assertSame(422, $this->studio("/jobs/$id/image", ['prompt' => ''])->getStatusCode());
        self::assertSame(404, $this->studio('/jobs/' . self::SESSION . '/image', ['prompt' => 'A panel.'])->getStatusCode());
        self::assertSame(404, $this->studio("/jobs/$id/image", ['prompt' => 'A panel.'], str_repeat('e', 40))->getStatusCode());

        // A company with no credit left gets no more drawings, even for a film already started: a plain 402, and
        // the drawing refused is not counted on the film.
        $em->getConnection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = 0 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
        );
        $refused = $this->studio("/jobs/$id/image", ['prompt' => 'A panel.']);
        self::assertSame(402, $refused->getStatusCode(), (string) $refused->getBody());
        self::assertSame('credits_exhausted', $this->json($refused)['code']);
        self::assertSame(0, (int) $em->getConnection()->fetchOne("SELECT COALESCE(JSON_EXTRACT(narration, '$.film.images'), 0) FROM media_asset WHERE attempts = 1"));
        $em->getConnection()->executeStatement(
            'UPDATE plan_snapshot SET creator_credits = 1000 WHERE id = ?',
            [$this->c->subscription->getPlan()->getId()->getValue()->getBytes()],
        );

        // No film without a validated scenario, and no validation of a scenario not written.
        $film = 'un film de test';
        $made = [
            'size' => strlen($film), 'sha256' => hash('sha256', $film), 'duration_ms' => 45_000,
            'subtitles' => "1\n00:00:01,000 --> 00:00:04,000\nBienvenue à l'entrepôt.\n",
            'bilan' => ['session' => self::SESSION, 'cout_usd_estime' => 5.139, 'tours' => 82, 'duree_ms' => 3_100_000],
        ];
        (new Client())->put($job['upload_url'], ['body' => $film]);
        self::assertSame(422, $this->studio("/jobs/$id/complete", $made)->getStatusCode(), 'the scenario is not validated');
        self::assertSame(409, $this->decide($id, 'validate')->getStatusCode(), 'nothing to validate yet');

        // The scenario, with the pictures of this version only, then waits for its creator: the studio takes nothing.
        (new Client())->put($job['plan_upload_urls']['plan1_1.png'], ['body' => 'une image']);
        self::assertSame(422, $this->studio("/jobs/$id/plan", ['treatment' => ''])->getStatusCode());
        $plan = ['treatment' => "# Les trois réflexes\n\n1. Les allées.", 'images' => ['plan1_1.png', 'plan1_2.png', '../source.mp4'], 'bilan' => ['session' => self::SESSION]];
        self::assertSame('review', $this->json($this->studio("/jobs/$id/plan", $plan))['stage']);
        self::assertSame(204, $this->studio('/jobs/next')->getStatusCode(), 'the scenario waits for its creator');
        self::assertSame(404, $this->studio("/jobs/$id/progress")->getStatusCode(), 'the studio no longer holds it');
        $seen = $this->seen($id);
        self::assertSame(['review', false, 1, "# Les trois réflexes\n\n1. Les allées."], [$seen['stage'], $seen['working'], $seen['plan']['version'], $seen['plan']['text']]);
        self::assertNull($seen['draft'], 'the scenario, whole, replaces its first words');
        self::assertCount(1, $seen['plan']['images'], 'only a picture of this version that is in the storage');

        // Before the click: what the scenario was debited, and the price of the making read from it.
        $em->getConnection()->executeStatement(
            "INSERT INTO credit_entry (id, workspace_id, user_id, kind, reference, amount, created_at) SELECT UUID_TO_BIN(UUID()), workspace_id, NULL, 'film', ?, ?, NOW() FROM media_asset WHERE id = UUID_TO_BIN(?)",
            [$id, -200, $id],
        );
        $price = fn(): array => $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id", $this->c->owner))['data'];
        // The length asked above reaches the price: a short film costs less beside its scenario.
        self::assertEquals([200, 341.5], [$price()['film_credits'], $price()['film_estimate']['estimated_credits']]);
        self::assertTrue($price()['film_estimate']['sufficient']);

        // The creator asks for a change, in the thread: the same conversation of the studio writes it again.
        [$conversation, $owner] = $this->again($conversation);
        self::assertTrue($tool->call($conversation, $owner, ['title' => 'Les trois réflexes', 'brief' => 'Ajoute le gilet.', 'revise_plan' => true])['planning']);
        $revise = $this->json($this->studio('/jobs/next'));
        self::assertSame([$id, 1, 'plan', 'revise', self::SESSION, 'Ajoute le gilet.'], [$revise['id'], $revise['attempt'], $revise['stage'], $revise['mode'], $revise['resume'], $revise['brief']]);
        self::assertSame(['plan2_1.png', 'plan2_2.png', 'plan2_3.png'], array_keys($revise['plan_upload_urls']));
        self::assertSame('review', $this->json($this->studio("/jobs/$id/plan", ['treatment' => '# Avec le gilet'] + $plan))['stage']);

        // A click of the creator, and only then, starts the film.
        self::assertSame(200, $this->decide($id, 'validate')->getStatusCode());
        self::assertSame(409, $this->decide($id, 'validate')->getStatusCode(), 'validated once');
        self::assertEquals([200, null], [$price()['film_credits'], $price()['film_estimate']], 'started: the debit stays said, the price to accept goes');
        $make = $this->json($this->studio('/jobs/next'));
        self::assertSame([$id, 1, 'make', 'produce', self::SESSION, ''], [$make['id'], $make['attempt'], $make['stage'], $make['mode'], $make['resume'], $make['brief']]);

        // The thread and the canvas are told the same: the furthest step reached, never a step back, and nothing before the studio speaks.
        self::assertNull($this->under($id)['film']['reached'], 'what the scenario went through is not a step of the film');
        self::assertSame(200, $this->studio("/jobs/$id/progress", ['step' => 'rendu', 'detail' => '1 240 images sur 2 400'])->getStatusCode());
        self::assertSame(200, $this->studio("/jobs/$id/progress", ['step' => 'dessin', 'detail' => 'Une image reprise'])->getStatusCode());
        $under = $this->under($id);
        self::assertSame(['film', false, 'make', 'rendu', 'dessin', 'Une image reprise'], [$under['phase'], $under['waiting'], $under['film']['stage'], $under['film']['reached'], $under['film']['step'], $under['film']['detail']]);
        self::assertIsInt($under['since']);

        // Its latest drawings are seen in the thread, small, without losing what the studio said meanwhile.
        $keep = new \ReflectionMethod(FilmJobs::class, 'keepDrawing');
        ob_start();
        imagepng(imagecreatetruecolor(1280, 720));
        $drawing = (string) ob_get_clean();
        foreach ([1, 2, 3, 4] as $number) {
            $this->scope()->global(fn() => $keep->invoke($this->service(FilmJobs::class), $this->em()->getRepository(MediaAssetEntity::class)->findOneBy(['attempts' => 1]), $drawing, $number));
        }
        $under = $this->under($id);
        self::assertSame(['rendu', 3], [$under['film']['reached'], count($under['film']['pictures'])]);
        self::assertStringContainsString('drawing_4.jpg', $under['film']['pictures'][2]);
        $small = getimagesizefromstring((string) (new Client())->get($under['film']['pictures'][2])->getBody());
        self::assertSame([640, 360], [$small[0], $small[1]]);
        (new Client())->put($make['upload_url'], ['body' => $film]);
        (new Client())->put($make['download_upload_url'], ['body' => $film]);
        self::assertSame(422, $this->studio("/jobs/$id/complete", ['size' => 3] + $made)->getStatusCode(), 'the film must be whole in the storage');
        self::assertSame('processing', $this->json($this->studio("/jobs/$id/complete", $made))['status']);
        self::assertSame(404, $this->studio("/jobs/$id/complete", $made)->getStatusCode(), 'sent once');

        // The media worker prepares it from its MP4, like a filmed video: never as a 2D lesson to render.
        $prepare = $media->next();
        self::assertSame($id, $prepare['id'] ?? null);
        self::assertArrayNotHasKey('kind', $prepare);
        self::assertSame($film, (string) (new Client())->get($prepare['source_url'])->getBody());
        $asset = $media->find($id);
        (new Client())->put($media->uploads($asset, ['720p.m3u8'])['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-ENDLIST\n"]);
        $media->complete($asset, ['duration_ms' => 45_000, 'key' => base64_encode(random_bytes(16)),
            'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 900_000]]]);
        self::assertSame(MediaAssetEntity::READY, $asset->getStatus());

        /** @var MediaPlayback $playback */
        $playback = $this->service(MediaPlayback::class);
        $view = $playback->view($asset, '/x');
        self::assertSame([true, null, '/x/download'], [$view['is_film'], $view['film'], $view['download_url']], 'finished: it plays and can be exported');
        self::assertStringContainsString("00:00:01.000 --> 00:00:04.000\nBienvenue à l'entrepôt.", $playback->subtitles($asset));
        self::assertSame(5.14, $asset->getNarration()['film']['cost_usd']);

        // Change the kit after delivery. The agreed palette stays with both the copy and the retouch.
        [$conversation] = $this->again($conversation);
        $conversation->getWorkspace()->setBrandKit(['colors' => [['role' => 'primary', 'hex' => '#ff0000']]]);
        $this->service(EntityManagerInterface::class)->flush();

        // The colour copy is opt-in and independent from playback, payment and the regular studio queue.
        $mediaPath = "/api/workspaces/{$this->c->id()}/media/$id";
        $rgb = fn() => $this->request('POST', "$mediaPath/film/rgb", $this->c->owner, '{}');
        self::assertSame('queued', $this->json($rgb())['data']['rgb_export']['status']);
        self::assertSame('queued', $this->json($rgb())['data']['rgb_export']['status']);
        self::assertSame(204, $this->studio('/jobs/next')->getStatusCode());
        $colorJob = $this->json($this->studio('/jobs/next', ['rgb' => true]));
        self::assertSame('rgb', $colorJob['stage']);
        self::assertArrayNotHasKey('api_key', $colorJob);
        self::assertEqualsCanonicalizing(['#2563eb', '#ea580c'], $colorJob['palette']);
        self::assertSame($film, (string) (new Client())->get($colorJob['source_url'])->getBody());
        self::assertSame('encoding', $this->json($rgb())['data']['rgb_export']['status']);
        $end = ['stage' => 'rgb', 'attempt' => 1, 'bytes' => 4, 'frames' => 25, 'together' => 0, 'pixels' => ['#2563eb' => 2048]];
        self::assertSame(422, $this->studio("/jobs/$id/complete", $end)->getStatusCode());
        self::assertSame(200, $this->studio("/jobs/$id/fail", $end)->getStatusCode());
        self::assertSame('queued', $this->json($rgb())['data']['rgb_export']['status']);
        $colorJob = $this->json($this->studio('/jobs/next', ['rgb' => true]));
        self::assertSame(2, $colorJob['attempt']);
        self::assertSame(200, $this->studio("/jobs/$id/fail", ['attempt' => 2, 'interrupted' => true] + $end)->getStatusCode());
        $colorJob = $this->json($this->studio('/jobs/next', ['rgb' => true]));
        self::assertSame(3, $colorJob['attempt'], 'a restarted studio can reclaim the export immediately');
        (new Client())->put($colorJob['upload_url'], ['body' => 'webm']);
        self::assertSame(404, $this->studio("/jobs/$id/complete", $end)->getStatusCode());
        self::assertSame(200, $this->studio("/jobs/$id/complete", ['attempt' => 3] + $end)->getStatusCode());
        $readyRgb = $this->json($rgb())['data']['rgb_export'];
        self::assertSame('ready', $readyRgb['status']);
        self::assertSame([25, 0], [$readyRgb['frames'], $readyRgb['together']]);
        self::assertSame(2048, $readyRgb['pixels']['#2563eb']);
        $dl = $this->request('GET', $readyRgb['url'], $this->c->owner);
        self::assertSame(200, $dl->getStatusCode());
        $readDownload = static function ($response): string {
            ob_start();
            try {
                echo $response->getBody();
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        self::assertSame('webm', $readDownload($dl));
        self::assertSame('attachment; filename="film-rvb.webm"', $dl->getHeaderLine('Content-Disposition'));
        self::assertFalse($dl->hasHeader('Location'));
        $partial = $this->request('GET', $readyRgb['url'], $this->c->owner, [], ['Range' => 'bytes=1-2']);
        self::assertSame(206, $partial->getStatusCode());
        self::assertSame('eb', $readDownload($partial));
        self::assertSame('bytes 1-2/4', $partial->getHeaderLine('Content-Range'));
        self::assertSame(403, $this->request('GET', $readyRgb['url'], $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', "$mediaPath/film/rgb", $this->c->learner, '{}')->getStatusCode());
        self::assertSame($film, (string) $this->request('GET', "$mediaPath/download", $this->c->owner)->getBody());

        // A retouch goes straight to the making, in the same project and the same conversation of the studio.
        [$conversation, $owner] = $this->again($conversation);
        self::assertTrue($tool->call($conversation, $owner, ['title' => 'Les trois réflexes', 'brief' => 'Ralentis la fin.', 'retouch' => true])['making']);
        $retouch = $this->json($this->studio('/jobs/next'));
        $revision = $this->service(EntityManagerInterface::class)->find(MediaAssetEntity::class, new Id($retouch['id']));
        self::assertSame('#2563eb', $revision->getNarration()['film']['palette']['primary']);
        self::assertNotSame($id, $retouch['id'], 'the film before stays until the new one is ready');
        self::assertSame([$id, self::SESSION, 'make', 'retouch', 'Ralentis la fin.'], [$retouch['job'], $retouch['resume'], $retouch['stage'], $retouch['mode'], $retouch['brief']]);
        // The studio was restarted in the middle: the try is given back uncounted, and taken again at once.
        self::assertSame('uploading', $this->json($this->studio("/jobs/{$retouch['id']}/fail", ['reason' => 'atelier redémarré', 'interrupted' => true]))['status']);
        self::assertSame(1, $this->json($this->studio('/jobs/next'))['attempt'], 'an interrupted try is not counted');
        self::assertSame('uploading', $this->json($this->studio("/jobs/{$retouch['id']}/fail", ['reason' => 'essai']))['status'], 'a second try comes');
        self::assertSame(2, $this->json($this->studio('/jobs/next'))['attempt']);
        self::assertSame('failed', $this->json($this->studio("/jobs/{$retouch['id']}/fail", ['reason' => 'essai']))['status'], 'two tries, not more');
    }

    public function testFilmsWaitInAQueueAndACreatorGivesOneUp(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        /** @var MakeFilmTool $tool */
        $tool = $this->service(MakeFilmTool::class);
        $ask = function (string $title) use ($em, $tool): void {
            $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, $title);
            $em->persist($conversation);
            $em->flush();
            $tool->call($conversation, $this->c->owner, ['title' => $title, 'brief' => "Un film sur $title."]);
        };
        // Several films of a company wait in line; beyond three unfinished, the next is refused.
        $ask('un');
        $ask('deux');
        $ask('trois');
        try {
            $ask('quatre');
            self::fail('three unfinished films at most for a company');
        } catch (RuntimeException $full) {
            self::assertStringContainsString('3 films', $full->getMessage());
        }
        $first = $this->json($this->studio('/jobs/next'));
        $waiting = $em->getConnection()->fetchFirstColumn('SELECT id FROM media_asset WHERE attempts = 0');
        self::assertCount(2, $waiting);
        foreach ($waiting as $bytes) {
            self::assertGreaterThanOrEqual(1, $this->seen(Uuid::fromBytes((string) $bytes)->toString())['ahead'], 'the film the studio holds is ahead of those that wait');
        }

        // The creator gives up the film the studio holds: the studio learns it at its next sign of life, and stops.
        self::assertSame(200, $this->decide($first['id'], 'cancel')->getStatusCode());
        self::assertSame(404, $this->studio("/jobs/{$first['id']}/progress")->getStatusCode());
        self::assertSame(409, $this->decide($first['id'], 'cancel')->getStatusCode(), 'given up once');
        self::assertSame('failed', $em->getConnection()->fetchOne('SELECT status FROM media_asset WHERE attempts = 1'));
        self::assertSame('cancelled', $this->under($first['id'])['phase'], 'given up by its creator: not a failure to try again');
        $workspace = $em->find($this->c->workspace::class, $this->c->workspace->getId());
        self::assertSame(2, $this->service(FilmJobs::class)->active($workspace), 'its place is free again');
    }

    /**
     * Several studios on one queue: never the same film twice, never two at once in the project of one film, the
     * companies in turn, and a studio kept for the scenarios.
     */
    public function testSeveralStudiosShareTheQueue(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $db = $em->getConnection();
        $other = $this->company('autre');
        $ask = function (object $company, string $title) use ($em): string {
            $owner = $em->find(UserEntity::class, $company->owner->getId());
            $conversation = new ConversationEntity($em->find($company->workspace::class, $company->workspace->getId()), $owner, $title);
            $em->persist($conversation);
            $em->flush();
            $this->service(MakeFilmTool::class)->call($conversation, $owner, ['title' => $title, 'brief' => "Un film sur $title."]);

            return Uuid::fromBytes((string) $em->getConnection()->fetchOne('SELECT id FROM media_asset ORDER BY created_at DESC, id DESC LIMIT 1'))->toString();
        };
        $set = static function (string $id, string $json, string $at) use ($db): void {
            $db->executeStatement('UPDATE media_asset SET narration = JSON_MERGE_PATCH(narration, ?), updated_at = ? WHERE id = UUID_TO_BIN(?)', [$json, $at, $id]);
        };
        [$a1, $a2, $a3] = [$ask($this->c, 'un'), $ask($this->c, 'deux'), $ask($this->c, 'trois')];
        $b1 = $ask($other, 'autre');
        // a1 and a2 are two retouches of one film; b1 was asked last.
        $make = '{"film":{"stage":"make","mode":"retouch","job":"01a2b25c-880c-70fd-8037-7a2b4c619d6f"}}';
        $set($a1, $make, '2026-01-01 08:00:00');
        $set($a2, $make, '2026-01-01 08:01:00');
        $set($a3, '{"film":{"stage":"make","mode":"produce"}}', '2026-01-01 08:02:00');
        $set($b1, '{"film":{"stage":"make","mode":"produce"}}', '2026-01-01 08:03:00');

        $waiting = fn(): int => $this->json($this->studio('/jobs/waiting'))['films'];
        self::assertSame(4, $waiting(), 'one studio is lit for each');
        $given = [];
        while (($answer = $this->studio('/jobs/next'))->getStatusCode() === 200) {
            $given[] = $this->json($answer)['id'];
        }
        self::assertSame([$a1, $b1, $a3], $given, 'the other company before the second film of the first, and a2 waits for its project');
        self::assertSame(0, $waiting(), 'no studio is lit for a film that waits for its project');

        // The first retouch ends: the second may open the project.
        $db->executeStatement("UPDATE media_asset SET status = 'ready' WHERE id = UUID_TO_BIN(?)", [$a1]);
        self::assertSame(1, $waiting());
        self::assertSame($a2, $this->json($this->studio('/jobs/next'))['id']);

        // A scenario goes before the films asked earlier: its creator is waiting to read it.
        $a4 = $ask($this->c, 'encore');
        $set($a4, '{"film":{"stage":"make","mode":"produce"}}', '2026-01-01 08:04:00');
        $b2 = $ask($other, 'scénario');
        self::assertSame($b2, $this->json($this->studio('/jobs/next'))['id']);
    }

    /**
     * The key of the studio is the administration's (Settings → Claude, the one of the conversation), given with each film. A studio with no key at
     * all is given nothing: the film waits, its try is not spent, and Statut says what is missing.
     */
    public function testTheStudioWorksWithTheKeyOfTheAdministration(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Vœux');
        $em->persist($conversation);
        $em->flush();
        $conversation->useFilmQuality('advanced');
        $this->service(MakeFilmTool::class)->call($conversation, $this->c->owner, ['title' => 'Vœux', 'brief' => 'Un film de vœux.']);
        $heartbeat = $this->service(FilmStudioHeartbeat::class);
        $films = $this->service(FilmJobs::class);
        // The options are read once per process: read again here, as a new request would (and whatever a test before left).
        $setKey = function (string $key): void {
            $this->service(Dispatcher::class)->dispatch(new SaveOptionCommand('anthropic', json_encode(['api_key' => $key])));
            $this->service(EntityManagerInterface::class)->flush();
            $resolver = $this->service(OptionResolver::class);
            (new ReflectionProperty(OptionResolver::class, 'isRetrieved'))->setValue($resolver, false);
            (new ReflectionProperty(OptionResolver::class, 'map'))->setValue($resolver, new Dot());
        };
        $setKey('');

        self::assertSame(204, $this->studio('/jobs/next', ['own_key' => false])->getStatusCode(), 'no key anywhere: nothing is given');
        self::assertSame(0, $this->json($this->studio('/jobs/waiting', ['own_key' => false]))['films'], 'and no studio is lit for nothing');
        self::assertSame(1, $films->waiting(), 'the film waits, its try is not spent');
        self::assertSame(['healthy', false, 1], array_values(array_intersect_key(StatusApi::films($heartbeat, $films->waiting(), false), ['studio' => 0, 'key' => 0, 'waiting' => 0])));

        // A studio of before this change says nothing of its key: it holds one, and is served as before.
        $old = $this->json($this->studio('/jobs/next'));
        self::assertSame('advanced', $old['quality']);
        self::assertNull($old['api_key']);
        self::assertTrue(StatusApi::films($heartbeat, 0, false)['key'], 'its own key (.env.film) counts');
        self::assertSame(200, $this->studio("/jobs/{$old['id']}/fail", ['reason' => 'atelier redémarré', 'interrupted' => true])->getStatusCode());

        $setKey('sk-ant-film-test');
        $job = $this->json($this->studio('/jobs/next', ['own_key' => false]));
        self::assertSame('sk-ant-film-test', $job['api_key'], 'the key of the administration comes with the film');
        self::assertSame(0, $films->waiting());

        // The composer sends it with the thread; anything else is refused.
        $threads = "/api/workspaces/{$this->c->id()}/conversations";
        self::assertSame('advanced', $this->json($this->request('POST', $threads, $this->c->owner, ['film_quality' => 'advanced']))['film_quality']);
        self::assertSame('standard', $this->json($this->request('POST', $threads, $this->c->owner, []))['film_quality']);
        self::assertGreaterThanOrEqual(400, $this->request('POST', $threads, $this->c->owner, ['film_quality' => 'gratuit'])->getStatusCode());
    }

    public function testAHybridFilmCarriesItsMediaAndACompanyKeepsTheStyleItMade(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        /** @var MediaPlayback $playback */
        $playback = $this->service(MediaPlayback::class);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Style maison');
        $em->persist($conversation);
        $em->flush();
        // What the capture, stock and import tools leave in the thread: a real capture of the product.
        $gathered = Studio2dProjects::ensure($em, $playback, $this->c->workspace, $this->c->owner, $conversation, 'Style maison')['asset'];
        $key = $gathered->prefix() . 'assets/capture_accueil.png';
        $this->service(MediaStore::class)->put($key, 'une capture', 'image/png');
        // And a video to imitate, with the sheet the video reading model wrote of it.
        $reference = $gathered->prefix() . 'assets/upload_pub.mp4';
        $this->service(MediaStore::class)->put($reference, 'une pub', 'video/mp4');
        $this->service(MediaStore::class)->put($reference . '.reference.md', '## Plans', 'text/markdown');
        // And the music the creator asked for.
        $music = $gathered->prefix() . 'assets/bande-son.mp3';
        $this->service(MediaStore::class)->put($music, 'un piano', 'audio/mpeg');
        $gathered->narrate(['assets' => [
            'capture_accueil.png' => ['key' => $key, 'kind' => 'image'],
            'bande-son.mp3' => ['key' => $music, 'kind' => 'audio'],
            '../intrus' => ['key' => $key],
            'upload_pub.mp4' => ['key' => $reference, 'kind' => 'video', 'reference' => true, 'sheet_key' => $reference . '.reference.md'],
        ]]);
        $em->flush();

        /** @var MakeFilmTool $tool */
        $tool = $this->service(MakeFilmTool::class);
        $order = ['title' => 'Style maison', 'brief' => 'Un style sobre, encre bleue. Montre la capture de la page d’accueil.', 'style' => 'whiteboard', 'new_style_name' => 'Maison'];
        self::assertTrue($tool->call($conversation, $this->c->owner, $order)['planning']);

        $job = $this->json($this->studio('/jobs/next'));
        $id = $job['id'];
        self::assertSame((string) $gathered->getId(), $id, 'the media gathered in the thread go with the film');
        self::assertSame('Maison', $job['new_style']);
        // MySQL orders the keys of a JSON object its own way: the media are read by name.
        $media = array_column($job['media'], null, 'name');
        self::assertEqualsCanonicalizing(['bande-son.mp3', 'capture_accueil.png', 'upload_pub.mp4'], array_keys($media), 'only well named media');
        self::assertSame(['audio', 'image', 'video'], [$media['bande-son.mp3']['kind'], $media['capture_accueil.png']['kind'], $media['upload_pub.mp4']['kind']]);
        self::assertStringContainsString('Sons fournis par le créateur, dans `medias/` : `bande-son.mp3`', $job['brief']);
        self::assertStringNotContainsString('`bande-son.mp3`, `capture', $job['brief'], 'a music is not a picture to show');
        $heard = $this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id/assets/bande-son.mp3", $this->c->owner);
        self::assertSame([200, 'audio/mpeg', 'un piano'], [$heard->getStatusCode(), $heard->getHeaderLine('Content-Type'), (string) $heard->getBody()], 'the creator hears it in the thread');
        self::assertTrue($media['upload_pub.mp4']['reference']);
        self::assertArrayNotHasKey('reference', $media['capture_accueil.png']);
        self::assertSame('## Plans', (string) (new Client())->get($media['upload_pub.mp4']['sheet_url'])->getBody());
        self::assertStringContainsString('Vidéos de référence, dans `medias/` : `upload_pub.mp4` (sa fiche : `upload_pub.mp4.reference.md`)', $job['brief']);
        self::assertStringNotContainsString('`capture_accueil.png`, `upload_pub.mp4`', $job['brief'], 'a reference is never a media to show');
        self::assertSame('une capture', (string) (new Client())->get($media['capture_accueil.png']['url'])->getBody());
        self::assertStringContainsString('crée un style propre à l\'entreprise, nommé « Maison » : pars du style Whiteboard Explainer', $job['brief']);
        self::assertStringContainsString('Médias fournis par le créateur, dans `medias/` : `capture_accueil.png`', $job['brief']);

        (new Client())->put($job['plan_upload_urls']['plan1_1.png'], ['body' => 'image du style']);
        $this->studio("/jobs/$id/plan", ['treatment' => '# Le style Maison', 'images' => ['plan1_1.png'], 'bilan' => ['session' => self::SESSION]]);
        self::assertSame('Maison', $this->seen($id)['new_style']);
        self::assertSame(200, $this->decide($id, 'validate')->getStatusCode());
        $make = $this->json($this->studio('/jobs/next'));
        self::assertSame(['make', 'Maison'], [$make['stage'], $make['new_style']]);
        self::assertEqualsCanonicalizing(['bande-son.mp3', 'capture_accueil.png', 'upload_pub.mp4'], array_column($make['media'], 'name'));

        // The studio made the demo film and kept the files of the style on its side; a slug of the library is never taken.
        $film = 'un film de démonstration';
        (new Client())->put($make['upload_url'], ['body' => $film]);
        $made = ['size' => strlen($film), 'sha256' => hash('sha256', $film), 'duration_ms' => 15_000, 'style' => ['slug' => 'maison']];
        self::assertSame('processing', $this->json($this->studio("/jobs/$id/complete", $made))['status']);
        /** @var MediaJobs $media */
        $media = $this->service(MediaJobs::class);
        $media->next();
        $asset = $media->find($id);
        (new Client())->put($media->uploads($asset, ['720p.m3u8'])['720p.m3u8'], ['body' => "#EXTM3U\n#EXT-X-ENDLIST\n"]);
        $media->complete($asset, ['duration_ms' => 15_000, 'key' => base64_encode(random_bytes(16)),
            'renditions' => [['playlist' => '720p.m3u8', 'height' => 720, 'width' => 1280, 'bandwidth' => 900_000]]]);

        // Its creator, who has now seen the film, keeps the style: only then is it the company's, in the gallery and for the chat.
        $list = fn(): array => $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/style-references", $this->c->owner))['company_film_styles'];
        self::assertSame(['slug' => 'maison', 'name' => 'Maison', 'kept' => false], $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id", $this->c->owner))['data']['film_style']);
        self::assertSame([], $list(), 'not offered before it is kept');
        self::assertSame(200, $this->decide($id, 'keep-style')->getStatusCode());
        $kept = $list();
        self::assertSame(['maison', 'Maison', 'whiteboard'], [$kept[0]['slug'], $kept[0]['name'], $kept[0]['base']]);
        self::assertStringContainsString('plan1_1.png', (string) $kept[0]['poster_url'], 'its poster is the picture its creator validated');

        // A film is then asked in this style, named like one of the library.
        [$conversation, $owner] = $this->again($conversation);
        $other = new ConversationEntity($conversation->getWorkspace(), $owner, 'Un film maison');
        $em->persist($other);
        $em->flush();
        self::assertTrue($tool->call($other, $owner, ['title' => 'Un film maison', 'brief' => 'Nos trois valeurs.', 'style' => 'maison'])['planning']);
        $inStyle = $this->json($this->studio('/jobs/next'));
        self::assertStringContainsString('le style de l\'entreprise « Maison » (dossier `~/lemo-my-styles/maison/`)', $inStyle['brief']);
        self::assertSame([], $inStyle['deleted_styles']);
        self::assertSame(200, $this->decide($id, 'drop-style')->getStatusCode());
        self::assertSame([], $list());

        // Deleted for good: the studio is told which styles the company still has, and removes the files of the others.
        $path = "/api/workspaces/{$this->c->id()}/film-styles";
        self::assertSame(204, $this->request('DELETE', "$path/maison", $this->c->owner)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "$path/maison", $this->c->owner)->getStatusCode());
        self::assertNull($this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/media/$id", $this->c->owner))['data']['film_style']);
        self::assertSame(409, $this->decide($id, 'keep-style')->getStatusCode(), 'a deleted style is not kept again');
        $this->studio("/jobs/{$inStyle['id']}/fail", ['reason' => 'atelier redémarré', 'interrupted' => true]);
        self::assertSame(['maison'], $this->json($this->studio('/jobs/next'))['deleted_styles'], 'the studio removes its files, and nothing else');
    }

    /**
     * What the creator sees of a film not finished, as the canvas reads it.
     *
     * @return array<string,mixed>
     */
    /** What the thread is told of the work under way: the canvas must be told the same. */
    private function under(string $id): ?array
    {
        $em = $this->service(EntityManagerInterface::class);
        $em->clear();
        $asset = $em->find(MediaAssetEntity::class, new Id($id));
        $playback = $this->service(MediaPlayback::class);
        $told = $playback->summary($asset)['progress'];
        // The signature of a picture carries the second it was made: two reads may fall on either side of it.
        $same = static fn(mixed $progress): string => (string) preg_replace('/\?X-Amz-[^"]*/', '', json_encode(array_diff_key((array) $progress, ['now' => 0]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertSame($same($told), $same($playback->view($asset, '/x')['progress']));

        return $told;
    }

    private function seen(string $id): array
    {
        $em = $this->service(EntityManagerInterface::class);
        $em->clear();

        return $this->service(MediaPlayback::class)->view($em->find(MediaAssetEntity::class, new Id($id)), '/x')['film'];
    }

    /**
     * The calls of the studio emptied the unit of work: the thread and its creator are read again, as a new request would.
     *
     * @return array{0:ConversationEntity,1:UserEntity}
     */
    private function again(ConversationEntity $conversation): array
    {
        $em = $this->service(EntityManagerInterface::class);

        return [$em->find(ConversationEntity::class, $conversation->getId()), $em->find(UserEntity::class, $this->c->owner->getId())];
    }

    private function decide(string $id, string $decision): ResponseInterface
    {
        return $this->request('POST', "/api/workspaces/{$this->c->id()}/media/$id/film/$decision", $this->c->owner, '{}');
    }

    /** @param array<string,mixed> $body */
    private function studio(string $path, array $body = [], ?string $token = null): ResponseInterface
    {
        return $this->request('POST', "/api/film-studio$path", null, $body === [] ? '{}' : $body, ['Authorization' => 'Bearer ' . ($token ?? $this->token)]);
    }
}
