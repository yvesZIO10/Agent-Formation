<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

/**
 * Lot 6, palier 3, PR 1 : the quiz, a kind of lesson. Its creator writes its
 * rules and its questions of four kinds; what is wrong is refused whole. The
 * right answers are read by who builds the course alone: a learner never
 * receives them, and another company finds nothing.
 */
final class QuizzesTest extends AgentTestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    /** @return list<array<string,mixed>> */
    private static function questions(): array
    {
        return [
            ['type' => 'single', 'prompt' => 'Où se trouve le menu Fichier ?', 'choices' => ['En haut', ' En bas '], 'answers' => [0], 'explanation' => 'Tout en haut à gauche.'],
            ['type' => 'multiple', 'prompt' => 'Quels formats ?', 'choices' => ['PDF', 'DOCX', 'MP3'], 'answers' => [1, 0], 'explanation' => ''],
            ['type' => 'true_false', 'prompt' => 'Ctrl+S enregistre.', 'answers' => [true], 'explanation' => ''],
            ['type' => 'blank', 'prompt' => 'Pour enregistrer, tapez ___.', 'answers' => [' Ctrl+S ', '', 'Ctrl S'], 'explanation' => ''],
        ];
    }

    /** @return array{0:string,1:string,2:string} the path of a course, of its first section and of its quiz lesson */
    private function course(): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Avec un quiz']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'À lire']);
        $added = $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'quiz']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $quiz = $this->json($added)['data']['sections'][0]['lessons'][1];
        self::assertSame(
            ['quiz', 'Quiz', ['pass_percent' => 80, 'time_limit_s' => null, 'attempts_max' => null, 'questions_count' => 0]],
            [$quiz['type'], $quiz['title'], $quiz['quiz']],
            'a quiz opens with its rules by default and no question',
        );

        return [$path, $section, $quiz['id']];
    }

    public function testAQuizIsWrittenWithItsRulesAndItsQuestions(): void
    {
        [$path, , $lesson] = $this->course();
        self::assertSame(422, $this->request('PATCH', $path, $this->c->creator, ['status' => 'published'])->getStatusCode(), 'a quiz without a question is not published');

        $written = $this->request('PATCH', "$path/lessons/$lesson", $this->c->creator, [
            'title' => 'Vérifiez vos acquis',
            'quiz' => ['pass_percent' => 75, 'time_limit_s' => 600, 'attempts_max' => 3, 'questions' => self::questions()],
        ]);
        self::assertSame(200, $written->getStatusCode(), (string) $written->getBody());
        $summary = $this->json($written)['data']['sections'][0]['lessons'][1];
        self::assertSame(['Vérifiez vos acquis', ['pass_percent' => 75, 'time_limit_s' => 600, 'attempts_max' => 3, 'questions_count' => 4]], [$summary['title'], $summary['quiz']]);

        $quiz = $this->json($this->request('GET', "$path/lessons/$lesson/quiz", $this->c->creator))['data'];
        self::assertSame([75, 600, 3], [$quiz['pass_percent'], $quiz['time_limit_s'], $quiz['attempts_max']]);
        self::assertSame(
            [
                ['single', ['En haut', 'En bas'], [0]],
                ['multiple', ['PDF', 'DOCX', 'MP3'], [0, 1]],
                ['true_false', [], [true]],
                ['blank', [], ['Ctrl+S', 'Ctrl S']],
            ],
            array_map(static fn(array $q): array => [$q['type'], $q['choices'], $q['answers']], $quiz['questions']),
            'kept in order, choices and answers cleaned',
        );
        self::assertSame('Tout en haut à gauche.', $quiz['questions'][0]['explanation']);

        // Written again: the rules sent change, the others stay; the questions are replaced as a whole.
        $this->request('PATCH', "$path/lessons/$lesson", $this->c->creator, ['quiz' => ['time_limit_s' => null, 'questions' => [self::questions()[2]]]]);
        $again = $this->json($this->request('GET', "$path/lessons/$lesson/quiz", $this->c->creator))['data'];
        self::assertSame([75, null, 3, ['true_false']], [$again['pass_percent'], $again['time_limit_s'], $again['attempts_max'], array_column($again['questions'], 'type')]);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_question'));

        self::assertSame('published', $this->json($this->request('PATCH', $path, $this->c->creator, ['status' => 'published']))['data']['status']);

        // A copy of the course has its own quiz, the same.
        $copy = $this->json($this->request('POST', "$path/duplicate", $this->c->creator))['data'];
        $copied = $copy['sections'][0]['lessons'][1];
        self::assertNotSame($lesson, $copied['id']);
        $theCopy = $this->json($this->request('GET', "$this->base/courses/{$copy['id']}/lessons/{$copied['id']}/quiz", $this->c->creator))['data'];
        $bare = static fn(array $questions): array => array_map(static fn(array $q): array => array_diff_key($q, ['id' => 0]), $questions);
        self::assertSame([$bare($again['questions']), 75], [$bare($theCopy['questions']), $theCopy['pass_percent']]);

        // The lesson gone, its quiz and its questions go with it.
        $this->request('DELETE', "$this->base/courses/{$copy['id']}/lessons/{$copied['id']}", $this->c->creator);
        self::assertSame([1, 1], [(int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz'), (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM quiz_question')]);
    }

    public function testAWrongQuizIsRefusedWholeAndKeepsWhatItHad(): void
    {
        [$path, , $lesson] = $this->course();
        $this->request('PATCH', "$path/lessons/$lesson", $this->c->creator, ['quiz' => ['questions' => self::questions()]]);
        $q = self::questions();

        $wrong = [
            'a pass mark of 0' => ['pass_percent' => 0],
            'a pass mark over 100' => ['pass_percent' => 101],
            'a clock of 10 seconds' => ['time_limit_s' => 10],
            'no attempt' => ['attempts_max' => 0],
            'a number as a text' => ['pass_percent' => '80'],
            'an unknown kind' => ['questions' => [['type' => 'essay', 'prompt' => 'Racontez.']]],
            'no prompt' => ['questions' => [['prompt' => ' '] + $q[0]]],
            'one choice' => ['questions' => [['choices' => ['Seul']] + $q[0]]],
            'an empty choice' => ['questions' => [['choices' => ['Un', ' ']] + $q[0]]],
            'two right answers to a single choice' => ['questions' => [['answers' => [0, 1]] + $q[0]]],
            'no right answer' => ['questions' => [['answers' => []] + $q[1]]],
            'an answer out of the choices' => ['questions' => [['answers' => [3]] + $q[1]]],
            'neither true nor false' => ['questions' => [['answers' => ['vrai']] + $q[2]]],
            'a blank without ___' => ['questions' => [['prompt' => 'Pour enregistrer, tapez.'] + $q[3]]],
            'a blank without an answer' => ['questions' => [['answers' => [' ']] + $q[3]]],
            'one good question, one wrong' => ['questions' => [$q[0], ['prompt' => ''] + $q[1]]],
            'too many questions' => ['questions' => array_fill(0, 51, $q[2])],
        ];
        foreach ($wrong as $why => $quiz) {
            $refused = $this->request('PATCH', "$path/lessons/$lesson", $this->c->creator, ['quiz' => $quiz]);
            self::assertSame(422, $refused->getStatusCode(), "$why: " . $refused->getBody());
        }
        $kept = $this->json($this->request('GET', "$path/lessons/$lesson/quiz", $this->c->creator))['data'];
        self::assertSame([80, 4], [$kept['pass_percent'], count($kept['questions'])], 'nothing refused was kept');
    }

    public function testTheAnswersAreReadByTheBuilderAloneAndAQuizIsNotFinishedByTheButton(): void
    {
        [$path, , $lesson] = $this->course();
        $this->request('PATCH', "$path/lessons/$lesson", $this->c->creator, ['quiz' => ['questions' => self::questions()]]);
        $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        $quizPath = "$path/lessons/$lesson/quiz";

        self::assertSame(200, $this->request('GET', $quizPath, $this->c->admin)->getStatusCode());
        self::assertSame(403, $this->request('GET', $quizPath, $this->c->learner)->getStatusCode(), 'a learner never reads the answers');
        self::assertSame(401, $this->request('GET', $quizPath, null)->getStatusCode());
        $other = $this->company('autre');
        self::assertSame(404, $this->request('GET', $quizPath, $other->creator)->getStatusCode());
        self::assertSame(404, $this->request('GET', str_replace($this->c->id(), $other->id(), $quizPath), $other->creator)->getStatusCode());

        // A text lesson has no quiz.
        $text = $this->json($this->request('GET', $path, $this->c->creator))['data']['sections'][0]['lessons'][0]['id'];
        self::assertSame(404, $this->request('GET', "$path/lessons/$text/quiz", $this->c->creator)->getStatusCode());

        // What the learner reads of the course: the rules of the quiz, never a question nor an answer.
        $course = substr($path, strrpos($path, '/') + 1);
        $read = $this->request('GET', "$this->base/catalogue/$course", $this->c->learner);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getBody());
        $seen = $this->json($read)['data']['sections'][0]['lessons'][1];
        self::assertSame(['pass_percent' => 80, 'time_limit_s' => null, 'attempts_max' => null, 'questions_count' => 4], $seen['quiz']);
        foreach (['Où se trouve le menu Fichier', 'Tout en haut', 'Ctrl+S', 'DOCX'] as $secret) {
            self::assertStringNotContainsString($secret, (string) $read->getBody(), "the learner does not receive « $secret »");
        }

        // The button that finishes a PDF does not finish a quiz: it is passed.
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
        $progress = $this->json($this->request('GET', "$this->base/catalogue/$course", $this->c->learner))['data']['progress'];
        self::assertFalse($progress[$lesson]['completed'] ?? false);
    }
}
