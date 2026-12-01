<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * A course from the thread (lot 6, palier 1, PR 5): the library is read
 * without a click; building and publishing wait for one. Only tutorials and
 * courses of the company of the thread, only by its creator.
 */
final class CourseToolsTest extends AgentTestCase
{
    private string $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $created = $this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->thread = $this->json($created)['id'];
    }

    public function testBuildingAndPublishingWaitForAClickReadingDoesNot(): void
    {
        $toolbox = $this->service(ConversationToolbox::class);
        self::assertTrue($toolbox->needsConfirmation('build_course'));
        self::assertTrue($toolbox->needsConfirmation('publish_course'));
        self::assertFalse($toolbox->needsConfirmation('find_tutorials'));
        self::assertContains('find_tutorials', array_column($toolbox->definitions(), 'name'));
    }

    public function testFromTheTutorialsToAPublishedCourse(): void
    {
        $first = $this->readyVideo()['request'];
        $second = $this->readyVideo()['request'];
        $this->request('PATCH', "/api/workspaces/{$this->c->id()}/library/$first", $this->c->creator, ['title' => 'Créer un tableau croisé']);

        [$found, $failed] = $this->call('find_tutorials', ['query' => 'TABLEAU croisé']);
        self::assertFalse($failed, json_encode($found) ?: '');
        self::assertSame([$first], array_column($found['tutorials'], 'id'), 'the words of the title, in any case');
        self::assertCount(2, $this->call('find_tutorials')[0]['tutorials']);

        [$built, $failed] = $this->call('build_course', [
            'title' => 'Facturer avec Excel',
            'objectives' => ['Créer un tableau croisé'],
            'level' => 'beginner',
            'sections' => [['title' => 'Les bases', 'tutorials' => [$first]], ['title' => 'Pour aller plus loin', 'tutorials' => [$second, $first]]],
        ]);
        self::assertFalse($failed, json_encode($built) ?: '');
        self::assertSame(['draft', 3], [$built['course']['status'], $built['course']['lessons']]);
        $course = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/courses/{$built['course']['id']}", $this->c->creator))['data'];
        self::assertSame(['Les bases', 'Pour aller plus loin'], array_column($course['sections'], 'title'));
        self::assertSame('Créer un tableau croisé', $course['sections'][0]['lessons'][0]['title'], 'a lesson takes the title of its tutorial');
        self::assertSame(['beginner', ['Créer un tableau croisé']], [$course['level'], $course['objectives']]);
        self::assertSame([['id' => $built['course']['id'], 'title' => 'Facturer avec Excel', 'status' => 'draft', 'lessons' => 3, 'planned_count' => 0]], $this->call('find_tutorials', ['query' => 'excel'])[0]['courses']);

        [$published, $failed] = $this->call('publish_course', ['course' => $built['course']['id']]);
        self::assertFalse($failed, json_encode($published) ?: '');
        self::assertSame('published', $this->connection()->fetchOne('SELECT status FROM course'));
    }

    public function testAWrongTutorialLeavesNoCourseBehind(): void
    {
        $ready = $this->readyVideo()['request'];
        $waiting = $this->trainingRequest();

        foreach ([
            'no video ready' => [['title' => 'S', 'tutorials' => [$ready, $waiting]]],
            'unknown' => [['title' => 'S', 'tutorials' => [(string) new Id()]]],
            'empty section' => [['title' => 'S', 'tutorials' => [$ready]], ['title' => 'Vide', 'tutorials' => []]],
            'no section' => [],
        ] as $case => $sections) {
            [, $failed] = $this->call('build_course', ['title' => 'Bancale', 'sections' => $sections]);
            self::assertTrue($failed, $case);
        }
        [, $failed] = $this->call('build_course', ['title' => str_repeat('a', 121), 'sections' => [['title' => 'S', 'tutorials' => [$ready]]]]);
        self::assertTrue($failed, 'title too long');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course_section'));
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM lesson'));
    }

    public function testAnEmptyCourseIsNotPublished(): void
    {
        $course = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/courses", $this->c->creator, ['title' => 'Vide']))['data'];

        [, $failed] = $this->call('publish_course', ['course' => $course['id']]);
        self::assertTrue($failed);
        self::assertSame('draft', $this->connection()->fetchOne('SELECT status FROM course'));
    }

    public function testOnlyTheCreatorOfTheThreadAndOnlyInItsCompany(): void
    {
        $ours = $this->readyVideo()['request'];
        $other = $this->company('autre');
        $theirs = $this->readyVideo($other)['request'];
        $theirCourse = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data'];
        $this->request('POST', "/api/workspaces/{$other->id()}/courses/{$theirCourse['id']}/sections/{$theirCourse['sections'][0]['id']}/lessons", $other->creator, ['type' => 'tutorial', 'request_id' => $theirs]);

        [$found] = $this->call('find_tutorials');
        self::assertSame([$ours], array_column($found['tutorials'], 'id'), 'their tutorial is not in our library');
        self::assertSame([], $found['courses']);

        [, $failed] = $this->call('build_course', ['title' => 'Volée', 'sections' => [['title' => 'S', 'tutorials' => [$theirs]]]]);
        self::assertTrue($failed, 'their tutorial in our course');
        [, $failed] = $this->call('publish_course', ['course' => $theirCourse['id']]);
        self::assertTrue($failed, 'their course from our thread');
        self::assertSame('draft', $this->connection()->fetchOne('SELECT status FROM course WHERE title = ?', ['La leur']));

        foreach ([$this->c->learner, $this->c->admin] as $who) {
            [, $failed] = $this->call('build_course', ['title' => 'Pas mon fil', 'sections' => [['title' => 'S', 'tutorials' => [$ours]]]], $who);
            self::assertTrue($failed, 'only the creator of the thread');
            [, $failed] = $this->call('find_tutorials', [], $who);
            self::assertTrue($failed);
        }
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM course'));
    }

    /**
     * A tool run as the platform runs it: in the company of the thread, entered by the request.
     *
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function call(string $tool, array $input = [], ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        self::assertNotNull($conversation);
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        self::assertNotNull($user);
        // A new request: the worker of a test may have left the scope global.
        $this->scope()->reset();
        $this->scope()->enter($conversation->getWorkspace(), $user);
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }
}
