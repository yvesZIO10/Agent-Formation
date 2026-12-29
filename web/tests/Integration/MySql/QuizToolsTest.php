<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\LlmGateway;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\ShortTitles;
use Conversation\Domain\Entities\ConversationEntity;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use Learning\Application\QuizWriter;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;

/**
 * The quiz written by the AI and from the thread (lot 6, palier 3, PR 2):
 * Haiku reads the lessons before the quiz only, and what it writes is
 * proposed, never kept. In the thread, a quiz is written at once on a draft
 * and waits for a click on a published course, where learners see it.
 */
final class QuizToolsTest extends AgentTestCase
{
    private string $thread;

    protected function setUp(): void
    {
        parent::setUp();
        $created = $this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->thread = $this->json($created)['id'];
    }

    public function testTheAiWritesFromTheLessonsBeforeTheQuizAndKeepsNothing(): void
    {
        [$path, $section, $quiz] = $this->courseWithAQuiz();
        $written = [
            ['type' => 'single', 'prompt' => 'Quel raccourci enregistre ?', 'choices' => ['Ctrl + S', 'Ctrl + P'], 'right' => [0], 'true' => false, 'accepted' => [], 'explanation' => 'Ctrl + S enregistre.'],
            ['type' => 'single', 'prompt' => 'Bancale', 'choices' => ['A', 'B'], 'right' => [5], 'true' => false, 'accepted' => [], 'explanation' => ''],
            ['type' => 'true_false', 'prompt' => 'Ctrl + P imprime.', 'choices' => ['ignoré'], 'right' => [], 'true' => true, 'accepted' => [], 'explanation' => ''],
            ['type' => 'blank', 'prompt' => 'Pour enregistrer, appuyez sur ___.', 'choices' => [], 'right' => [], 'true' => false, 'accepted' => ['Ctrl + S', 'ctrl s'], 'explanation' => ''],
            ['type' => 'multiple', 'prompt' => 'Les raccourcis vus ?', 'choices' => ['Ctrl + S', 'Ctrl + P', 'Ctrl + Z'], 'right' => [1, 0, 1], 'true' => false, 'accepted' => [], 'explanation' => ''],
        ];
        $claude = $this->fakeClaude([
            new JsonResponse(['content' => [['type' => 'text', 'text' => json_encode(['questions' => $written])]]]),
            new JsonResponse(['content' => [['type' => 'text', 'text' => json_encode(['questions' => [$written[0]]])]]]),
            new JsonResponse(['error' => ['type' => 'overloaded_error']], 529),
        ]);

        $answer = $this->request('POST', "$path/sections/$section/quiz-draft", $this->c->creator, ['lesson' => $quiz]);
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        self::assertSame([
            ['type' => 'single', 'prompt' => 'Quel raccourci enregistre ?', 'choices' => ['Ctrl + S', 'Ctrl + P'], 'answers' => [0], 'explanation' => 'Ctrl + S enregistre.'],
            ['type' => 'true_false', 'prompt' => 'Ctrl + P imprime.', 'choices' => [], 'answers' => [true], 'explanation' => ''],
            ['type' => 'blank', 'prompt' => 'Pour enregistrer, appuyez sur ___.', 'choices' => [], 'answers' => ['Ctrl + S', 'ctrl s'], 'explanation' => ''],
            ['type' => 'multiple', 'prompt' => 'Les raccourcis vus ?', 'choices' => ['Ctrl + S', 'Ctrl + P', 'Ctrl + Z'], 'answers' => [0, 1], 'explanation' => ''],
        ], $this->json($answer)['data']['questions'], 'a question the platform refuses is left out, the others kept');
        $asked = json_decode((string) $claude->requests[0]->getBody(), true);
        self::assertSame(ShortTitles::MODEL, $asked['model']);
        $content = $asked['messages'][0]['content'];
        self::assertStringContainsString('appuyez sur Ctrl + S', $content, 'the text lesson before the quiz');
        self::assertStringNotContainsString('https://exemple.test', $content, 'a link has no text to ask from');
        self::assertStringNotContainsString('Après le quiz', $content, 'a lesson after the quiz is not asked from');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_question'), 'proposed, never kept');

        // A new quiz goes at the end of its section: every lesson of it is read.
        self::assertSame(200, $this->request('POST', "$path/sections/$section/quiz-draft", $this->c->creator, [])->getStatusCode());
        self::assertStringContainsString('Après le quiz', json_decode((string) $claude->requests[1]->getBody(), true)['messages'][0]['content']);

        $failed = $this->request('POST', "$path/sections/$section/quiz-draft", $this->c->creator, ['lesson' => $quiz]);
        self::assertSame([503, 'quiz_not_written'], [$failed->getStatusCode(), $this->json($failed)['code'] ?? null]);
    }

