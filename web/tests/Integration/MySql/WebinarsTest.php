<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * Lot 10, PR 1 : Webinar Studio CRUD, ordered Run-of-Show slides, status & schedule guards,
 * multi-tenant & role isolation, duplication, and Chat/Voice `draft_webinar` tool.
 */
final class WebinarsTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testWebinarCrudSlidesGuardsAndMultiTenantIsolation(): void
    {
        // Learner is refused (403); another company gets 404.
        self::assertSame(403, $this->request('GET', "$this->base/webinars", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', "$this->base/webinars", $this->c->learner, ['title' => 'Non'])->getStatusCode());
        $other = $this->company('other-webinar');
        self::assertSame(404, $this->request('GET', "$this->base/webinars", $other->creator)->getStatusCode());

        // Create draft webinar without slides.
        $created = $this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Démo Facturation Automatique',
            'subtitle' => 'Divisez par 3 le temps de saisie de vos factures.',
            'schedule_mode' => 'fixed',
            'duration_min' => 25,
            'voice' => 'marin',
            'cta' => ['label' => 'Réserver une démo', 'url' => 'https://cal.example.com/demo'],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $webinar = $this->json($created)['data'];
        $wid = $webinar['id'];
        self::assertSame('draft', $webinar['status']);
        self::assertSame('demo-facturation-automatique', $webinar['slug']);
        self::assertSame('/w/demo-facturation-automatique', $webinar['public_path']);
        self::assertSame('marin', $webinar['voice']);
        self::assertSame([], $webinar['slides']);

        // Scheduling without slides is refused (422).
        self::assertSame(422, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['status' => 'scheduled'])->getStatusCode());

        // Attach a valid ready tutorial video from our own workspace + reject foreign media_asset_id.
        $video = $this->readyVideo();
        $otherVideo = $this->company('foreign-media');
        $badMedia = $this->request('PUT', "$this->base/webinars/$wid/slides", $this->c->creator, [
            'slides' => [[
                'kind' => 'tutorial_video',
                'title' => 'Vidéo étrangère',
                'media_asset_id' => $otherVideo->id(),
            ]],
        ]);
        self::assertSame(422, $badMedia->getStatusCode());

        $deckResp = $this->request('PUT', "$this->base/webinars/$wid/slides", $this->c->creator, [
            'slides' => [
                [
                    'kind' => 'slide',
                    'title' => 'Bienvenue & enjeux',
                    'duration_sec' => 120,
                    'speaker_notes' => 'Accueillir les participants et annoncer le programme.',
                    'content' => ['heading' => 'Pourquoi automatiser la facturation ?', 'bullets' => ['Zéro erreur manuelle', 'Suivi TVA en direct']],
                ],
                [
                    'kind' => 'tutorial_video',
                    'title' => 'Démo produit en direct',
                    'duration_sec' => 240,
                    'media_asset_id' => $video['asset'],
                    'speaker_notes' => 'Lancer la vidéo et commenter les étapes clés.',
                ],
                [
                    'kind' => 'poll',
                    'title' => 'Sondage express',
                    'duration_sec' => 90,
                    'content' => ['question' => 'Combien de factures émettez-vous par mois ?', 'options' => ['< 50', '50 à 200', '200+']],
                ],
                [
                    'kind' => 'cta',
                    'title' => 'Passer à l’action',
                    'duration_sec' => 120,
                    'content' => ['heading' => 'Testez sur vos propres factures', 'button_label' => 'Réserver 15 min', 'button_url' => 'https://cal.example.com/demo'],
                ],
            ],
        ]);
        self::assertSame(200, $deckResp->getStatusCode(), (string) $deckResp->getBody());
        $withDeck = $this->json($deckResp)['data'];
        self::assertCount(4, $withDeck['slides']);
        self::assertSame(['slide', 'tutorial_video', 'poll', 'cta'], array_column($withDeck['slides'], 'kind'));
        self::assertSame($video['asset'], $withDeck['slides'][1]['media_asset_id']);

        // Fixed schedule without starts_at is refused (422), then succeeds once starts_at is set.
        self::assertSame(422, $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['status' => 'scheduled'])->getStatusCode());
        $scheduled = $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, [
            'status' => 'scheduled',
            'starts_at' => '2026-12-10T14:00:00Z',
        ]);
        self::assertSame(200, $scheduled->getStatusCode(), (string) $scheduled->getBody());
        self::assertSame('scheduled', $this->json($scheduled)['data']['status']);

        // Other company cannot view or mutate our webinar (404).
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/webinars/$wid", $other->creator)->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "/api/workspaces/{$other->id()}/webinars/$wid", $other->creator)->getStatusCode());

        // Duplicate copies slides as a fresh draft with a distinct slug.
        $dupResp = $this->request('POST', "$this->base/webinars/$wid/duplicate", $this->c->creator);
        self::assertSame(201, $dupResp->getStatusCode(), (string) $dupResp->getBody());
        $copy = $this->json($dupResp)['data'];
        self::assertNotSame($wid, $copy['id']);
        self::assertNotSame($webinar['slug'], $copy['slug']);
        self::assertSame('draft', $copy['status']);
        self::assertCount(4, $copy['slides']);

        // List returns both; delete removes the copy cleanly.
        $list = $this->json($this->request('GET', "$this->base/webinars", $this->c->creator))['data'];
        self::assertCount(2, $list);
        self::assertSame(200, $this->request('DELETE', "$this->base/webinars/{$copy['id']}", $this->c->creator)->getStatusCode());
        self::assertCount(1, $this->json($this->request('GET', "$this->base/webinars", $this->c->creator))['data']);
    }

    public function testOnlyThePlatformListsAWebinarOnTheSite(): void
    {
        $wid = $this->json($this->request('POST', "$this->base/webinars", $this->c->creator, [
            'title' => 'Webinaire DemoBox en direct',
            'schedule_mode' => 'fixed',
        ]))['data']['id'];
        $this->request('PUT', "$this->base/webinars/$wid/slides", $this->c->creator, [
            'slides' => [['kind' => 'slide', 'title' => 'Bienvenue', 'content' => ['heading' => 'Bienvenue']]],
        ]);
        $scheduled = $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, [
            'status' => 'scheduled',
            'starts_at' => (new \DateTimeImmutable('+3 days'))->format(DATE_ATOM),
        ]);
        self::assertSame(200, $scheduled->getStatusCode(), (string) $scheduled->getBody());
        $listedOnSite = fn (): bool => str_contains((string) $this->request('GET', '/webinaires', null)->getBody(), 'Webinaire DemoBox en direct');

        // a company cannot advertise on the site of the platform: its « listed » is ignored
        $byCreator = $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['listed' => true]);
        self::assertFalse($this->json($byCreator)['data']['listed']);
        self::assertFalse($listedOnSite());

        // the creator becomes the super-admin of the platform
        $this->scope()->global(function (): void {
            $this->em()->find(UserEntity::class, $this->c->creator->getId())->setRole(Role::ADMIN);
            $this->em()->flush();
        });
        $byPlatform = $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['listed' => true]);
        self::assertTrue($this->json($byPlatform)['data']['listed']);
        self::assertTrue($listedOnSite());

        // kept to the company, it leaves the list
        $this->request('PATCH', "$this->base/webinars/$wid", $this->c->creator, ['visibility' => 'workspace']);
        self::assertFalse($listedOnSite());
    }

    public function testDraftWebinarAndNavigateToolsWorkFromConversation(): void
    {
        $thread = new ConversationEntity($this->c->workspace, $this->c->creator, 'Préparation webinaire');
        $thread->useCreationMode('webinar');
        $this->em()->persist($thread);
        $this->em()->flush();

        // Execute draft_webinar via real Voice/Tools endpoint.
        $toolResp = $this->request('POST', "$this->base/conversations/{$thread->getId()}/voice/tools", $this->c->creator, [
            'call_id' => 'call_webinar_1',
            'name' => 'draft_webinar',
            'arguments' => json_encode([
                'title' => 'Onboarding Commercial Express',
                'subtitle' => 'Devenez autonome sur notre CRM en 20 minutes.',
                'schedule_mode' => 'evergreen',
                'duration_min' => 20,
                'slides' => [
                    ['kind' => 'slide', 'title' => 'Introduction', 'content' => ['heading' => 'Bienvenue']],
                    ['kind' => 'cta', 'title' => 'Accéder à la formation', 'content' => ['button_label' => 'Commencer']],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(200, $toolResp->getStatusCode(), (string) $toolResp->getBody());
        $toolData = $this->json($toolResp);
        $result = $toolData['tool_call']['result'] ?? [];
        self::assertSame('done', $toolData['tool_call']['status']);
        $webinarId = $result['webinar']['id'] ?? null;
        self::assertIsString($webinarId);
        self::assertSame("/app/webinars/$webinarId", $result['studio_url']);
        self::assertCount(2, $result['webinar']['slides']);

        // Navigate directly to the newly drafted webinar via navigate_app.
        $navResp = $this->request('POST', "$this->base/conversations/{$thread->getId()}/voice/tools", $this->c->creator, [
            'call_id' => 'call_nav_webinar_1',
            'name' => 'navigate_app',
            'arguments' => json_encode(['page' => 'webinars', 'item_id' => $webinarId], JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(200, $navResp->getStatusCode(), (string) $navResp->getBody());
        $navResult = $this->json($navResp)['tool_call']['result'] ?? [];
        self::assertSame("/app/webinars/$webinarId", $navResult['route']);
    }
}
