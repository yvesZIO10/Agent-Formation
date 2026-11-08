<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Doctrine\DBAL\ArrayParameterType;
use Agent\Domain\Entities\TrainingScenarioEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What a person does with a request, from the Training page or from the
 * conversation: the same rules and the same journal for both.
 */
final class TrainingRequests
{
    /** The gestures the agent plays (agent/src/rejeu.rs, `Action`). */
    public const ACTIONS = ['left_click', 'double_click', 'triple_click', 'right_click', 'type', 'key'];
    public const MAX_STEPS = 100;
    private const TEXT = ['cible' => 500, 'valeur' => 2000, 'avant' => 500, 'attendu' => 500];

    public function __construct(
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
        private ScenarioPreviews $previews,
    ) {
    }

    public function create(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $prompt,
        TrainingSoftware $software,
        ?string $url = null,
    ): TrainingRequestEntity {
        if ($software === TrainingSoftware::WEB && ($url === null || trim($url) === '')) {
            throw new InvalidArgumentException('The address of the page is required for a website.');
        }

        $request = new TrainingRequestEntity($workspace, $user, $prompt, $software, $url);
        $this->em->persist($request);
        $this->journal('agent.request.created', $user, $request, ['software' => $software->value]);

        return $request;
    }

    public function decide(TrainingRequestEntity $request, UserEntity $user, bool $validated): void
    {
        if ($validated && $request->getStatus() === TrainingRequestStatus::PROPOSED && !$request->isRehearsed()) {
            throw new TrainingRequestConflict(TrainingRequestConflict::NOT_REHEARSED, 'This version of the scenario was not rehearsed successfully.');
        }
        if (!$request->decide($validated)) {
            throw new TrainingRequestConflict(TrainingRequestConflict::NOT_PROPOSED, 'This request has no scenario waiting for a decision.');
        }
        $this->journal('agent.scenario.decided', $user, $request, ['decision' => $validated ? 'validated' : 'rejected']);
        // The temporary store keeps only what can still be filmed.
        $kept = $request->getCurrentScenario();
        if ($validated && $kept !== null) {
            $this->previews->keepOnly($request, $kept);
        } else {
            $this->previews->eraseAll($request);
        }
    }

    /** The second click: never the same as validating. */
    public function record(TrainingRequestEntity $request, UserEntity $user): void
    {
        if (!$request->record()) {
            throw new TrainingRequestConflict(TrainingRequestConflict::NOT_VALIDATED, 'Only a validated scenario can be recorded.');
        }
        $this->journal('agent.recording.requested', $user, $request, ['version' => $request->getCurrentScenario()?->getNumber()]);
    }

    /**
     * A new version from the steps the conversation wrote, rehearsed at once.
     *
     * @param array<mixed> $steps
     */
    public function correct(TrainingRequestEntity $request, UserEntity $user, array $steps): TrainingScenarioEntity
    {
        $scenario = [
            'etapes' => $this->steps($steps),
            // The checks of the file are the agent's: a correction keeps them.
            'controle' => $request->getScenario()['controle'] ?? [],
        ];

        $version = $request->correct($scenario, $user);
        if ($version === null) {
            throw new TrainingRequestConflict(TrainingRequestConflict::BUSY, 'The agent is working on this request: wait for it to finish.');
        }
        $this->journal('agent.scenario.corrected', $user, $request, ['version' => $version->getNumber(), 'steps' => count($scenario['etapes'])]);

        return $version;
    }

    public function rehearse(TrainingRequestEntity $request, UserEntity $user): void
    {
        if (!$request->rehearse()) {
            throw new TrainingRequestConflict(TrainingRequestConflict::BUSY, 'There is no scenario to rehearse now.');
        }
        $this->journal('agent.rehearsal.requested', $user, $request, ['version' => $request->getCurrentScenario()?->getNumber()]);
    }