    public function testNothingToAskFromIsSaidAndOnlyWhoBuildsTheCourseAsks(): void
    {
        [$path, $section, $quiz] = $this->courseWithAQuiz();
        $claude = $this->fakeClaude([]);
        $course = $this->json($this->request('GET', $path, $this->c->creator))['data'];
        $empty = $this->json($this->request('POST', "$path/sections", $this->c->creator, ['title' => 'Liens seulement']))['data']['sections'][1]['id'];
        $this->request('POST', "$path/sections/$empty/lessons", $this->c->creator, ['type' => 'link', 'title' => 'Un lien', 'url' => 'https://exemple.test']);

        $nothing = $this->request('POST', "$path/sections/$empty/quiz-draft", $this->c->creator, []);
        self::assertSame([422, 'invalid_programme'], [$nothing->getStatusCode(), $this->json($nothing)['code'] ?? null]);
        $elsewhere = $this->request('POST', "$path/sections/$empty/quiz-draft", $this->c->creator, ['lesson' => $quiz]);
        self::assertSame(404, $elsewhere->getStatusCode(), 'a lesson of another section');
        self::assertSame(403, $this->request('POST', "$path/sections/$section/quiz-draft", $this->c->learner, [])->getStatusCode());
        $other = $this->company('autre');
        self::assertSame(404, $this->request('POST', "/api/workspaces/{$other->id()}/courses/{$course['id']}/sections/$section/quiz-draft", $other->creator, [])->getStatusCode());
        self::assertSame([], $claude->requests, 'the AI is never asked for them');
    }

    public function testInTheThreadAQuizIsWrittenAtOnceOnADraftAndAfterAClickOnAPublishedCourse(): void
    {
        [$path, $section] = $this->courseWithAQuiz(false);
        $courseId = basename($path);
        $toolbox = $this->service(ConversationToolbox::class);
        self::assertFalse($toolbox->needsConfirmation('read_course', $this->conversation(), ['course' => $courseId]));
        self::assertFalse($toolbox->needsConfirmation('write_quiz', $this->conversation(), ['course' => $courseId]), 'a draft: no learner sees it');
        self::assertFalse($toolbox->needsConfirmation('write_quiz'), 'without its thread, the list alone');

        $question = ['type' => 'single', 'prompt' => 'Quel raccourci enregistre ?', 'choices' => ['Ctrl + S', 'Ctrl + P'], 'answers' => [0], 'explanation' => 'Ctrl + S.'];
        [$written, $failed] = $this->call('write_quiz', ['course' => $courseId, 'section' => $section, 'title' => 'Vérifions', 'questions' => [$question], 'time_limit_minutes' => 5, 'attempts_max' => 0]);
        self::assertFalse($failed, json_encode($written) ?: '');
        self::assertSame(['pass_percent' => 80, 'time_limit_s' => 300, 'attempts_max' => null, 'questions_count' => 1], $written['quiz']);
        self::assertStringContainsString('brouillon', $written['applied'], 'Claude is told where it stands');

        [$read, $failed] = $this->call('read_course', ['course' => $courseId]);
        self::assertFalse($failed, json_encode($read) ?: '');
        $lessons = $read['sections'][0]['lessons'];
        self::assertSame(['text', 'link', 'text', 'quiz'], array_column($lessons, 'type'));
        self::assertSame(['Vérifions', [$question]], [$lessons[3]['title'], array_map(static fn(array $q): array => array_diff_key($q, ['id' => 0]), $lessons[3]['quiz']['questions'])], 'its questions, right answers in, for the creator');

        // Adding a question is giving the whole list again.
        $second = ['type' => 'true_false', 'prompt' => 'Ctrl + P imprime.', 'choices' => [], 'answers' => [true], 'explanation' => ''];
        [, $failed] = $this->call('write_quiz', ['course' => $courseId, 'lesson' => $written['lesson']['id'], 'questions' => [$question, $second]]);
        self::assertFalse($failed);
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_question'));
        self::assertSame(300, (int) $this->connection()->fetchOne('SELECT time_limit_s FROM quiz'), 'a rule not given stays');

        [$refused, $failed] = $this->call('write_quiz', ['course' => $courseId, 'lesson' => $written['lesson']['id'], 'questions' => [$question, ['type' => 'single', 'prompt' => 'Sans choix', 'answers' => [0]]]]);
        self::assertTrue($failed, json_encode($refused) ?: '');
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_question'), 'a wrong question changes nothing');
        [, $failed] = $this->call('write_quiz', ['course' => $courseId, 'lesson' => $lessons[0]['id'], 'questions' => [$question]]);
        self::assertTrue($failed, 'a text lesson has no quiz');

        $published = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        self::assertTrue($toolbox->needsConfirmation('write_quiz', $this->conversation(), ['course' => $courseId]), 'published: its learners see it at once');
        self::assertFalse($toolbox->needsConfirmation('read_course', $this->conversation(), ['course' => $courseId]));
    }

