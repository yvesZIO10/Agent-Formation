<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Learning\Application\Courses;

/**
 * Lot 6, palier 1 : the courses. A creator builds a course: its sheet, its
 * programme in sections and lessons (a tutorial of the agent, a text, a
 * link), their order, its state. A learner has no builder, and another
 * company finds nothing of it, nor puts anything of ours in its own.
 */
final class CoursesTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testACourseIsBuiltFromItsSheetToItsProgramme(): void
    {
        self::assertSame([], $this->json($this->request('GET', "$this->base/courses", $this->c->creator))['data']);
        self::assertSame(422, $this->request('POST', "$this->base/courses", $this->c->creator, ['title' => ''])->getStatusCode());

        $created = $this->request('POST', "$this->base/courses", $this->c->creator, ['title' => ' Word pour l\'équipe projet ']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $course = $this->json($created)['data'];
        self::assertSame(
            ['Word pour l\'équipe projet', 'draft', 'all', 'fr', 0, ['Section 1']],
            [$course['title'], $course['status'], $course['level'], $course['language'], $course['lessons_count'], array_column($course['sections'], 'title')],
            'a course opens on a first section',
        );
        $path = "$this->base/courses/{$course['id']}";

        // The sheet.
        $category = $this->json($this->request('POST', "$this->base/categories", $this->c->creator, ['name' => 'Bureautique']))['data'];
        $sheet = $this->json($this->request('PATCH', $path, $this->c->creator, [
            'subtitle' => 'Les bases', 'description' => 'Pour **tous**.', 'objectives' => [' Créer un tableau ', '', 'Mettre en page'],
            'requirements' => ['Avoir Word'], 'level' => 'beginner', 'language' => 'fr-FR', 'category_id' => $category['id'],
        ]))['data'];
        self::assertSame(
            ['Les bases', 'Pour **tous**.', ['Créer un tableau', 'Mettre en page'], ['Avoir Word'], 'beginner', 'fr-FR', 'Bureautique'],
            [$sheet['subtitle'], $sheet['description'], $sheet['objectives'], $sheet['requirements'], $sheet['level'], $sheet['language'], $sheet['category']['name']],
        );
        $kept = $this->json($this->request('PATCH', $path, $this->c->creator, ['subtitle' => 'Autre']))['data'];
        self::assertSame(['Autre', ['Créer un tableau', 'Mettre en page'], 'beginner'], [$kept['subtitle'], $kept['objectives'], $kept['level']], 'what is not sent stays');

        // The programme: a tutorial, a text, a link.
        $video = $this->readyVideo();
        $this->request('PATCH', "$this->base/library/{$video['request']}", $this->c->creator, ['title' => 'Saisir une facture fournisseur']);
        $first = $course['sections'][0]['id'];
        $added = $this->request('POST', "$path/sections/$first/lessons", $this->c->creator, ['type' => 'tutorial', 'request_id' => $video['request']]);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $tutorial = $this->json($added)['data']['sections'][0]['lessons'][0];
        self::assertSame(
            ['tutorial', 'Saisir une facture fournisseur', $video['asset'], 9000, false],
            [$tutorial['type'], $tutorial['title'], $tutorial['video_id'], $tutorial['duration_ms'], $tutorial['newer_video']],
            'it takes the title of its tutorial in the library',
        );
        $text = $this->json($this->request('POST', "$path/sections/$first/lessons", $this->c->creator, ['type' => 'text', 'title' => 'À retenir']))['data']['sections'][0]['lessons'][1];
        self::assertSame(['text', 'À retenir', ''], [$text['type'], $text['title'], $text['body']]);
        $this->request('PATCH', "$path/lessons/{$text['id']}", $this->c->creator, ['body' => "## Trois points\n\n- Un", 'title' => 'À retenir absolument']);

        $second = $this->json($this->request('POST', "$path/sections", $this->c->creator, ['title' => 'Pour aller plus loin']))['data']['sections'][1]['id'];
        $view = $this->json($this->request('POST', "$path/sections/$second/lessons", $this->c->creator, [
            'type' => 'link', 'title' => 'La vidéo officielle', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10',
        ]))['data'];
        $link = $view['sections'][1]['lessons'][0];
        self::assertSame(['youtube', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'], [$link['embed']['kind'], $link['embed']['url']]);
        self::assertSame([3, 9000], [$view['lessons_count'], $view['duration_ms']]);
        self::assertSame("## Trois points\n\n- Un", $view['sections'][0]['lessons'][1]['body']);
        self::assertSame('À retenir absolument', $view['sections'][0]['lessons'][1]['title']);
        self::assertStringContainsString('X-Amz-Signature', (string) $view['poster_url'], 'the image of its first tutorial, for now');

        // The list shows it, with what it holds.
        $listed = $this->json($this->request('GET', "$this->base/courses", $this->c->admin))['data'];
        self::assertSame([['Word pour l\'équipe projet', 'draft', 3, 9000]], array_map(static fn(array $c): array => [$c['title'], $c['status'], $c['lessons_count'], $c['duration_ms']], $listed));
        self::assertSame($view['planned_count'], $listed[0]['planned_count']);
        self::assertSame(parse_url($view['poster_url'], PHP_URL_PATH), parse_url($listed[0]['poster_url'], PHP_URL_PATH));
        self::assertArrayNotHasKey('sections', $listed[0]);
    }

    public function testTheProgrammeIsArrangedAsAWholeOrRefused(): void
    {
        [$path, $s1, $s2, $a, $b, $c] = $this->programme();

        // The second section first, and a lesson moved from one section to the other.
        $moved = $this->request('PUT', "$path/programme", $this->c->creator, ['sections' => [
            ['id' => $s2, 'lessons' => [$c, $a]],
            ['id' => $s1, 'lessons' => [$b]],
        ]]);
        self::assertSame(200, $moved->getStatusCode(), (string) $moved->getBody());
        self::assertSame([[$s2, [$c, $a]], [$s1, [$b]]], $this->order($this->json($moved)['data']));
        self::assertSame([[$s2, [$c, $a]], [$s1, [$b]]], $this->order($this->json($this->request('GET', $path, $this->c->creator))['data']), 'kept');

        $refused = [
            'a lesson left out' => [['id' => $s2, 'lessons' => [$c]], ['id' => $s1, 'lessons' => [$b]]],
            'a section left out' => [['id' => $s2, 'lessons' => [$c, $a, $b]]],
            'a lesson twice' => [['id' => $s2, 'lessons' => [$c, $a, $a]], ['id' => $s1, 'lessons' => [$b]]],
            'a section twice' => [['id' => $s2, 'lessons' => [$c, $a]], ['id' => $s2, 'lessons' => [$b]]],
            'an unknown lesson' => [['id' => $s2, 'lessons' => [$c, $a, '00000000-0000-7000-8000-000000000000']], ['id' => $s1, 'lessons' => [$b]]],
            'not a programme' => 'rien',
        ];
        foreach ($refused as $why => $sections) {
            self::assertSame(422, $this->request('PUT', "$path/programme", $this->c->creator, ['sections' => $sections])->getStatusCode(), $why);
        }
        self::assertSame([[$s2, [$c, $a]], [$s1, [$b]]], $this->order($this->json($this->request('GET', $path, $this->c->creator))['data']), 'a refused order moves nothing');

        // A lesson gone, a section gone: the ranks close up, the lessons of the section go with it.
        $this->request('DELETE', "$path/lessons/$c", $this->c->creator);
        $left = $this->json($this->request('DELETE', "$path/sections/$s1", $this->c->creator))['data'];
        self::assertSame([[$s2, [$a]]], $this->order($left));
        self::assertSame(1, $left['lessons_count']);
        self::assertSame('Renommée', $this->json($this->request('PATCH', "$path/sections/$s2", $this->c->creator, ['title' => ' Renommée ']))['data']['sections'][0]['title']);
    }

    public function testACourseIsPublishedWithALessonAndOnlyADraftIsDeleted(): void
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Vide']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $empty = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame(422, $empty->getStatusCode(), 'nothing to follow, nothing to publish');
        self::assertSame(422, $this->request('PATCH', $path, $this->c->creator, ['status' => 'public'])->getStatusCode());

        $this->request('POST', "$path/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Bienvenue']);
        $published = $this->json($this->request('PATCH', $path, $this->c->creator, ['status' => 'published']))['data'];
        self::assertSame('published', $published['status']);
        self::assertNotNull($published['published_at']);
        self::assertSame(422, $this->request('DELETE', $path, $this->c->creator)->getStatusCode(), 'what was published is archived, not deleted');
        self::assertSame('archived', $this->json($this->request('PATCH', $path, $this->c->creator, ['status' => 'archived']))['data']['status']);
        self::assertSame('draft', $this->json($this->request('PATCH', $path, $this->c->creator, ['status' => 'draft']))['data']['status']);
        self::assertSame(204, $this->request('DELETE', $path, $this->c->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', $path, $this->c->creator)->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM lesson'), 'its programme went with it');
    }

    public function testCoursesAreFoundByTheWordsOfTheirTitle(): void
    {
        foreach (['Excel avancé', 'Word pour débuter', 'Word 100%', 'Sécurité'] as $title) {
            $this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]);
        }
        $find = fn(string $query, $who = null): array => $this->json($this->request('GET', "$this->base/courses?$query", $who ?? $this->c->creator));
        $titles = static fn(array $found): array => array_column($found['data'], 'title');

        $recent = $find('limit=2');
        self::assertSame([4, 2], [$recent['total'], count($recent['data'])], 'a few lines, and how many there are in all');
        $word = $find('q=' . rawurlencode('débuter word'));
        self::assertSame([1, ['Word pour débuter']], [$word['total'], $titles($word)], 'every word, in any order');
        self::assertSame(['Word 100%'], $titles($find('q=' . rawurlencode('100%'))), 'a % is a character, not a joker');
        self::assertSame([], $titles($find('q=rien')));

        $other = $this->company('autre');
        self::assertSame(0, $this->json($this->request('GET', "/api/workspaces/{$other->id()}/courses?q=word", $other->creator))['total'], 'another company finds nothing of ours');
    }

    public function testWhatIsWrongIsRefused(): void
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Refus']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $noVideo = $this->trainingRequest();

        $sheets = [
            ['title' => str_repeat('a', 121)], ['level' => 'expert'], ['language' => 'français'], ['objectives' => 'un texte'],
            ['objectives' => array_fill(0, 13, 'ligne')], ['objectives' => [str_repeat('a', 201)]], ['subtitle' => str_repeat('a', 201)],
            ['category_id' => '00000000-0000-7000-8000-000000000000'],
        ];
        foreach ($sheets as $sheet) {
            self::assertSame(422, $this->request('PATCH', $path, $this->c->creator, $sheet)->getStatusCode(), json_encode($sheet));
        }
        $lessons = [
            ['type' => 'podcast', 'title' => 'Pas un type'],
            ['type' => 'video', 'title' => 'Sans fichier'],
            ['type' => 'text', 'title' => ''],
            ['type' => 'tutorial', 'request_id' => $noVideo],
            ['type' => 'tutorial', 'request_id' => 'pas-un-identifiant'],
            ['type' => 'link', 'title' => 'En clair', 'url' => 'http://exemple.test/page'],
            ['type' => 'link', 'title' => 'Script', 'url' => 'javascript:alert(1)'],
            ['type' => 'link', 'title' => 'Identifiant', 'url' => 'https://moi:secret@exemple.test/'],
            ['type' => 'link', 'title' => 'Sans adresse'],
        ];
        foreach ($lessons as $lesson) {
            self::assertSame(422, $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, $lesson)->getStatusCode(), json_encode($lesson));
        }
        self::assertSame(0, $this->json($this->request('GET', $path, $this->c->creator))['data']['lessons_count'], 'a refused lesson is not kept');

        $text = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Texte']))['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(422, $this->request('PATCH', "$path/lessons/$text", $this->c->creator, ['body' => str_repeat('a', 60001)])->getStatusCode());
        self::assertSame(422, $this->request('POST', "$path/sections", $this->c->creator, ['title' => ''])->getStatusCode());

        // A section or a lesson is found under its own course only.
        $other = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Autre']))['data'];
        $elsewhere = "$this->base/courses/{$other['id']}";
        self::assertSame(404, $this->request('PATCH', "$elsewhere/lessons/$text", $this->c->creator, ['title' => 'Volée'])->getStatusCode());
        self::assertSame(404, $this->request('POST', "$elsewhere/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Ailleurs'])->getStatusCode());
        self::assertSame(404, $this->request('DELETE', "$elsewhere/sections/$section", $this->c->creator)->getStatusCode());
    }

    public function testALinkIsShownByItsPlayerOrAsAPage(): void
    {
        $shown = [
            'https://youtu.be/dQw4w9WgXcQ' => ['youtube', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'https://m.youtube.com/watch?v=dQw4w9WgXcQ' => ['youtube', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'https://www.youtube.com/shorts/dQw4w9WgXcQ' => ['youtube', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'https://vimeo.com/123456789' => ['vimeo', 'https://player.vimeo.com/video/123456789'],
            'https://www.youtube.com/watch?v="><script>' => ['page', null],
            'https://youtube.com.exemple.test/watch?v=dQw4w9WgXcQ' => ['page', null],
            'https://exemple.test/guide' => ['page', null],
        ];
        foreach ($shown as $url => $expected) {
            self::assertSame($expected, array_values(Courses::embed($url)), $url);
        }
    }

    public function testALearnerHasNoBuilderAndAnotherCompanyFindsNothing(): void
    {
        [$path, $s1, , $a] = $this->programme();
        $video = $this->readyVideo();

        $closed = [
            ['GET', '/courses', []], ['POST', '/courses', ['title' => 'À moi']],
            ['GET', '', []], ['PATCH', '', ['title' => 'Volée']], ['DELETE', '', []],
            ['PUT', '/programme', ['sections' => []]], ['POST', '/sections', ['title' => 'S']],
            ['PATCH', "/sections/$s1", ['title' => 'S']], ['DELETE', "/sections/$s1", []],
            ['POST', "/sections/$s1/lessons", ['type' => 'text', 'title' => 'T']],
            ['PATCH', "/lessons/$a", ['title' => 'T']], ['DELETE', "/lessons/$a", []],
        ];
        $other = $this->company('autre');
        foreach ($closed as [$method, $sub, $body]) {
            $ours = str_starts_with($sub, '/courses') ? $this->base . $sub : $path . $sub;
            self::assertSame(403, $this->request($method, $ours, $this->c->learner, $body)->getStatusCode(), "learner: $method $sub");
            self::assertSame(401, $this->request($method, $ours, null, $body)->getStatusCode(), "anonymous: $method $sub");
            self::assertSame(404, $this->request($method, $ours, $other->creator, $body)->getStatusCode(), "another company, our address: $method $sub");
            if (!str_starts_with($sub, '/courses')) {
                // Our course asked for under their own company.
                $through = str_replace($this->c->id(), $other->id(), $path) . $sub;
                self::assertSame(404, $this->request($method, $through, $other->creator, $body)->getStatusCode(), "another company, their address: $method $sub");
            }
        }

        // Their own course takes nothing of ours: neither our tutorial, nor our section, nor our lesson.
        $theirs = "/api/workspaces/{$other->id()}";
        $course = $this->json($this->request('POST', "$theirs/courses", $other->creator, ['title' => 'La leur']))['data'];
        $their = "$theirs/courses/{$course['id']}";
        $stolen = $this->request('POST', "$their/sections/{$course['sections'][0]['id']}/lessons", $other->creator, ['type' => 'tutorial', 'request_id' => $video['request']]);
        self::assertSame(422, $stolen->getStatusCode(), (string) $stolen->getBody());
        self::assertSame(404, $this->request('POST', "$their/sections/$s1/lessons", $other->creator, ['type' => 'text', 'title' => 'Chez eux'])->getStatusCode());
        self::assertSame(422, $this->request('PUT', "$their/programme", $other->creator, ['sections' => [['id' => $course['sections'][0]['id'], 'lessons' => [$a]]]])->getStatusCode());
        self::assertSame(['La leur'], array_column($this->json($this->request('GET', "$theirs/courses", $other->creator))['data'], 'title'));

        $ours = $this->json($this->request('GET', $path, $this->c->creator))['data'];
        self::assertSame(['Programme', 3], [$ours['title'], $ours['lessons_count']], 'nothing of ours moved');
    }

    /**
     * A course of two sections: lessons A and B in the first, C in the second.
     *
     * @return array{0:string,1:string,2:string,3:string,4:string,5:string}
     */
    private function programme(): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Programme']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $s1 = $course['sections'][0]['id'];
        $s2 = $this->json($this->request('POST', "$path/sections", $this->c->creator, ['title' => 'Section 2']))['data']['sections'][1]['id'];
        $ids = [];
        foreach ([[$s1, 'A'], [$s1, 'B'], [$s2, 'C']] as [$section, $title]) {
            $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => $title]))['data'];
            foreach ($view['sections'] as $s) {
                foreach ($s['lessons'] as $l) {
                    $ids[$l['title']] = $l['id'];
                }
            }
        }
        self::assertSame([[$s1, [$ids['A'], $ids['B']]], [$s2, [$ids['C']]]], $this->order($this->json($this->request('GET', $path, $this->c->creator))['data']));

        return [$path, $s1, $s2, $ids['A'], $ids['B'], $ids['C']];
    }

    /**
     * @param array<string,mixed> $course
     * @return list<array{0:string,1:list<string>}>
     */
    private function order(array $course): array
    {
        return array_map(static fn(array $s): array => [$s['id'], array_column($s['lessons'], 'id')], $course['sections']);
    }
}
