<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Progression\Application\Services\ActivityEvaluationContractValidator;

final class ActivityEvaluationContractValidatorTest extends TestCase
{
    public function testAcceptsStrictBusinessEvaluation(): void
    {
        $evaluation = (new ActivityEvaluationContractValidator())->validate([
            'schema_version' => 'activity_evaluation.v1',
            'attempt_id' => 'attempt-1',
            'score' => 62,
            'verdict' => 'remediate',
            'mastery_delta' => [
                'target_id' => 'target-1',
                'change' => -0.08,
            ],
            'strengths' => ['La reponse identifie le risque client.'],
            'issues' => [
                [
                    'type' => 'prioritization',
                    'severity' => 'high',
                    'evidence' => 'La prochaine action arrive apres une tache secondaire.',
                    'explanation' => 'La priorite doit proteger le jalon client avant le confort interne.',
                ],
            ],
            'corrected_answer' => 'Je traite le blocage client maintenant, puis je replanifie le reste.',
            'why_it_is_better' => 'La correction isole le risque principal et donne une action observable.',
            'next_step' => [
                'action' => 'remediate',
                'reason' => 'La methode de priorisation doit etre renforcee.',
            ],
        ]);

        self::assertSame(62, $evaluation['score']);
        self::assertSame('remediate', $evaluation['verdict']);
        self::assertSame('prioritization', $evaluation['issues'][0]['type']);
        self::assertSame(-0.08, $evaluation['mastery_delta']['change']);
    }

    public function testRejectsInvalidScore(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('score');

        (new ActivityEvaluationContractValidator())->validate([
            'schema_version' => 'activity_evaluation.v1',
            'attempt_id' => 'attempt-1',
            'score' => 120,
            'verdict' => 'pass',
            'mastery_delta' => ['target_id' => 'target-1', 'change' => 0.1],
            'strengths' => [],
            'issues' => [],
            'next_step' => ['action' => 'continue', 'reason' => 'OK'],
        ]);
    }

    public function testRejectsUnsupportedIssueType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('issue type');

        (new ActivityEvaluationContractValidator())->validate([
            'schema_version' => 'activity_evaluation.v1',
            'attempt_id' => 'attempt-1',
            'score' => 40,
            'verdict' => 'retry',
            'mastery_delta' => ['target_id' => 'target-1', 'change' => -0.1],
            'strengths' => [],
            'issues' => [
                [
                    'type' => 'nice_try',
                    'severity' => 'low',
                    'evidence' => 'Too vague.',
                    'explanation' => 'Unsupported rubric.',
                ],
            ],
            'next_step' => ['action' => 'retry', 'reason' => 'Try again'],
        ]);
    }
}
