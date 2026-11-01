<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Progression\Domain\Entities\CoachGenerationAttemptEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningGoalEntity;

class CoachTodayResource implements JsonSerializable
{
    use Traits\TwigResource;

    /**
     * @param iterable<array{
     *     program: LearningGoalEntity,
     *     session_state: string,
     *     generation: ?CoachGenerationAttemptEntity,
     *     session: ?CoachSessionEntity,
     *     context?: array<string,mixed>,
     *     reflexes: array,
     *     progress: array,
     *     message: string
     * }> $programs
     */
    public function __construct(
        private iterable $programs
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'object' => 'coach_today',
            'programs' => $this->serializePrograms(),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function serializePrograms(): array
    {
        $programs = [];

        foreach ($this->programs as $entry) {
            if (!is_array($entry) || !$entry['program'] instanceof LearningGoalEntity) {
                continue;
            }

            $reflexes = [];
            foreach (($entry['reflexes'] ?? []) as $card) {
                $reflexes[] = new LearningMemoryCardResource($card);
            }

            $progress = [];
            foreach (($entry['progress'] ?? []) as $snapshot) {
                $progress[] = new LearningMasterySnapshotResource($snapshot);
            }

            $session = $entry['session'] ?? null;
            $generation = $entry['generation'] ?? null;

            $programs[] = [
                'program' => new CoachProgramResource($entry['program']),
                'session_state' => (string) ($entry['session_state'] ?? 'no_session'),
                'generation' => $generation instanceof CoachGenerationAttemptEntity
                    ? new CoachGenerationAttemptResource($generation)
                    : null,
                'session' => $session instanceof CoachSessionEntity
                    ? new CoachSessionResource($session)
                    : null,
                'context' => is_array($entry['context'] ?? null) ? $entry['context'] : [
                    'eligible_source_count' => 0,
                    'source_type_counts' => [],
                    'status' => 'unknown',
                ],
                'reflexes' => $reflexes,
                'progress' => $progress,
                'message' => (string) ($entry['message'] ?? ''),
            ];
        }

        return $programs;
    }
}
