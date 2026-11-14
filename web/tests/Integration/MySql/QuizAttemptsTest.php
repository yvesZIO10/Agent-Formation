<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Taking a quiz (lot 6, palier 3, PR 3): the questions come at the start of
 * an attempt, never their answers; the platform marks, checks the clock and
 * counts the attempts; a passed quiz finishes its lesson, and stays passed.
 */
final class QuizAttemptsTest extends AgentTestCase
{
    private const SECRET = 'Explication-secrète-de-la-correction';

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testALearnerTakesTheQuizAndPassingItFinishesItsLesson(): void
    {
        [$course, $quiz] = $this->course(['attempts_max' => 2, 'pass_percent' => 75]);
        $path = "$this->base/catalogue/$course/lessons/$quiz/quiz";

        $before = $this->request('GET', $path, $this->c->learner);
        self::assertSame(200, $before->getStatusCode(), (string) $before->getBody());
        self::assertSame([null, 2, 0, 4], [$this->json($before)['data']['open'], $this->json($before)['data']['attempts_left'], $this->json($before)['data']['attempts_used'], $this->json($before)['data']['questions_count']]);
        self::assertStringNotContainsString('Imprimer', (string) $before->getBody(), 'no question before the attempt starts');

        $started = $this->request('POST', "$path/attempts", $this->c->learner);
        self::assertSame(200, $started->getStatusCode(), (string) $started->getBody());
        $open = $this->json($started)['data']['open'];
        self::assertSame(['single', 'multiple', 'true_false', 'blank'], array_column($open['questions'], 'type'));
        self::assertSame(['id', 'type', 'prompt', 'choices'], array_keys($open['questions'][0]), 'never the answers');
        self::assertStringNotContainsString(self::SECRET, (string) $started->getBody());
        self::assertSame($open['id'], $this->json($this->request('POST', "$path/attempts", $this->c->learner))['data']['open']['id'], 'the open attempt, not a new one');
        [$single, $multiple, $trueFalse, $blank] = array_column($open['questions'], 'id');

        // Two right of four: 50 %, under 75.
        $failed = $this->json($this->request('POST', "$path/attempts/{$open['id']}", $this->c->learner, ['answers' => [
            $single => 1, $multiple => [0], $trueFalse => false, $blank => ' Ctrl  +  S ',
        ]]));
        self::assertSame([50, false, 1], [$failed['data']['last']['score_percent'], $failed['data']['last']['passed'], $failed['data']['attempts_left']]);
        self::assertSame([false, false, true, true], array_column($failed['data']['last']['correction'], 'right'), 'spaces too many do not count');
        self::assertSame(self::SECRET, $failed['data']['last']['correction'][0]['explanation'], 'the correction comes once handed in');
        self::assertFalse($failed['course']['progress'][$quiz]['completed'], 'a failed quiz does not finish its lesson');
        $again = $this->request('POST', "$path/attempts/{$open['id']}", $this->c->learner, ['answers' => []]);
        self::assertSame([409, 'quiz_attempt_closed'], [$again->getStatusCode(), $this->json($again)['code'] ?? null]);

        $second = $this->json($this->request('POST', "$path/attempts", $this->c->learner))['data']['open'];
        $passed = $this->json($this->request('POST', "$path/attempts/{$second['id']}", $this->c->learner, ['answers' => [
            $single => 0, $multiple => [2, 0], $trueFalse => false, $blank => 'ctrl + s',
        ]]));
        self::assertSame([100, true, true, 0], [$passed['data']['last']['score_percent'], $passed['data']['passed'], $passed['course']['progress'][$quiz]['completed'], $passed['data']['attempts_left']]);

        $none = $this->request('POST', "$path/attempts", $this->c->learner);
        self::assertSame([409, 'quiz_no_attempt_left'], [$none->getStatusCode(), $this->json($none)['code'] ?? null]);

        // The quiz changed after: passed it stays.
        $changed = $this->request('PATCH', "$this->base/courses/$course/lessons/$quiz", $this->c->creator, ['quiz' => ['questions' => [
            ['type' => 'true_false', 'prompt' => 'Nouvelle ?', 'answers' => [true]],
        ]]]);
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        $now = $this->json($this->request('GET', $path, $this->c->learner))['data'];
        self::assertSame([true, 100], [$now['passed'], $now['best_percent']]);
        self::assertTrue($this->json($this->request('GET', "$this->base/catalogue/$course", $this->c->learner))['data']['progress'][$quiz]['completed']);
    }

