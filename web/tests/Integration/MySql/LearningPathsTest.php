<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Learning paths (lot 6, palier 4, PR 1): built by who builds the courses,
 * of courses of the company only, published once each is; followed by every
 * member, the next course closed while the one before is not finished when
 * the order is imposed.
 */
final class LearningPathsTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testAPathIsBuiltOfPublishedCoursesOfTheCompany(): void
    {
        $first = $this->course('Insérer un tableau', publish: true);
        $second = $this->course('Mettre en forme', publish: false);
        $created = $this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Bien démarrer avec Word']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $path = "$this->base/paths/{$this->json($created)['data']['id']}";

        $arranged = $this->json($this->request('PUT', "$path/courses", $this->c->creator, ['courses' => [$first, $second]]))['data'];
        self::assertSame([$first, $second], array_column($arranged['courses'], 'id'), 'a draft path takes a draft course');
        $refused = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame([422, 'invalid_path'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);
        self::assertStringContainsString('not published', $this->json($refused)['message']);

        $this->request('PATCH', "$this->base/courses/$second", $this->c->creator, ['status' => 'published']);
        $published = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published', 'ordered' => true, 'description' => 'Les bases.']);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        self::assertSame(['published', true, 'Les bases.', 2], [$this->json($published)['data']['status'], $this->json($published)['data']['ordered'], $this->json($published)['data']['description'], $this->json($published)['data']['courses_count']]);

        $other = $this->company('autre');
        $theirs = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data']['id'];
        $refusals = [
            'a course of another company' => [$first, $theirs],
            'twice the same course' => [$first, $first],
            'a draft in a published path' => [$first, $this->course('Brouillon', publish: false)],
            'no course left in a published path' => [],
        ];
        foreach ($refusals as $case => $courses) {
            $answer = $this->request('PUT', "$path/courses", $this->c->creator, ['courses' => $courses]);
            self::assertSame(422, $answer->getStatusCode(), $case);
        }
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM learning_path_item'), 'a refused order changes nothing');

        self::assertSame(422, $this->request('DELETE', $path, $this->c->creator)->getStatusCode(), 'a published path is withdrawn first');
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'archived']);
        self::assertSame(204, $this->request('DELETE', $path, $this->c->creator)->getStatusCode());
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM learning_path_item'));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course WHERE status = ?', ['published']), 'its courses stay');
    }

    public function testOnlyWhoBuildsTheCoursesBuildsAPathAndInItsCompany(): void
    {
        $path = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Le nôtre']))['data']['id'];
        self::assertSame(403, $this->request('GET', "$this->base/paths", $this->c->learner)->getStatusCode());
        self::assertSame(403, $this->request('POST', "$this->base/paths", $this->c->learner, ['title' => 'Pas moi'])->getStatusCode());
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/paths/$path", $other->creator)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/paths", $other->creator))['data']);
        self::assertSame(422, $this->request('POST', "$this->base/paths", $this->c->creator, ['title' => ''])->getStatusCode());
    }

    public function testALearnerFollowsAPathAndTheOrderOpensTheNextCourse(): void
    {
        $first = $this->course('Insérer un tableau', publish: true);
        $second = $this->course('Mettre en forme', publish: true);
        $created = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Bien démarrer']))['data']['id'];
        $path = "$this->base/paths/$created";
        $this->request('PUT', "$path/courses", $this->c->creator, ['courses' => [$first, $second]]);
        $follow = "$this->base/catalogue/paths/$created";

        self::assertSame(404, $this->request('GET', $follow, $this->c->learner)->getStatusCode(), 'a draft path is not followed');
        self::assertSame([], $this->json($this->request('GET', "$this->base/catalogue/paths", $this->c->learner))['data']);
        // The admin began the second course before the path was published: it stays open to them.
        $this->request('POST', "$this->base/catalogue/$second/enrollment", $this->c->admin);
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'published', 'ordered' => true]);
        self::assertNull($this->json($this->request('GET', "$this->base/catalogue/$second", $this->c->admin))['data']['waiting_for'], 'a course begun stays open');

        $listed = $this->json($this->request('GET', "$this->base/catalogue/paths", $this->c->learner))['data'];
        self::assertSame([[$created, 2, 0, false]], array_map(static fn(array $p): array => [$p['id'], $p['courses_count'], $p['courses_done'], $p['completed']], $listed));
        $view = $this->json($this->request('GET', $follow, $this->c->learner))['data'];
        self::assertSame(array_sum(array_column($view['courses'], 'duration_ms')), $view['duration_ms']);
        self::assertSame($listed[0]['duration_ms'], $view['duration_ms']);
        self::assertSame([[$first, false], [$second, true]], array_map(static fn(array $c): array => [$c['id'], $c['locked']], $view['courses']), 'ordered: the second waits for the first');

        // The order holds everywhere: in the catalogue, on the page of the course, and at every way in.
        $catalogue = array_column($this->json($this->request('GET', "$this->base/catalogue", $this->c->learner))['data'], null, 'id');
        self::assertSame([null, 'Insérer un tableau'], [$catalogue[$first]['waiting_for'], $catalogue[$second]['waiting_for']]);
        $page = $this->json($this->request('GET', "$this->base/catalogue/$second", $this->c->learner))['data'];
        self::assertSame(['Insérer un tableau', true], [$page['waiting_for'], $page['sections'][0]['lessons'][0]['locked'] ?? false]);
        $enrolled = $this->request('POST', "$this->base/catalogue/$second/enrollment", $this->c->learner);
        self::assertSame([403, 'course_locked'], [$enrolled->getStatusCode(), $this->json($enrolled)['code'] ?? null]);
        $lesson = $page['sections'][0]['lessons'][0]['id'];
        self::assertSame(403, $this->request('PUT', "$this->base/catalogue/$second/lessons/$lesson/progress", $this->c->learner, ['completed' => true])->getStatusCode());

        // The first finished: the second opens.
        $this->finish($first);
        self::assertNull($this->json($this->request('GET', "$this->base/catalogue/$second", $this->c->learner))['data']['waiting_for']);
        $view = $this->json($this->request('GET', $follow, $this->c->learner))['data'];
        self::assertSame([false, false], array_column($view['courses'], 'locked'));
        self::assertSame([1, false], [$view['courses_done'], $view['completed']]);
        $this->finish($second);
        self::assertTrue($this->json($this->request('GET', $follow, $this->c->learner))['data']['completed']);

        // Not ordered, every course is open; a course withdrawn leaves the path of the learner.
        $this->request('PATCH', $path, $this->c->creator, ['ordered' => false]);
        $this->request('PATCH', "$this->base/courses/$second", $this->c->creator, ['status' => 'draft']);
        $view = $this->json($this->request('GET', $follow, $this->c->admin))['data'];
        self::assertSame([[$first, false]], array_map(static fn(array $c): array => [$c['id'], $c['locked']], $view['courses']));

        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/catalogue/paths/$created", $other->learner)->getStatusCode());
        self::assertSame(401, $this->request('GET', $follow, null)->getStatusCode());
    }

    public function testOrionAddsVideoDurationsWithoutCountingTextAsVideo(): void
    {
        $ids = [];
        foreach (['Arrivée', 'Alerte'] as $label) {
            $video = $this->readyVideo();
            $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Orion '.$label]))['data'];
            $ids[] = $course['id'];
            $url = "$this->base/courses/{$course['id']}";
            $this->request('POST', "$url/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator,
                ['type' => 'tutorial', 'request_id' => $video['request']]);
            self::assertSame(200, $this->request('PATCH', $url, $this->c->creator, ['status' => 'published'])->getStatusCode());
        }
        $id = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Orion durée']))['data']['id'];
        $this->request('PUT', "$this->base/paths/$id/courses", $this->c->creator, ['courses' => $ids]);
        $this->request('PATCH', "$this->base/paths/$id", $this->c->creator, ['status' => 'published', 'ordered' => true]);
        $path = $this->json($this->request('GET', "$this->base/catalogue/paths/$id", $this->c->learner))['data'];
        self::assertSame(18000, $path['duration_ms']);
        self::assertSame([false, true], array_column($path['courses'], 'locked'));
    }

    public function testAtlasTwoCohortsKeepTheirOwnPathAndCertificate(): void
    {
        $a = $this->course('Accueil au comptoir', publish: true);
        $b = $this->course('Contrôle du numéro', publish: true);
        $c = $this->course('Classement du reçu', publish: true);
        $id = $this->json($this->request('POST', "$this->base/paths", $this->c->creator, ['title' => 'Atlas • Guichet']))['data']['id'];
        $edit = "$this->base/paths/$id";
        $follow = "$this->base/catalogue/paths/$id";
        $view = fn($person) => $this->json($this->request('GET', $follow, $person))['data'];
        $awards = fn($person) => array_values(array_filter($this->json($this->request('GET', "$this->base/certificates/mine", $person))['data'], static fn(array $row): bool => $row['kind'] === 'path'));
        $start = fn($person, $course) => $this->request('POST', "$this->base/catalogue/$course/enrollment", $person)->getStatusCode();
        $learner = $this->c->learner;
        $newcomer = $this->c->admin;
        $this->request('PUT', "$edit/courses", $this->c->creator, ['courses' => [$a, $b]]);
        $this->request('PATCH', $edit, $this->c->creator, ['description' => 'Cabine 1', 'status' => 'published', 'ordered' => true]);
        self::assertFalse($view($newcomer)['started'], 'consultation alone is not enrollment');
        self::assertSame(200, $start($learner, $a));
        self::assertSame(200, $start($learner, $a));
        $this->request('PUT', "$edit/courses", $this->c->creator, ['courses' => [$c, $a]]);
        $this->request('PATCH', $edit, $this->c->creator, ['title' => 'Atlas • Billetterie', 'description' => 'Cabine 2', 'ordered' => false]);
        $this->request('PATCH', "$this->base/courses/$b", $this->c->creator, ['title' => 'Vérification mise à jour']);
        $original = $view($learner);
        self::assertSame([$a, $b], $original['course_ids']);
        self::assertSame(['Atlas • Guichet', 'Cabine 1', true], [$original['title'], $original['description'], $original['ordered']]);
        self::assertSame('Contrôle du numéro', $original['courses'][1]['title']);
        self::assertSame([false, true], array_column($original['courses'], 'locked'));
        self::assertSame(403, $start($learner, $b), 'removed in the new edition, still locked in the original one');
        self::assertSame(200, $start($newcomer, $a));
        $modern = $view($newcomer);
        self::assertSame([$c, $a], $modern['course_ids']);
        self::assertFalse($modern['ordered']);
        self::assertGreaterThan($original['version_number'], $modern['version_number']);
        $this->finish($a);
        self::assertSame(1, $view($learner)['courses_done']);
        self::assertSame([], $awards($learner));
        $this->request('PUT', "$edit/courses", $this->c->creator, ['courses' => [$a]]);
        self::assertSame([], $awards($learner), 'shrinking a path cannot award a certificate early');
        $this->finish($b);
        self::assertTrue($view($learner)['completed']);
        self::assertFalse($view($newcomer)['completed']);
        self::assertSame(['Atlas • Guichet'], array_column($awards($learner), 'title'));
        self::assertSame([], $awards($newcomer));
        foreach ([$a, $c] as $course) {
            $url = "$this->base/catalogue/$course";
            $lesson = $this->json($this->request('GET', $url, $newcomer))['data']['sections'][0]['lessons'][0]['id'];
            self::assertSame(200, $this->request('PUT', "$url/lessons/$lesson/progress", $newcomer, ['completed' => true])->getStatusCode());
        }
        self::assertSame(['Atlas • Billetterie'], array_column($awards($newcomer), 'title'));
        self::assertSame($modern['version_number'], $awards($newcomer)[0]['version_number']);
        self::assertSame($original['version_number'], $awards($learner)[0]['version_number']);
        self::assertSame([$a, $b], $this->json($this->request('GET', "$this->base/catalogue/paths", $learner))['data'][0]['course_ids']);
        self::assertSame([$c, $a], $view($newcomer)['course_ids']);
        self::assertSame([$a], $view($this->c->owner)['course_ids']);
    }

    public function testAtlasAssignmentKeepsDurationRequiredLessonsAndWithdrawnAccessSeparate(): void
    {
        $first = $this->course('Lire le bordereau', publish: true);
        $next = $this->course('Vérifier la salle', publish: true);
        $creator = $this->c->creator;
        $user = $this->c->learner;
        $ready = $this->readyVideo();
        $courseUrl = "$this->base/courses/$first";
        $section = $this->json($this->request('GET', $courseUrl, $creator))['data']['sections'][0];
        $lessons = "$courseUrl/sections/{$section['id']}/lessons";
        $this->request('POST', $lessons, $creator, ['type' => 'tutorial', 'request_id' => $ready['request']]);
        $pid = $this->json($this->request('POST', "$this->base/paths", $creator, ['title' => 'Atlas • Salles']))['data']['id'];
        $path = "$this->base/paths/$pid";
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first, $next]]);
        $this->request('PATCH', $path, $creator, ['ordered' => true, 'status' => 'published']);
        $follow = fn($person) => $this->json($this->request('GET', "$this->base/catalogue/paths/$pid", $person))['data'];
        $assigned = $this->request('POST', "$this->base/assignments", $creator, [
            'path' => $pid, 'target' => 'team', 'team' => (string) $this->c->team->getId(), 'mandatory' => true,
            'due_on' => date('Y-m-d', strtotime('+2 days')),
        ]);
        self::assertSame(201, $assigned->getStatusCode(), (string) $assigned->getBody());
        $initial = $follow($user);
        self::assertTrue($initial['pinned']);
        self::assertSame(9000, $initial['duration_ms']);
        self::assertSame([true, false], array_column($initial['courses'], 'enrolled'));
        $this->request('POST', $lessons, $creator, ['type' => 'tutorial', 'request_id' => $this->readyVideo()['request']]);
        self::assertSame(18000, $follow($this->c->admin)['duration_ms']);
        self::assertSame(9000, $follow($user)['duration_ms']);
        $url = "$this->base/catalogue/$first";
        $ids = array_column($this->json($this->request('GET', $url, $user))['data']['sections'][0]['lessons'], 'id');
        self::assertCount(3, $ids);
        $finish = fn(string $id) => $this->request('PUT', "$url/lessons/$id/progress", $user, ['position_ms' => 9000, 'completed' => true]);
        $finish($ids[0]);
        $finish($ids[2]);
        self::assertSame(1, $follow($user)['courses'][0]['done']);
        self::assertTrue($follow($user)['courses'][1]['locked'], 'a new lesson cannot replace a required one');
        $finish($ids[1]);
        self::assertFalse($follow($user)['courses'][1]['locked']);
        $this->request('PATCH', "$this->base/courses/$next", $creator, ['status' => 'draft']);
        $withdrawn = $follow($user);
        self::assertSame([1,2,1,false], [$withdrawn['unavailable_count'], $withdrawn['courses_count'], $withdrawn['courses_done'], $withdrawn['completed']]);
        self::assertSame([$first], $withdrawn['course_ids']);
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$next", $user)->getStatusCode());
        self::assertStringNotContainsString('Vérifier la salle', json_encode($withdrawn, JSON_UNESCAPED_UNICODE));
        $this->request('PATCH', "$this->base/courses/$next", $creator, ['status' => 'published']);
        $this->request('PATCH', $path, $creator, ['title' => 'Nouvel intitulé']);
        $due = $this->json($this->request('GET', "$this->base/assignments/mine", $user))['data'];
        self::assertSame('Atlas • Salles', $due[0]['title']);
        self::assertSame(9000, $due[0]['path']['duration_ms']);
        $this->finish($next);
        self::assertTrue($follow($user)['completed']);
        $tracking = $this->json($this->request('GET', "$this->base/tracking", $this->c->admin))['data']['rows'];
        $record = array_values(array_filter($tracking, static fn(array $r) => $r['kind'] === 'path' && $r['id'] === $pid))[0];
        self::assertSame(['Atlas • Salles', 2, 2, true], [$record['title'], $record['done'], $record['total'], $record['completed']]);
        self::assertNotNull($record['completed_at']);
    }

    public function testAtlasRequiredLessonCannotDisappearWhileAPathIsInProgress(): void
    {
        $creator = $this->c->creator;
        $student = $this->c->learner;
        $first = $this->course('Identifier le tirage', publish: true);
        $second = $this->course('Contrôler son état', publish: true);
        $pid = $this->json($this->request('POST', "$this->base/paths", $creator, ['title' => 'Atlas • Galerie']))['data']['id'];
        $path = "$this->base/paths/$pid";
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first, $second]]);
        $this->request('PATCH', $path, $creator, ['status' => 'published', 'ordered' => true]);
        $this->finish($first);
        $follow = fn() => $this->json($this->request('GET', "$this->base/catalogue/paths/$pid", $student))['data'];
        self::assertSame(1, $follow()['courses_done']);
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first]]);
        $url = "$this->base/courses/$second";
        $section = $this->json($this->request('GET', $url, $creator))['data']['sections'][0];
        $lesson = $section['lessons'][0]['id'];
        $supplement = $this->json($this->request('POST', "$url/sections/{$section['id']}/lessons", $creator, [
            'type' => 'text', 'title' => 'Exemple bonus', 'body' => 'Comparer deux coins.',
        ]))['data']['sections'][0]['lessons'][1]['id'];
        self::assertSame(200, $this->request('DELETE', "$url/lessons/$supplement", $creator)->getStatusCode());
        $remove = $this->request('DELETE', "$url/lessons/$lesson", $creator);
        self::assertSame(422, $remove->getStatusCode(), 'Removing a required lesson would strand an existing learner');
        self::assertStringContainsString('parcours', $this->json($remove)['message']);
        self::assertSame(422, $this->request('DELETE', "$url/sections/{$section['id']}", $creator)->getStatusCode());
        $this->request('PATCH', $url, $creator, ['status' => 'draft']);
        self::assertSame(422, $this->request('DELETE', $url, $creator)->getStatusCode());
        $this->request('PATCH', $url, $creator, ['status' => 'published']);
        $this->finish($second);
        self::assertTrue($follow()['completed']);
        self::assertSame(200, $this->request('DELETE', "$url/lessons/$lesson", $creator)->getStatusCode());
        self::assertTrue($follow()['completed'], 'A finished item keeps its completion date');
    }

    public function testAtlasTemporaryWithdrawalKeepsOutstandingLessonsUntilThePathIsDeleted(): void
    {
        $creator = $this->c->creator;
        $student = $this->c->learner;
        $first = $this->course('Remettre le programme', publish: true);
        $second = $this->course('Indiquer la séance de gravure', publish: true);
        $pid = $this->json($this->request('POST', "$this->base/paths", $creator, ['title' => 'Atlas • Journée des arts']))['data']['id'];
        $path = "$this->base/paths/$pid";
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first, $second]]);
        $this->request('PATCH', $path, $creator, ['status' => 'published', 'ordered' => true]);
        $this->finish($first);
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first]]);
        $url = "$this->base/courses/$second";
        $lesson = $this->json($this->request('GET', $url, $creator))['data']['sections'][0]['lessons'][0]['id'];
        $remove = fn() => $this->request('DELETE', "$url/lessons/$lesson", $creator)->getStatusCode();
        foreach (['archived', 'draft'] as $state) {
            self::assertSame(200, $this->request('PATCH', $path, $creator, ['status' => $state])->getStatusCode());
            self::assertSame(422, $remove(), "A temporarily $state path can still be reopened");
            self::assertSame(200, $this->request('PATCH', $path, $creator, ['status' => 'published'])->getStatusCode());
            $detail = $this->json($this->request('GET', "$this->base/catalogue/paths/$pid", $student))['data'];
            self::assertSame([[$first, $second], 1, false], [$detail['course_ids'], $detail['courses_done'], $detail['completed']]);
        }
        $membership = function (string $status) use ($student): void {
            $this->em()->getConnection()->executeStatement(
                'UPDATE workspace_membership SET status=? WHERE workspace_id=UUID_TO_BIN(?) AND user_id=UUID_TO_BIN(?)',
                [$status, $this->c->id(), (string) $student->getId()],
            );
        };
        $membership('suspended');
        self::assertSame(422, $remove(), 'Suspension can be undone');
        $membership('active');
        $this->request('PATCH', $path, $creator, ['status' => 'archived']);
        self::assertSame(204, $this->request('DELETE', $path, $creator)->getStatusCode());
        self::assertSame(200, $remove(), 'No pending requirement after the path itself is gone');
    }

    public function testAtlasRecognisesPriorStudyAtPublicationWithoutChangingExistingProgrammes(): void
    {
        $first = $this->course('Scanner le ticket', publish: true);
        $second = $this->course('Sélectionner la rangée', publish: true);
        $extra = $this->course('Fermer la caisse', publish: true);
        $creator = $this->c->creator;
        $user = $this->c->learner;
        $this->finish($first);
        $this->finish($second);
        $start = $this->request('POST', "$this->base/catalogue/$extra/enrollment", $this->c->admin);
        self::assertSame(200, $start->getStatusCode());
        $pid = $this->json($this->request('POST', "$this->base/paths", $creator, ['title' => 'Atlas • Salle de cinéma']))['data']['id'];
        $path = "$this->base/paths/$pid";
        $view = fn($person) => $this->json($this->request('GET', "$this->base/catalogue/paths/$pid", $person))['data'];
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first, $second]]);
        self::assertSame(200, $this->request('PATCH', $path, $creator, ['status' => 'published'])->getStatusCode());
        self::assertTrue($view($user)['pinned']);
        self::assertTrue($view($user)['completed']);
        self::assertFalse($view($this->c->admin)['pinned']);
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first, $extra, $second]]);
        $this->request('PATCH', $path, $creator, ['status' => 'archived']);
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/paths/$pid", $user)->getStatusCode());
        $this->request('PATCH', $path, $creator, ['status' => 'published', 'title' => 'Entrées et sorties']);
        self::assertSame([$first, $second], $view($user)['course_ids']);
        self::assertSame(1, $view($user)['version_number']);
        self::assertSame(2, $view($this->c->admin)['version_number']);
        self::assertSame(3, $view($this->c->owner)['version_number']);
        $all = $this->json($this->request('GET', "$this->base/certificates/mine", $user))['data'];
        self::assertSame(['Atlas • Salle de cinéma'], array_column(array_filter($all, static fn(array $c): bool => $c['kind'] === 'path'), 'title'));
    }

    public function testAtlasMigrationRecoversProgressAndAssignmentsOnlyForMembers(): void
    {
        $first = $this->course('Récupérer la clé', publish: true);
        $next = $this->course('Ouvrir la salle', publish: true);
        $creator = $this->c->creator;
        $other = $this->company('autre-atlas')->learner;
        $db = $this->connection();
        $this->finish($first);
        $pid = $this->json($this->request('POST', "$this->base/paths", $creator, ['title' => 'Atlas • Ouverture']))['data']['id'];
        $path = "$this->base/paths/$pid";
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$first, $next]]);
        $db->executeStatement(
            'INSERT INTO enrollment (id, workspace_id, course_id, user_id, started_at)
             VALUES (UUID_TO_BIN(UUID()), UUID_TO_BIN(?), UUID_TO_BIN(?), UUID_TO_BIN(?), UTC_TIMESTAMP())',
            [$this->c->id(), $first, (string) $other->getId()],
        );
        self::assertSame(200, $this->request('PATCH', $path, $creator, ['ordered' => true, 'status' => 'published'])->getStatusCode());
        $count = fn() => (int) $db->fetchOne('SELECT COUNT(*) FROM learning_path_enrollment WHERE path_id=UUID_TO_BIN(?)', [$pid]);
        self::assertSame(1, $count(), 'An external course enrollment cannot join a private path.');
        $admin = (string) $this->c->admin->getId();
        self::assertSame(201, $this->request('POST', "$this->base/assignments", $creator, [
            'path' => $pid, 'target' => 'user', 'user' => $admin, 'mandatory' => false,
        ])->getStatusCode());
        // Simulate a pre-migration assignment still waiting for permission to begin the first course.
        // These rows belong only to this rolled-back test fixture.
        $db->executeStatement('DELETE FROM enrollment WHERE user_id=UUID_TO_BIN(?) AND course_id=UUID_TO_BIN(?)', [$admin, $first]);
        $db->executeStatement('DELETE FROM learning_path_enrollment WHERE path_id=UUID_TO_BIN(?)', [$pid]);
        self::assertSame(0, $count());
        require_once __DIR__ . '/../../../migrations/Version20261220101000.php';
        $migration = new \Migrations\Version20261220101000($db, new \Psr\Log\NullLogger());
        $migration->up(new \Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) {
            $sql = trim($query->getStatement());
            if (str_starts_with($sql, 'INSERT INTO learning_path_enrollment')) {
                $db->executeStatement($sql);
            }
        }
        self::assertSame(2, $count());
        $show = fn($person) => $this->json($this->request('GET', "$this->base/catalogue/paths/$pid", $person))['data'];
        $this->request('PUT', "$path/courses", $creator, ['courses' => [$next]]);
        self::assertSame([$first, $next], $show($this->c->admin)['course_ids']);
        self::assertSame(1, $show($this->c->learner)['courses_done']);
        self::assertSame([$next], $show($this->c->owner)['course_ids']);
        self::assertSame(0, $show($this->c->admin)['courses_done']);
        self::assertSame([false, true], array_column($show($this->c->admin)['courses'], 'locked'));
    }

    /** A course of one text lesson, published unless asked. */
    private function course(string $title, bool $publish): string
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        if ($publish) {
            $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return $course['id'];
    }

    /** The learner finishes the course: its one lesson, by its button. */
    private function finish(string $course): void
    {
        $view = $this->json($this->request('GET', "$this->base/catalogue/$course", $this->c->learner))['data'];
        $lesson = $view['sections'][0]['lessons'][0]['id'];
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
    }
}