    /**
     * Where the request stands, for the conversation and its progress bar:
     * the last run and its step, read from the journal the agent sends as it goes.
     *
     * @return array<string,mixed>
     */
    public function progress(TrainingRequestEntity $request): array
    {
        $steps = $request->getScenario()['etapes'] ?? [];
        $run = $this->em->getRepository(AgentRunEntity::class)->findOneBy(['trainingRequest' => $request], ['startedAt' => 'DESC', 'id.value' => 'DESC']);

        $current = null;
        if ($run instanceof AgentRunEntity) {
            $last = $this->em->getConnection()->fetchOne(
                "SELECT metadata FROM security_audit_log WHERE event_type = 'agent.step'"
                    . ' AND subject_ref IN (:runs) AND workspace_ref IN (:companies) ORDER BY sequence_id DESC LIMIT 1',
                [
                    'runs' => array_values($this->audit->pseudonyms('subject', 'agent_run', (string) $run->getId())),
                    'companies' => array_values($this->audit->pseudonyms('workspace', 'workspace', (string) $request->getWorkspace()->getId())),
                ],
                ['runs' => ArrayParameterType::STRING, 'companies' => ArrayParameterType::STRING],
            );
            $event = is_string($last) ? (array) json_decode($last, true) : [];
            // A rehearsal stops before the irreversible step: it is not one of its steps.
            $total = count($steps) - ($run->getKind() === AgentRunKind::REHEARSAL && (end($steps)['irreversible'] ?? false) ? 1 : 0);
            $current = [
                'kind' => $run->getKind()->value,
                'status' => $run->getStatus()->value,
                'step' => isset($event['step']) ? (int) $event['step'] : null,
                'total' => $run->getKind() === AgentRunKind::EXPLORATION ? null : $total,
                'action' => $event['action'] ?? null,
                'duration_seconds' => $run->getDurationSeconds(),
            ];
        }

        return [
            'id' => (string) $request->getId(),
            'status' => $request->getStatus()->value,
            'prompt' => $request->getPrompt(),
            'software' => $request->getSoftware()->value,
            'version' => $request->getCurrentScenario()?->getNumber(),
            'rehearsed' => $request->isRehearsed(),
            'reason' => $request->getFailureReason(),
            'steps' => $steps,
            // The steps of this version that have a preview to show.
            'previews' => $request->getCurrentScenario() === null ? [] : array_keys($this->previews->of($request->getCurrentScenario())),
            'run' => $current,
        ];
    }

    /**
     * The steps as the agent reads them: its six gestures, every text field
     * present, and an irreversible step only as the last one.
     *
     * @param array<mixed> $steps
     * @return list<array<string,mixed>>
     */
    public function steps(array $steps): array
    {
        if ($steps === [] || !array_is_list($steps) || count($steps) > self::MAX_STEPS) {
            throw new InvalidArgumentException('A scenario has between 1 and ' . self::MAX_STEPS . ' steps.');
        }

        $clean = [];
        foreach ($steps as $i => $step) {
            $n = $i + 1;
            if (!is_array($step) || !in_array($step['action'] ?? null, self::ACTIONS, true)) {
                throw new InvalidArgumentException("Step {$n}: the action is one of " . implode(', ', self::ACTIONS) . '.');
            }
            $line = ['action' => $step['action']];
            foreach (self::TEXT as $field => $max) {
                $value = $step[$field] ?? '';
                if (!is_string($value) || mb_strlen($value) > $max) {
                    throw new InvalidArgumentException("Step {$n}: {$field} is a text of {$max} characters at most.");
                }
                $line[$field] = $value;
            }
            if (trim($line['cible']) === '') {
                throw new InvalidArgumentException("Step {$n}: say what the gesture aims at (cible).");
            }
            $line['facultative'] = ($step['facultative'] ?? false) === true;
            $line['irreversible'] = ($step['irreversible'] ?? false) === true;
            if ($line['irreversible'] && $n !== count($steps)) {
                throw new InvalidArgumentException("Step {$n}: only the last step can be irreversible.");
            }
            $clean[] = $line;
        }

        return $clean;
    }

    /** @param array<string,mixed> $metadata */
    private function journal(string $event, UserEntity $user, TrainingRequestEntity $request, array $metadata): void
    {
        $this->audit->recordBestEffort(
            $event,
            'success',
            'user',
            (string) $user->getId(),
            'training_request',
            (string) $request->getId(),
            (string) $request->getWorkspace()->getId(),
            $metadata,
        );
    }
}
