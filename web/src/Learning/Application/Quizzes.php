<?php

declare(strict_types=1);

namespace Learning\Application;

use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\QuizEntity;
use Learning\Domain\Entities\QuizQuestionEntity;

/**
 * The quizzes of the courses (lot 6, palier 3), as their creator writes
 * them. The right answers are read here only, by who builds the course:
 * what a learner is shown never comes from `view()`.
 */
class Quizzes
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** The quiz of a quiz lesson, made with its rules by default the first time. */
    public function of(LessonEntity $lesson): QuizEntity
    {
        $quiz = $this->em->getRepository(QuizEntity::class)->findOneBy(['lesson' => $lesson]);
        if ($quiz === null) {
            $quiz = new QuizEntity($lesson);
            $this->em->persist($quiz);
        }

        return $quiz;
    }

    /** @return list<QuizQuestionEntity> */
    public function questions(QuizEntity $quiz): array
    {
        return $this->em->getRepository(QuizQuestionEntity::class)->findBy(['quiz' => $quiz], ['position' => 'ASC', 'id.value' => 'ASC']);
    }

    /**
     * The whole quiz, written again: its rules and all its questions in their
     * order. Every question is checked before anything is kept.
     *
     * @param array<string,mixed> $input pass_percent, time_limit_s, attempts_max, questions
     */
    public function write(LessonEntity $lesson, array $input): void
    {
        $quiz = $this->of($lesson);
        $number = static fn(string $key, ?int $now): ?int => array_key_exists($key, $input)
            ? ($input[$key] === null || is_int($input[$key]) ? $input[$key] : throw new InvalidArgumentException("$key is a whole number."))
            : $now;
        $quiz->rule(
            (int) ($number('pass_percent', $quiz->getPassPercent()) ?? QuizEntity::PASS_DEFAULT),
            $number('time_limit_s', $quiz->getTimeLimitS()),
            $number('attempts_max', $quiz->getAttemptsMax()),
        );
        if (!array_key_exists('questions', $input)) {
            return;
        }
        $given = is_array($input['questions']) ? array_values($input['questions']) : throw new InvalidArgumentException('questions is a list.');
        if (count($given) > QuizEntity::QUESTIONS_MAX) {
            throw new InvalidArgumentException('A quiz has ' . QuizEntity::QUESTIONS_MAX . ' questions at most.');
        }
        $made = [];
        foreach ($given as $rank => $q) {
            $q = is_array($q) ? $q : [];
            $made[] = new QuizQuestionEntity(
                $quiz,
                is_string($q['type'] ?? null) ? $q['type'] : '',
                is_string($q['prompt'] ?? null) ? $q['prompt'] : '',
                is_array($q['choices'] ?? null) ? $q['choices'] : [],
                is_array($q['answers'] ?? null) ? $q['answers'] : [],
                is_string($q['explanation'] ?? null) ? $q['explanation'] : '',
                $rank,
            );
        }
        foreach ($this->questions($quiz) as $former) {
            $this->em->remove($former);
        }
        foreach ($made as $question) {
            $this->em->persist($question);
        }
    }

    /** The quiz of a lesson copied onto the copy of that lesson. */
    public function copy(LessonEntity $from, LessonEntity $to): void
    {
        $quiz = $this->of($from);
        $this->write($to, ['pass_percent' => $quiz->getPassPercent(), 'time_limit_s' => $quiz->getTimeLimitS(), 'attempts_max' => $quiz->getAttemptsMax()]
            + ['questions' => array_map(static fn(QuizQuestionEntity $q): array => self::question($q), $this->questions($quiz))]);
    }

    /**
     * The quiz for its editor, right answers in.
     *
     * @return array<string,mixed>
     */
    public function view(LessonEntity $lesson): array
    {
        $quiz = $this->of($lesson);

        return $this->rules($quiz) + [
            // With their id: the preview of the creator hands its answers in by question, as a learner.
            'questions' => array_map(static fn(QuizQuestionEntity $q): array => ['id' => (string) $q->getId()] + self::question($q), $this->questions($quiz)),
        ];
    }

    /**
     * What anyone may read of a quiz: its rules and how many questions, never an answer.
     *
     * @return array<string,mixed>
     */
    public function rules(QuizEntity $quiz): array
    {
        return [
            'pass_percent' => $quiz->getPassPercent(),
            'time_limit_s' => $quiz->getTimeLimitS(),
            'attempts_max' => $quiz->getAttemptsMax(),
            'questions_count' => count($this->questions($quiz)),
        ];
    }

    /** @return array<string,mixed> */
    private static function question(QuizQuestionEntity $q): array
    {
        return [
            'type' => $q->getType(),
            'prompt' => $q->getPrompt(),
            'choices' => $q->getChoices(),
            'answers' => $q->getAnswers(),
            'explanation' => $q->getExplanation(),
        ];
    }
}
