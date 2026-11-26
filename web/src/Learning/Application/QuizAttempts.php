<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\QuizAttemptEntity;
use Learning\Domain\Entities\QuizAttemptGrantEntity;
use Learning\Domain\Entities\QuizEntity;
use Learning\Domain\Entities\QuizQuestionEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Taking a quiz (lot 6, palier 3, PR 3). The questions are given at the
 * start of an attempt, without their answers; the platform marks what is
 * handed in, checks the clock, and gives the correction then only.
 */
class QuizAttempts
{
    /** What the network may take on top of the clock. */
    public const GRACE_S = 10;

    public function __construct(
        private EntityManagerInterface $em,
        private Quizzes $quizzes,
        private XapiConnector $xapi,
    ) {
    }

    /**
     * Where a person stands: the rules, the attempts used and left, the
     * last correction; and the questions while an attempt is open.
     *
     * @return array<string,mixed>
     */
    public function state(LessonEntity $lesson, UserEntity $user): array
    {
        $quiz = $this->quizzes->of($lesson);
        $attempts = $this->attempts($quiz, $user);
        $open = null;
        foreach ($attempts as $attempt) {
            if ($attempt->isOpen()) {
                $open = $this->expired($attempt) ? $this->close($attempt) : $attempt;
            }
        }
        $done = array_values(array_filter($attempts, static fn(QuizAttemptEntity $a): bool => !$a->isOpen()));
        $last = end($done) ?: null;
        $max = $quiz->getAttemptsMax();
        // The attempts granted one by one by who follows the person (palier 4, PR 3) come on top.
        $max = $max === null ? null : $max + $this->granted($quiz, $user);

        return $this->quizzes->rules($quiz) + [
            'attempts_used' => count($attempts),
            'attempts_left' => $max === null ? null : max(0, $max - count($attempts)),
            'passed' => array_filter($done, static fn(QuizAttemptEntity $a): bool => $a->isPassed()) !== [],
            'best_percent' => $done === [] ? null : max(array_map(static fn(QuizAttemptEntity $a): int => (int) $a->getScorePercent(), $done)),
            'last' => $last === null ? null : [
                'id' => (string) $last->getId(),
                'score_percent' => $last->getScorePercent(),
                'passed' => $last->isPassed(),
                'late' => $last->isLate(),
                'correction' => $last->getCorrection(),
            ],
            'open' => $open?->isOpen() ? [
                'id' => (string) $open->getId(),
                'started_at' => $open->getStartedAt()->getTimestamp(),
                'deadline_at' => $open->getDeadlineAt()?->getTimestamp(),
                // What is left of the clock, said by the platform: the clock of the browser may be off.
                'remaining_s' => $open->getDeadlineAt() === null ? null : max(0, $open->getDeadlineAt()->getTimestamp() - time()),
                'questions' => $this->asked($quiz),
            ] : null,
        ];
    }

    /** A new attempt, or the one still open. */
    public function start(LessonEntity $lesson, UserEntity $user): void
    {
        $state = $this->state($lesson, $user);
        if ($state['open'] !== null) {
            return;
        }
        if ($state['attempts_left'] === 0) {
            throw new RuntimeException('No attempt left.');
        }
        if ($state['questions_count'] === 0) {
            throw new RuntimeException('This quiz has no question yet.');
        }
        $this->em->persist(new QuizAttemptEntity($this->quizzes->of($lesson), $user));
        $this->em->flush();
    }

    /**
     * The attempt handed in and marked. After the clock and its grace, nothing it says is counted.
     *
     * @param array<mixed> $answers by question id
     * @return bool whether it passed
     */
    public function handIn(LessonEntity $lesson, UserEntity $user, string $attemptId, array $answers): bool
    {
        $quiz = $this->quizzes->of($lesson);
        $attempt = null;
        foreach ($this->attempts($quiz, $user) as $one) {
            if ((string) $one->getId() === $attemptId) {
                $attempt = $one;
            }
        }
        if ($attempt === null || !$attempt->isOpen()) {
            throw new RuntimeException('This attempt is already handed in.');
        }
        $late = $this->expired($attempt);
        [$correction, $score] = $this->mark($quiz, $late ? [] : $answers);
        $passed = $score >= $quiz->getPassPercent();
        // What is kept of the answers: those of its questions, as they were marked.
        $attempt->handIn(array_column($correction, 'given', 'id'), $correction, $score, $passed, $late);
        $this->em->flush();
        $this->xapi->recordQuizAttempt($lesson, $user, $score, $passed);

        return $passed;
    }