    public function testOnlyTheCreatorOfTheThreadAndOnlyInItsCompany(): void
    {
        [$path, $section] = $this->courseWithAQuiz(false);
        $other = $this->company('autre');
        $theirs = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data'];
        $question = ['type' => 'true_false', 'prompt' => 'Vrai ?', 'answers' => [true]];

        [, $failed] = $this->call('read_course', ['course' => $theirs['id']]);
        self::assertTrue($failed, 'their course from our thread');
        [, $failed] = $this->call('write_quiz', ['course' => $theirs['id'], 'section' => $theirs['sections'][0]['id'], 'questions' => [$question]]);
        self::assertTrue($failed);
        [, $failed] = $this->call('write_quiz', ['course' => basename($path), 'section' => $theirs['sections'][0]['id'], 'questions' => [$question]]);
        self::assertTrue($failed, 'their section in our course');
        self::assertFalse($this->service(ConversationToolbox::class)->needsConfirmation('write_quiz', $this->conversation(), ['course' => $theirs['id']]));

        foreach ([$this->c->learner, $this->c->admin] as $who) {
            [, $failed] = $this->call('write_quiz', ['course' => basename($path), 'section' => $section, 'questions' => [$question]], $who);
            self::assertTrue($failed, 'only the creator of the thread');
            [, $failed] = $this->call('read_course', ['course' => basename($path)], $who);
            self::assertTrue($failed);
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz'));
    }

    /**
     * A draft course: a text, a link, the quiz (when asked), then a text after it.
     *
     * @return array{0:string,1:string,2:?string} its path, its section, its quiz lesson
     */
    private function courseWithAQuiz(bool $withQuiz = true): array
    {
        $course = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/courses", $this->c->creator, ['title' => 'Enregistrer']))['data'];
        $path = "/api/workspaces/{$this->c->id()}/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $add = fn(array $lesson): array => $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, $lesson))['data'];
        $add(['type' => 'text', 'title' => 'Enregistrer', 'body' => "## Le raccourci\n\nPour enregistrer, appuyez sur **Ctrl + S**."]);
        $add(['type' => 'link', 'title' => 'Un lien', 'url' => 'https://exemple.test']);
        $quiz = null;
        if ($withQuiz) {
            $view = $add(['type' => 'quiz', 'title' => 'Quiz']);
            $quiz = end($view['sections'][0]['lessons'])['id'];
        }
        $add(['type' => 'text', 'title' => 'Ensuite', 'body' => 'Après le quiz, on imprime.']);

        return [$path, $section, $quiz];
    }

    /** @param list<mixed> $answers */
    private function fakeClaude(array $answers): FakeGuardedClient
    {
        $claude = new FakeGuardedClient($answers);
        // A gateway of its own: the shared one serves the tests after this one.
        $gateway = clone $this->service(LlmGateway::class);
        (new ReflectionProperty(LlmGateway::class, 'relay'))->setValue($gateway, new ClaudeRelay($claude, new RequestFactory(), new StreamFactory(), 'sk-ant-only-for-this-test'));
        (new ReflectionProperty(QuizWriter::class, 'llm'))->setValue($this->service(QuizWriter::class), $gateway);

        return $claude;
    }

    private function conversation(): ConversationEntity
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($this->thread));
        self::assertNotNull($conversation);

        return $conversation;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function call(string $tool, array $input = [], ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->conversation();
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        self::assertNotNull($user);
        $this->scope()->reset();
        $this->scope()->enter($conversation->getWorkspace(), $user);
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }
}