    public function testThePlatformKeepsTheClock(): void
    {
        [$course, $quiz] = $this->course(['time_limit_s' => 60]);
        $path = "$this->base/catalogue/$course/lessons/$quiz/quiz";
        $open = $this->json($this->request('POST', "$path/attempts", $this->c->learner))['data']['open'];
        self::assertSame(60, $open['deadline_at'] - $open['started_at']);
        [$single, $multiple, $trueFalse, $blank] = array_column($open['questions'], 'id');
        $right = [$single => 0, $multiple => [0, 2], $trueFalse => false, $blank => 'Ctrl + S'];

        // Handed in two minutes late: nothing it says is counted.
        $this->connection()->executeStatement('UPDATE quiz_attempt SET started_at = started_at - INTERVAL 3 MINUTE, deadline_at = deadline_at - INTERVAL 3 MINUTE');
        $late = $this->json($this->request('POST', "$path/attempts/{$open['id']}", $this->c->learner, ['answers' => $right]))['data'];
        self::assertSame([0, false, true], [$late['last']['score_percent'], $late['last']['passed'], $late['last']['late']]);

        // Within the grace of the network, it is.
        $open = $this->json($this->request('POST', "$path/attempts", $this->c->learner))['data']['open'];
        $this->connection()->executeStatement('UPDATE quiz_attempt SET deadline_at = NOW() - INTERVAL 5 SECOND WHERE submitted_at IS NULL');
        $inTime = $this->json($this->request('POST', "$path/attempts/{$open['id']}", $this->c->learner, ['answers' => array_combine(array_column($open['questions'], 'id'), array_values($right))]))['data'];
        self::assertSame([100, false], [$inTime['last']['score_percent'], $inTime['last']['late']]);

        // An attempt left open past its clock is closed, empty, when one comes back.
        $this->request('POST', "$path/attempts", $this->c->learner);
        $this->connection()->executeStatement('UPDATE quiz_attempt SET deadline_at = NOW() - INTERVAL 1 MINUTE WHERE submitted_at IS NULL');
        $back = $this->json($this->request('GET', $path, $this->c->learner))['data'];
        self::assertSame([null, 0, true], [$back['open'], $back['last']['score_percent'], $back['last']['late']]);
        self::assertTrue($back['passed'], 'the passed attempt stays');
    }

    public function testOnlyWhoMayFollowTheCourseAndEachTheirOwnAttempts(): void
    {
        [$course, $quiz, $text] = $this->course([]);
        $path = "$this->base/catalogue/$course/lessons/$quiz/quiz";
        $open = $this->json($this->request('POST', "$path/attempts", $this->c->learner))['data']['open'];

        $theirs = $this->request('POST', "$path/attempts/{$open['id']}", $this->c->creator, ['answers' => []]);
        self::assertSame(409, $theirs->getStatusCode(), 'the attempt of another person');
        self::assertNull($this->json($this->request('GET', $path, $this->c->creator))['data']['open'], 'each their own attempts');
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$course/lessons/$text/quiz", $this->c->learner)->getStatusCode(), 'a text has no quiz');
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', "/api/workspaces/{$other->id()}/catalogue/$course/lessons/$quiz/quiz", $other->learner)->getStatusCode());
        self::assertSame(401, $this->request('GET', $path, null)->getStatusCode());

        [$draft, $draftQuiz] = $this->course([], publish: false);
        self::assertSame(404, $this->request('POST', "$this->base/catalogue/$draft/lessons/$draftQuiz/quiz/attempts", $this->c->learner)->getStatusCode(), 'a draft');
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_attempt'));
    }

    public function testThePreviewOfTheCreatorIsMarkedAndNothingKept(): void
    {
        [$course, $quiz] = $this->course([]);
        $questions = $this->json($this->request('GET', "$this->base/courses/$course/lessons/$quiz/quiz", $this->c->creator))['data']['questions'];
        self::assertCount(4, $questions);
        $ids = array_column($this->json($this->request('POST', "$this->base/catalogue/$course/lessons/$quiz/quiz/attempts", $this->c->creator))['data']['open']['questions'], 'id');
        $this->connection()->executeStatement('DELETE FROM quiz_attempt');

        $checked = $this->request('POST', "$this->base/courses/$course/lessons/$quiz/quiz/check", $this->c->creator, ['answers' => [$ids[0] => 0, $ids[2] => false]]);
        self::assertSame(200, $checked->getStatusCode(), (string) $checked->getBody());
        self::assertSame([50, false], [$this->json($checked)['data']['score_percent'], $this->json($checked)['data']['passed']]);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_attempt'), 'nothing kept');
        self::assertSame(403, $this->request('POST', "$this->base/courses/$course/lessons/$quiz/quiz/check", $this->c->learner, ['answers' => []])->getStatusCode());
    }

    /**
     * A course with a text then a quiz of four questions, published unless asked.
     *
     * @param array<string,mixed> $rules
     * @return array{0:string,1:string,2:string} the course, its quiz lesson, its text lesson
     */
    private function course(array $rules, bool $publish = true): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Enregistrer']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Le raccourci', 'body' => 'Ctrl + S.']);
        $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'quiz', 'quiz' => $rules + ['questions' => [
            ['type' => 'single', 'prompt' => 'Quel raccourci enregistre ?', 'choices' => ['Ctrl + S', 'Imprimer'], 'answers' => [0], 'explanation' => self::SECRET],
            ['type' => 'multiple', 'prompt' => 'Lesquels enregistrent ?', 'choices' => ['Ctrl + S', 'Ctrl + P', 'F12'], 'answers' => [0, 2], 'explanation' => ''],
            ['type' => 'true_false', 'prompt' => 'Ctrl + P enregistre.', 'answers' => [false]],
            ['type' => 'blank', 'prompt' => 'Pour enregistrer : ___.', 'answers' => ['Ctrl + S']],
        ]]]))['data'];
        [$text, $quiz] = array_column($view['sections'][0]['lessons'], 'id');
        if ($publish) {
            $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
            self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());
        }

        return [$course['id'], $quiz, $text];
    }
}
