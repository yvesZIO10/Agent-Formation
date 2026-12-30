<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\WorkstationStatus;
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
    /** The gestures the agent plays (agent/src/rejeu.rs, `Action`). A drag goes from cible to valeur (essai Paint du 10/11). */
    public const ACTIONS = ['left_click', 'double_click', 'triple_click', 'right_click', 'type', 'key', 'left_click_drag'];
    public const MAX_STEPS = 100;
    private const TEXT = ['cible' => 500, 'valeur' => 2000, 'avant' => 500, 'attendu' => 500];
    private const SELECTOR_MAX = 400;
    /** The words of the tutorial around the gestures (Markdown): the agent never reads them. */
    private const COMMENT_MAX = 4000;
    private const DOCUMENT_TEXT = ['introduction' => 8000, 'conclusion' => 8000];
    /** What the agent plays: two versions with the same are the same film. */
    private const GESTURE = ['action', 'cible', 'selecteur', 'valeur', 'avant', 'attendu', 'facultative', 'irreversible'];

    public function __construct(
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
        private ScenarioPreviews $previews,
        private MediaPlayback $playback,
    ) {
    }

    public function create(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $prompt,
        TrainingSoftware $software,
        ?string $url = null,
        ?string $application = null,
        string $executionTarget = TrainingRequestEntity::EXECUTION_TARGET_WORKSTATION,
        ?CloudBrowserSessionEntity $cloudSession = null,
        bool $draft = false,
    ): TrainingRequestEntity {
        if ($software === TrainingSoftware::WEB && ($url === null || trim($url) === '')) {
            throw new InvalidArgumentException('The address of the page is required for a website.');
        }
        $application = $application === null ? null : trim($application);
        if ($software === TrainingSoftware::APPLICATION && ($application === null || $application === '' || mb_strlen($application) > 255)) {
            throw new InvalidArgumentException('The name of the software is required.');
        }

        $request = new TrainingRequestEntity($workspace, $user, $prompt, $software, $url, $application);
        $request->setExecutionTarget($executionTarget);
        if ($cloudSession !== null) {
            $request->useCloudSession($cloudSession);
        }
        if ($draft) {
            $request->markAsDraft();
        }
        $this->em->persist($request);
        $this->journal('agent.request.created', $user, $request, [
            'software' => $software->value,
            'execution_target' => $request->getExecutionTarget(),
            'draft' => $draft,
        ]);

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
    public function correct(
        TrainingRequestEntity $request,
        UserEntity $user,
        array $steps,
        string $source = TrainingScenarioEntity::SOURCE_CONVERSATION,
        array $text = [],
    ): TrainingScenarioEntity {
        $scenario = [
            ...$this->text($text),
            'etapes' => $this->steps($steps),
            // The checks of the file are the agent's: a correction keeps them.
            'controle' => $request->getScenario()['controle'] ?? [],
        ];

        $version = $request->correct($scenario, $user, $source);
        if ($version === null) {
            // A finished request is not a busy one: said apart, so no one waits for it (seen by voice on 10/11).
            throw $request->getStatus()->isFinished()
                ? new TrainingRequestConflict(TrainingRequestConflict::FINISHED, 'This request is finished: its scenario no longer changes.')
                : new TrainingRequestConflict(TrainingRequestConflict::BUSY, 'The agent is working on this request: wait for it to finish.');
        }
        $this->journal('agent.scenario.corrected', $user, $request, ['version' => $version->getNumber(), 'steps' => count($scenario['etapes'])]);

        return $version;
    }

    /**
     * What the canvas sends: the whole document of the version it shows.
     * Only words changed, the version is rewritten and stays rehearsed; a
     * gesture changed, it is a new version, rehearsed at once like a
     * correction from the conversation. `$base` is the version the page
     * edited: a newer one (Claude, another tab) refuses the save.
     *
     * @param array<mixed> $document introduction, conclusion, etapes (with their commentaire).
     * @return bool Whether a new version was made, and rehearsed.
     */
    public function save(TrainingRequestEntity $request, UserEntity $user, array $document, int $base): bool
    {
        $current = $request->getCurrentScenario();
        if ($current === null || $current->getNumber() !== $base) {
            throw new TrainingRequestConflict(TrainingRequestConflict::STALE, 'The scenario changed since this page read it.');
        }

        $steps = $this->steps(is_array($document['etapes'] ?? null) ? $document['etapes'] : []);
        $text = $this->text($document);
        if ($this->gestures($steps) !== $this->gestures($request->getScenario()['etapes'] ?? [])) {
            $this->correct($request, $user, $steps, TrainingScenarioEntity::SOURCE_EDITOR, $text);

            return true;
        }

        $scenario = $request->getScenario() ?? [];
        unset($scenario['introduction'], $scenario['conclusion']);
        $request->rewriteText([...$scenario, ...$text, 'etapes' => array_map(
            static fn(array $kept, array $edited): array => array_diff_key($kept, ['commentaire' => true]) + array_intersect_key($edited, ['commentaire' => true]),
            $scenario['etapes'],
            $steps,
        )]);
        $this->journal('agent.scenario.text_edited', $user, $request, ['version' => $current->getNumber()]);

        return false;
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
    /** @return array{state:string,hint:string} */
    private function workstationOf(TrainingRequestEntity $request): array
    {
        $author = $request->getRequestedBy();
        $workstations = $author === null ? [] : $this->em->getRepository(WorkstationEntity::class)->findBy(
            ['user' => $author, 'status' => WorkstationStatus::ACTIVE],
        );

        if ($workstations === []) {
            return ['state' => 'none', 'hint' => "L'auteur de la demande n'a aucun PC appairé : qu'il installe l'app sur son PC et l'appaire depuis la page Postes."];
        }
        foreach ($workstations as $workstation) {
            if ($workstation->isOnline()) {
                return ['state' => 'online', 'hint' => "Le PC de l'auteur est en ligne : il va prendre la demande."];
            }
        }

        return ['state' => 'offline', 'hint' => "Le PC de l'auteur est hors ligne : la demande l'attend. Qu'il allume son PC et ouvre l'app."];
    }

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
            'title' => $request->getTitle(),
            'status' => $request->getStatus()->value,
            'pause' => $request->getStatus()->isPaused() ? $request->getPauseState(false) : null,
            'prompt' => $request->getPrompt(),
            'software' => $request->getSoftware()->value,
            'execution_target' => $request->getExecutionTarget(),
            'cloud_session_id' => $request->getCloudSession() === null ? null : (string) $request->getCloudSession()->getId(),
            'version' => $request->getCurrentScenario()?->getNumber(),
            'rehearsed' => $request->isRehearsed(),
            'reason' => $request->getFailureReason() === null ? null : \Shared\Domain\ProviderNames::hide($request->getFailureReason()),
            'steps' => $steps,
            // The steps of this version that have a preview to show.
            'previews' => $request->getCurrentScenario() === null ? [] : array_keys($this->previews->of($request->getCurrentScenario())),
            'run' => $current,
            // A request waits for the PC of its author, and for no other.
            'workstation' => in_array($request->getStatus(), TrainingRequestStatus::waitingForARun(), true) ? $this->workstationOf($request) : null,
            // The video of the recording, from its upload to the player.
            'video' => ($video = $this->playback->ofRequest($request)) === null
                ? null
                : $this->playback->summary($video),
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
            // Typing goes where the cursor already is, as in a blank document: like the agent, it needs no target.
            if (trim($line['cible']) === '' && $line['action'] !== 'type') {
                throw new InvalidArgumentException("Step {$n}: say what the gesture aims at (cible).");
            }
            if ($line['action'] === 'left_click_drag' && trim($line['valeur']) === '') {
                throw new InvalidArgumentException("Step {$n}: say where the drag ends (valeur).");
            }
            $selector = $step['selecteur'] ?? '';
            if (!is_string($selector) || mb_strlen($selector) > self::SELECTOR_MAX) {
                throw new InvalidArgumentException("Step {$n}: selecteur is a text of " . self::SELECTOR_MAX . ' characters at most.');
            }
            if (trim($selector) !== '') {
                $line['selecteur'] = trim($selector);
            }
            $comment = $step['commentaire'] ?? '';
            if (!is_string($comment) || mb_strlen($comment) > self::COMMENT_MAX) {
                throw new InvalidArgumentException("Step {$n}: commentaire is a text of " . self::COMMENT_MAX . ' characters at most.');
            }
            if (trim($comment) !== '') {
                $line['commentaire'] = $comment;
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

    /**
     * The introduction and the conclusion, when there are some.
     *
     * @param array<mixed> $document
     * @return array<string,string>
     */
    private function text(array $document): array
    {
        $text = [];
        foreach (self::DOCUMENT_TEXT as $field => $max) {
            $value = $document[$field] ?? '';
            if (!is_string($value) || mb_strlen($value) > $max) {
                throw new InvalidArgumentException("The {$field} is a text of {$max} characters at most.");
            }
            if (trim($value) !== '') {
                $text[$field] = $value;
            }
        }

        return $text;
    }

    /**
     * @param array<mixed> $steps
     * @return list<array<string,mixed>>
     */
    private function gestures(array $steps): array
    {
        return array_values(array_map(static function (mixed $step): array {
            $step = is_array($step) ? $step : [];
            $line = [];
            foreach (self::GESTURE as $field) {
                $line[$field] = in_array($field, ['facultative', 'irreversible'], true)
                    ? ($step[$field] ?? false) === true
                    : (string) ($step[$field] ?? '');
            }

            return $line;
        }, $steps));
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
