<?php

declare(strict_types=1);

namespace Learning\Domain\Entities;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A question of a quiz (lot 6, palier 3), of four kinds:
 * - single: one right choice among them ; `answers` holds its rank;
 * - multiple: one right choice or more ; `answers` holds their ranks;
 * - true_false: no choices ; `answers` holds true or false;
 * - blank: a sentence with ___ where the word goes ; `answers` holds the
 *   words accepted, compared without case, accents or spaces too many.
 * Its explanation is shown in the correction.
 */
#[ORM\Entity]
#[ORM\Table(name: 'quiz_question')]
class QuizQuestionEntity implements WorkspaceScoped
{
    public const SINGLE = 'single';
    public const MULTIPLE = 'multiple';
    public const TRUE_FALSE = 'true_false';
    public const BLANK = 'blank';
    public const TYPES = [self::SINGLE, self::MULTIPLE, self::TRUE_FALSE, self::BLANK];

    public const GAP = '___';
    public const PROMPT_MAX = 1000;
    public const CHOICE_MAX = 300;
    public const CHOICES_MAX = 8;
    public const ANSWERS_MAX = 5;
    public const EXPLANATION_MAX = 2000;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: QuizEntity::class)]
    #[ORM\JoinColumn(name: 'quiz_id', nullable: false, onDelete: 'CASCADE')]
    private QuizEntity $quiz;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $type;

    #[ORM\Column(type: Types::TEXT)]
    private string $prompt;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $choices;

    /** @var list<int>|list<bool>|list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers;

    #[ORM\Column(type: Types::TEXT)]
    private string $explanation;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    /**
     * @param array<mixed> $choices
     * @param array<mixed> $answers
     */
    public function __construct(QuizEntity $quiz, string $type, string $prompt, array $choices, array $answers, string $explanation, int $position)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('A question is a single choice, a multiple choice, a true or false, or a blank to fill.');
        }
        $prompt = trim($prompt);
        $rank = $position + 1;
        if ($prompt === '' || mb_strlen($prompt) > self::PROMPT_MAX) {
            throw new InvalidArgumentException("Question $rank: write it, in " . self::PROMPT_MAX . ' characters at most.');
        }
        $explanation = trim($explanation);
        if (mb_strlen($explanation) > self::EXPLANATION_MAX) {
            throw new InvalidArgumentException("Question $rank: the explanation has " . self::EXPLANATION_MAX . ' characters at most.');
        }

        [$choices, $answers] = match ($type) {
            self::SINGLE, self::MULTIPLE => self::choose($type, $choices, $answers, $rank),
            self::TRUE_FALSE => [[], count($answers) === 1 && is_bool($answers[array_key_first($answers)])
                ? [$answers[array_key_first($answers)]]
                : throw new InvalidArgumentException("Question $rank: say whether it is true or false.")],
            default => [[], self::gap($prompt, $answers, $rank)],
        };

        $this->id = new Id();
        $this->workspace = $quiz->getWorkspace();
        $this->quiz = $quiz;
        $this->type = $type;
        $this->prompt = $prompt;
        $this->choices = $choices;
        $this->answers = $answers;
        $this->explanation = $explanation;
        $this->position = $position;
    }

    /**
     * @param array<mixed> $choices
     * @param array<mixed> $answers
     * @return array{list<string>, list<int>}
     */
    private static function choose(string $type, array $choices, array $answers, int $rank): array
    {
        $choices = array_values(array_map(static fn(mixed $c): string => is_string($c) ? trim($c) : '', $choices));
        if (count($choices) < 2 || count($choices) > self::CHOICES_MAX) {
            throw new InvalidArgumentException("Question $rank: from 2 to " . self::CHOICES_MAX . ' choices.');
        }
        foreach ($choices as $choice) {
            if ($choice === '' || mb_strlen($choice) > self::CHOICE_MAX) {
                throw new InvalidArgumentException("Question $rank: every choice is written, in " . self::CHOICE_MAX . ' characters at most.');
            }
        }
        $right = [];
        foreach ($answers as $answer) {
            if (!is_int($answer) || !isset($choices[$answer])) {
                throw new InvalidArgumentException("Question $rank: a right answer is one of its choices.");
            }
            $right[$answer] = $answer;
        }
        sort($right);
        if ($right === [] || ($type === self::SINGLE && count($right) !== 1)) {
            throw new InvalidArgumentException($type === self::SINGLE
                ? "Question $rank: tick its one right answer."
                : "Question $rank: tick one right answer at least.");
        }

        return [$choices, array_values($right)];
    }

    /**
     * @param array<mixed> $answers
     * @return list<string>
     */
    private static function gap(string $prompt, array $answers, int $rank): array
    {
        if (substr_count($prompt, self::GAP) !== 1) {
            throw new InvalidArgumentException("Question $rank: put " . self::GAP . ' once, where the missing word goes.');
        }
        $words = array_values(array_unique(array_filter(
            array_map(static fn(mixed $a): string => is_string($a) ? trim($a) : '', $answers),
            static fn(string $a): bool => $a !== '',
        )));
        if ($words === [] || count($words) > self::ANSWERS_MAX) {
            throw new InvalidArgumentException("Question $rank: from 1 to " . self::ANSWERS_MAX . ' accepted answers.');
        }
        foreach ($words as $word) {
            if (mb_strlen($word) > self::CHOICE_MAX) {
                throw new InvalidArgumentException("Question $rank: an answer has " . self::CHOICE_MAX . ' characters at most.');
            }
        }

        return $words;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getQuiz(): QuizEntity
    {
        return $this->quiz;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getPrompt(): string
    {
        return $this->prompt;
    }

    /** @return list<string> */
    public function getChoices(): array
    {
        return $this->choices;
    }

    /** @return list<int>|list<bool>|list<string> */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    public function getExplanation(): string
    {
        return $this->explanation;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Whether what was answered is right: the rank chosen, the ranks ticked (all of them, no
     * more), true or false, or the word written — without case, accents or spaces too many.
     */
    public function isRight(mixed $given): bool
    {
        return match ($this->type) {
            self::SINGLE => is_int($given) && $given === $this->answers[0],
            self::MULTIPLE => is_array($given) && self::ranks($given) === $this->answers,
            self::TRUE_FALSE => is_bool($given) && $given === $this->answers[0],
            self::BLANK => is_string($given) && in_array(self::fold($given), array_map(self::fold(...), array_map('strval', $this->answers)), true),
            default => false,
        };
    }

    /**
     * @param array<mixed> $given
     * @return list<int>
     */
    private static function ranks(array $given): array
    {
        $ranks = array_values(array_unique(array_filter($given, 'is_int')));
        sort($ranks);

        return $ranks;
    }

    /** « Créer  un Tableau » and « creer un tableau » are the same answer. */
    public static function fold(string $text): string
    {
        $bare = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize(mb_strtolower(trim($text)), \Normalizer::FORM_D));

        return (string) preg_replace('/\s+/u', ' ', $bare);
    }
}