    /**
     * The correction and the score of answers, by question id: what the preview of the creator
     * shows too, without keeping anything.
     *
     * @param array<mixed> $answers
     * @return array{0: list<array<string,mixed>>, 1: int}
     */
    public function mark(QuizEntity $quiz, array $answers): array
    {
        $questions = $this->quizzes->questions($quiz);
        $right = 0;
        $correction = [];
        foreach ($questions as $q) {
            $given = self::clean($answers[(string) $q->getId()] ?? null);
            $ok = $q->isRight($given);
            $right += (int) $ok;
            $correction[] = [
                'id' => (string) $q->getId(),
                'type' => $q->getType(),
                'prompt' => $q->getPrompt(),
                'choices' => $q->getChoices(),
                'given' => $given,
                'answers' => $q->getAnswers(),
                'right' => $ok,
                'explanation' => $q->getExplanation(),
            ];
        }

        return [$correction, $questions === [] ? 0 : intdiv($right * 100, count($questions))];
    }

    /** An answer as it may be: a rank, true or false, a word, or ranks; anything else is no answer. */
    private static function clean(mixed $given): mixed
    {
        return match (true) {
            is_int($given), is_bool($given) => $given,
            is_string($given) => mb_substr(trim($given), 0, QuizQuestionEntity::CHOICE_MAX),
            is_array($given) => array_slice(array_values(array_filter($given, 'is_int')), 0, QuizQuestionEntity::CHOICES_MAX),
            default => null,
        };
    }

    /**
     * One attempt more on a quiz whose attempts are spent and not passed, granted by who follows
     * the person; refused otherwise: there is nothing to reopen.
     *
     * @throws RuntimeException
     */
    public function grant(LessonEntity $lesson, UserEntity $user, UserEntity $by): void
    {
        $state = $this->state($lesson, $user);
        // An attempt still open is not a blocked quiz: the person is taking it.
        if ($state['passed'] || $state['open'] !== null || $state['attempts_left'] !== 0) {
            throw new RuntimeException('This quiz is not blocked for this person: there is no attempt to grant.');
        }
        $this->em->persist(new QuizAttemptGrantEntity($this->quizzes->of($lesson), $user, $by));
        $this->em->flush();
    }

    /** The attempts granted to a person on a quiz. */
    public function granted(QuizEntity $quiz, UserEntity $user): int
    {
        return $this->em->getRepository(QuizAttemptGrantEntity::class)->count(['quiz' => $quiz, 'user' => $user]);
    }

    /** Whether a person passed the quiz of a lesson, once at least. */
    public function passed(LessonEntity $lesson, UserEntity $user): bool
    {
        return $this->em->getRepository(QuizAttemptEntity::class)->findOneBy(['quiz' => $this->quizzes->of($lesson), 'user' => $user, 'passed' => true]) !== null;
    }

    /**
     * The questions as a learner is asked them: never their answers nor their explanation.
     *
     * @return list<array<string,mixed>>
     */
    private function asked(QuizEntity $quiz): array
    {
        return array_map(static fn(QuizQuestionEntity $q): array => [
            'id' => (string) $q->getId(),
            'type' => $q->getType(),
            'prompt' => $q->getPrompt(),
            'choices' => $q->getChoices(),
        ], $this->quizzes->questions($quiz));
    }

    /** @return list<QuizAttemptEntity> */
    private function attempts(QuizEntity $quiz, UserEntity $user): array
    {
        return $this->em->getRepository(QuizAttemptEntity::class)->findBy(['quiz' => $quiz, 'user' => $user], ['startedAt' => 'ASC']);
    }

    private function expired(QuizAttemptEntity $attempt): bool
    {
        $deadline = $attempt->getDeadlineAt();

        return $deadline instanceof DateTimeInterface
            && (new DateTimeImmutable())->getTimestamp() > $deadline->getTimestamp() + self::GRACE_S;
    }

    /** An attempt left open past its clock counts as handed in empty. */
    private function close(QuizAttemptEntity $attempt): QuizAttemptEntity
    {
        [$correction] = $this->mark($attempt->getQuiz(), []);
        $attempt->handIn([], $correction, 0, false, true);
        $this->em->flush();

        return $attempt;
    }
}
