<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\Captions;

/**
 * The appearance of the company's space (lot 6, palier 7, PR 5): who manages the company sets its colour and the
 * word that welcomes its members, checked; every member reads them with their session, with its logo; another
 * company reaches nothing.
 */
final class AppearanceTest extends AgentTestCase
{
    public function testWhoManagesSetsItEveryMemberReadsIt(): void
    {
        $path = "/api/workspaces/{$this->c->id()}/appearance";
        foreach (['creator' => $this->c->creator, 'learner' => $this->c->learner] as $who => $user) {
            self::assertSame(403, $this->request('PUT', $path, $user, ['accent' => '#aa0000'])->getStatusCode(), $who);
        }
        foreach (['a name' => ['accent' => 'red'], 'three digits' => ['accent' => '#a00'], 'too long' => ['welcome' => str_repeat('a', 501)], 'a list' => ['welcome' => ['a']]] as $case => $body) {
            self::assertSame(422, $this->request('PUT', $path, $this->c->admin, $body)->getStatusCode(), $case);
        }
        // The colour and the welcome; the subtitles of the videos are checked below, the defaults of the webinars have their own screen.
        $look = static fn(array $a): array => array_diff_key($a, ['captions' => true, 'webinar_defaults' => true]);
        $none = $this->json($this->request('GET', '/api/account', $this->c->learner))['workspace']['appearance'];
        self::assertSame(['accent' => null, 'welcome' => null], $look($none), 'nothing set');
        self::assertSame(Captions::DEFAULT, $none['captions'], 'the subtitles start as the platform draws them');

        $saved = $this->json($this->request('PUT', $path, $this->c->admin, ['accent' => ' #1A5FB4 ', 'welcome' => "  Bienvenue !\r\n\n\n\nBonne formation.  "]))['data'];
        self::assertSame(['accent' => '#1a5fb4', 'welcome' => "Bienvenue !\n\nBonne formation."], $look($saved));
        self::assertSame(array_diff_key($saved, ['webinar_defaults' => true]), $this->json($this->request('GET', '/api/account', $this->c->learner))['workspace']['appearance']);

        // One without the other; cleared, the platform's again.
        self::assertSame(['accent' => null, 'welcome' => $saved['welcome']], $look($this->json($this->request('PUT', $path, $this->c->owner, ['accent' => '']))['data']));
        self::assertSame(['accent' => null, 'welcome' => null], $look($this->json($this->request('PUT', $path, $this->c->owner, ['welcome' => null]))['data']));

        // The subtitles of its videos (23/11): only what is given changes, the colour and the welcome stay.
        $captions = $this->json($this->request('PUT', $path, $this->c->admin, ['captions' => ['size' => 'small', 'position' => 'top']]))['data']['captions'];
        self::assertSame(['small', 'top', 'dark'], [$captions['size'], $captions['position'], $captions['plate']]);
        self::assertSame('small', $this->json($this->request('PUT', $path, $this->c->admin, ['accent' => '#000000']))['data']['captions']['size'], 'kept by a change of colour');
        self::assertSame(422, $this->request('PUT', $path, $this->c->admin, ['captions' => ['color' => 'rouge']])->getStatusCode());

        $other = $this->company('autre');
        self::assertSame(404, $this->request('PUT', $path, $other->admin, ['accent' => '#000000'])->getStatusCode());
    }
}
