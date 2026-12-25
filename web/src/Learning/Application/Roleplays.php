<?php

declare(strict_types=1);

namespace Learning\Application;

use Assistant\Application\OrganizationRoles;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\RoleplayScenarioEntity;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 17, PR 17.1: Manages AI Oral Roleplay scenarios & weighted evaluation rubrics
 * attached 1-to-1 to `LessonEntity::ROLEPLAY` lessons, plus deterministic SOP-to-roleplay
 * draft generation (Criteria 14 — never publishes or overwrites without human validation).
 */
class Roleplays
{
    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private OrganizationRoles $orgRoles,
    ) {
    }

    public function of(LessonEntity $lesson): ?RoleplayScenarioEntity
    {
        $found = $this->em->getRepository(RoleplayScenarioEntity::class)->findOneBy([
            'lesson' => $lesson,
            'workspace' => $lesson->getWorkspace(),
        ]);

        return $found instanceof RoleplayScenarioEntity ? $found : null;
    }

    public function canUseRoleplay(WorkspaceEntity $workspace): bool
    {
        return $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_AI_ROLEPLAY);
    }

    public function canUseCustomCompliance(WorkspaceEntity $workspace): bool
    {
        return $this->entitlements->tierOf($workspace) === PlanEntitlements::TIER_ENTERPRISE;
    }

    /**
     * Lightweight summary embedded in course programme responses.
     *
     * @return array<string,mixed>|null
     */
    public function summary(LessonEntity $lesson): ?array
    {
        $scenario = $this->of($lesson);
        if ($scenario === null) {
            return null;
        }

        return [
            'id' => (string) $scenario->getId()->getValue(),
            'persona_name' => ProviderNames::hide($scenario->getPersonaName()),
            'persona_role' => ProviderNames::hide($scenario->getPersonaRole()),
            'persona_tone' => $scenario->getPersonaTone(),
            'mode' => $scenario->getMode(),
            'pass_percent' => $scenario->getPassPercent(),
            'max_minutes' => $scenario->getMaxMinutes(),
            'max_attempts' => $scenario->getMaxAttempts(),
            'custom_compliance' => $scenario->isCustomCompliance(),
            'criteria_count' => count($scenario->getRubric()),
            'total_weight' => $scenario->totalWeight(),
        ];
    }

    /**
     * Full creator view of a roleplay scenario + workspace entitlements.
     *
     * @return array<string,mixed>
     */
    public function view(LessonEntity $lesson): array
    {
        $workspace = $lesson->getWorkspace();
        $scenario = $this->of($lesson);

        return [
            'scenario' => $scenario?->toArray(),
            'entitled_roleplay' => $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_AI_ROLEPLAY),
            'entitled_custom_compliance' => $this->canUseCustomCompliance($workspace),
            'max_minutes_cap' => RoleplayScenarioEntity::MAX_MINUTES_CAP,
            'max_attempts_cap' => RoleplayScenarioEntity::MAX_ATTEMPTS_CAP,
            'max_criteria' => RoleplayScenarioEntity::MAX_CRITERIA,
        ];
    }

    /**
     * Validates and persists a `RoleplayScenarioEntity` for a `LessonEntity::ROLEPLAY` lesson.
     * Strictly enforces `FEATURE_AI_ROLEPLAY` (Pro+) and Enterprise tier for custom compliance rubrics.
     *
     * @param array<string,mixed> $input
     */
    public function write(LessonEntity $lesson, array $input): RoleplayScenarioEntity
    {
        $workspace = $lesson->getWorkspace();
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_AI_ROLEPLAY);

        $customCompliance = !empty($input['custom_compliance']);
        if ($customCompliance && !$this->canUseCustomCompliance($workspace)) {
            throw new FeatureNotIncludedException(
                'ai_roleplay_custom_compliance',
                PlanEntitlements::TIER_ENTERPRISE,
                'Les grilles de conformité personnalisées pour les mises en situation orales sont réservées au forfait Entreprise.',
            );
        }

        $personaName = ProviderNames::hide(trim((string) ($input['persona_name'] ?? '')));
        $personaRole = ProviderNames::hide(trim((string) ($input['persona_role'] ?? '')));
        $personaTone = trim((string) ($input['persona_tone'] ?? RoleplayScenarioEntity::TONE_REALISTIC));
        $scenarioContext = ProviderNames::hide(trim((string) ($input['scenario_context'] ?? '')));
        $learnerObjective = ProviderNames::hide(trim((string) ($input['learner_objective'] ?? '')));
        $mode = trim((string) ($input['mode'] ?? RoleplayScenarioEntity::MODE_FORMATIVE));
        $passPercent = isset($input['pass_percent']) && is_numeric($input['pass_percent'])
            ? (int) $input['pass_percent']
            : 80;
        $maxMinutes = isset($input['max_minutes']) && is_numeric($input['max_minutes'])
            ? (int) $input['max_minutes']
            : RoleplayScenarioEntity::MAX_MINUTES_CAP;
        $maxAttempts = isset($input['max_attempts']) && is_numeric($input['max_attempts'])
            ? (int) $input['max_attempts']
            : RoleplayScenarioEntity::MAX_ATTEMPTS_CAP;
        $sourceSopId = is_string($input['source_sop_id'] ?? null) ? trim($input['source_sop_id']) : null;
        if ($sourceSopId === '') {
            $sourceSopId = null;
        }
        if ($sourceSopId !== null) {
            if (!Uuid::isValid($sourceSopId)) {
                throw new InvalidArgumentException('L’identifiant de la procédure source est invalide.');
            }
            $sopExists = $this->em->getConnection()->fetchOne(
                'SELECT 1 FROM kb_item WHERE id = ? AND workspace_id = ?',
                [Uuid::fromString($sourceSopId)->getBytes(), $workspace->getId()->getValue()->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($sopExists === false) {
                throw new InvalidArgumentException('La procédure source sélectionnée est introuvable dans cette entreprise.');
            }
        }

        $rubric = self::normalizeRubric(is_array($input['rubric'] ?? null) ? $input['rubric'] : []);

        $existing = $this->of($lesson);
        if ($existing !== null) {
            $existing->update(
                $personaName,
                $personaRole,
                $personaTone,
                $scenarioContext,
                $learnerObjective,
                $mode,
                $passPercent,
                $maxMinutes,
                $maxAttempts,
                $customCompliance,
                $rubric,
                $sourceSopId,
            );

            return $existing;
        }

        $scenario = new RoleplayScenarioEntity(
            $lesson,
            $personaName,
            $personaRole,
            $scenarioContext,
            $learnerObjective,
            $rubric,
        );
        $scenario->update(
            $personaName,
            $personaRole,
            $personaTone,
            $scenarioContext,
            $learnerObjective,
            $mode,
            $passPercent,
            $maxMinutes,
            $maxAttempts,
            $customCompliance,
            $rubric,
            $sourceSopId,
        );
        $this->em->persist($scenario);

        return $scenario;
    }

    public function copy(LessonEntity $source, LessonEntity $target): void
    {
        $orig = $this->of($source);
        if ($orig === null) {
            return;
        }

        $copy = new RoleplayScenarioEntity(
            $target,
            $orig->getPersonaName(),
            $orig->getPersonaRole(),
            $orig->getScenarioContext(),
            $orig->getLearnerObjective(),
            $orig->getRubric(),
        );
        $copy->update(
            $orig->getPersonaName(),
            $orig->getPersonaRole(),
            $orig->getPersonaTone(),
            $orig->getScenarioContext(),
            $orig->getLearnerObjective(),
            $orig->getMode(),
            $orig->getPassPercent(),
            $orig->getMaxMinutes(),
            $orig->getMaxAttempts(),
            $orig->isCustomCompliance() && $this->canUseCustomCompliance($target->getWorkspace()),
            $orig->getRubric(),
            $orig->getSourceSopId(),
        );
        $this->em->persist($copy);
    }

    /**
     * Generates a structured draft roleplay scenario + weighted rubric from a verified workspace SOP
     * (`kb_item` + `kb_chunk`). Strictly workspace-scoped; never saves or publishes by itself.
     *
     * @return array<string,mixed>
     */
    public function draftFromSop(WorkspaceEntity $workspace, UserEntity $user, string $sopIdOrQuery, ?string $focus = null): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_AI_ROLEPLAY);

        $conn = $this->em->getConnection();
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $needle = trim($sopIdOrQuery);
        $hidden = $this->orgRoles->closedItems($workspace, $user) ?: [''];

        $item = null;
        if ($needle !== '' && Uuid::isValid($needle)) {
            $item = $conn->fetchAssociative(
                'SELECT id, title, kind FROM kb_item WHERE workspace_id = ? AND id = ? AND active = 1 AND id NOT IN (?)',
                [$wsBytes, Uuid::fromString($needle)->getBytes(), $hidden],
                [ParameterType::BINARY, ParameterType::BINARY, ArrayParameterType::BINARY],
            );
        }

        if (!is_array($item) && $needle !== '') {
            $item = $conn->fetchAssociative(
                "SELECT id, title, kind FROM kb_item WHERE workspace_id = ? AND active = 1 AND title LIKE ? AND id NOT IN (?) ORDER BY (kind = 'sop') DESC, updated_at DESC LIMIT 1",
                [$wsBytes, '%' . $needle . '%', $hidden],
                [ParameterType::BINARY, ParameterType::STRING, ArrayParameterType::BINARY],
            );
        }

        if (!is_array($item)) {
            throw new InvalidArgumentException('Aucune procédure ou source vérifiée correspondante n’a été trouvée dans votre entreprise.');
        }

        $itemBytes = (string) $item['id'];
        $itemUuid = strlen($itemBytes) === 16 ? Uuid::fromBytes($itemBytes)->toString() : null;
        $sopTitle = ProviderNames::hide(trim((string) ($item['title'] ?? 'Procédure métier')));

        /** @var list<array{label?:string,body?:string}> $chunks */
        $chunks = $conn->fetchAllAssociative(
            'SELECT label, body FROM kb_chunk WHERE workspace_id = ? AND item_id = ? ORDER BY position ASC LIMIT 6',
            [$wsBytes, $itemBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $criteria = [];
        $snippets = [];
        foreach ($chunks as $idx => $chunk) {
            $cLabel = ProviderNames::hide(trim((string) ($chunk['label'] ?? '')));
            $cBody = ProviderNames::hide(trim((string) ($chunk['body'] ?? '')));
            if ($cBody !== '') {
                $snippets[] = mb_substr($cBody, 0, 220);
            }
            if (count($criteria) < 4 && ($cLabel !== '' || $cBody !== '')) {
                $criteria[] = [
                    'id' => 'crit_' . ($idx + 1),
                    'label' => $cLabel !== '' ? mb_substr($cLabel, 0, 120) : sprintf('Respect de l’étape %d', $idx + 1),
                    'description' => $cBody !== '' ? mb_substr($cBody, 0, 280) : 'Appliquer la consigne officielle de la procédure.',
                    'weight' => 25,
                    'mandatory' => $idx === 0,
                ];
            }
        }

        if ($criteria === []) {
            $criteria = [
                [
                    'id' => 'crit_1',
                    'label' => 'Accueil et qualification de la demande',
                    'description' => 'Reformuler le besoin de l’interlocuteur et vérifier les informations requises.',
                    'weight' => 30,
                    'mandatory' => true,
                ],
                [
                    'id' => 'crit_2',
                    'label' => sprintf('Application conforme de « %s »', mb_substr($sopTitle, 0, 70)),
                    'description' => 'Respecter les règles, délais et points de contrôle décrits dans la procédure officielle.',
                    'weight' => 40,
                    'mandatory' => true,
                ],
                [
                    'id' => 'crit_3',
                    'label' => 'Clarté de la réponse et clôture',
                    'description' => 'Confirmer la prochaine action de manière claire, rassurante et professionnelle.',
                    'weight' => 30,
                    'mandatory' => false,
                ],
            ];
        } else {
            // Normalize weights so they sum to 100
            $n = count($criteria);
            $base = intdiv(100, $n);
            $rem = 100 - ($base * $n);
            foreach ($criteria as $i => &$c) {
                $c['weight'] = $base + ($i === 0 ? $rem : 0);
            }
            unset($c);
        }

        $focusText = $focus !== null && trim($focus) !== '' ? ' Accent particulier : ' . ProviderNames::hide(trim($focus)) . '.' : '';
        $excerptSummary = $snippets !== [] ? "\n\nPoints clés de la procédure :\n- " . implode("\n- ", array_slice($snippets, 0, 3)) : '';

        return [
            'title' => mb_substr('Mise en situation : ' . $sopTitle, 0, LessonEntity::TITLE_MAX),
            'source_sop_id' => $itemUuid,
            'source_sop_title' => $sopTitle,
            'persona_name' => 'Interlocuteur métier',
            'persona_role' => sprintf('Demandeur concerné par « %s »', mb_substr($sopTitle, 0, 90)),
            'persona_tone' => RoleplayScenarioEntity::TONE_REALISTIC,
            'scenario_context' => sprintf(
                'Vous échangez à l’oral avec un interlocuteur qui vous sollicite dans le cadre de la procédure « %s ».%s%s',
                $sopTitle,
                $focusText,
                $excerptSummary,
            ),
            'learner_objective' => sprintf(
                'Conduire l’échange avec professionnalisme en appliquant chaque point clé de « %s » jusqu’à la clôture.',
                $sopTitle,
            ),
            'mode' => RoleplayScenarioEntity::MODE_FORMATIVE,
            'pass_percent' => 80,
            'max_minutes' => RoleplayScenarioEntity::MAX_MINUTES_CAP,
            'max_attempts' => RoleplayScenarioEntity::MAX_ATTEMPTS_CAP,
            'custom_compliance' => false,
            'rubric' => $criteria,
        ];
    }

    /**
     * Normalizes & validates weighted rubric criteria.
     *
     * @param array<int,mixed> $raw
     * @return list<array{id:string,label:string,description:string,weight:int,mandatory:bool}>
     */
    public static function normalizeRubric(array $raw): array
    {
        $out = [];
        $seenIds = [];
        $nextSeq = 1;
        foreach (array_values($raw) as $i => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $label = ProviderNames::hide(trim((string) ($entry['label'] ?? '')));
            if ($label === '') {
                continue;
            }
            $weight = isset($entry['weight']) && is_numeric($entry['weight']) ? (int) $entry['weight'] : 20;
            if ($weight < 1 || $weight > 100) {
                throw new InvalidArgumentException('Le poids de chaque critère doit être compris entre 1 et 100.');
            }
            $candidate = is_string($entry['id'] ?? null) && trim($entry['id']) !== ''
                ? (preg_replace('/[^a-zA-Z0-9_-]/', '', trim($entry['id'])) ?: '')
                : '';
            $id = mb_substr($candidate, 0, 40);
            if ($id === '' || isset($seenIds[$id])) {
                do {
                    $id = 'crit_' . $nextSeq;
                    $nextSeq++;
                } while (isset($seenIds[$id]));
            }
            $seenIds[$id] = true;

            $out[] = [
                'id' => $id,
                'label' => mb_substr($label, 0, 140),
                'description' => mb_substr(ProviderNames::hide(trim((string) ($entry['description'] ?? ''))), 0, 500),
                'weight' => $weight,
                'mandatory' => !empty($entry['mandatory']),
            ];
        }

        if ($out === []) {
            throw new InvalidArgumentException('Ajoutez au moins un critère d’évaluation dans la grille.');
        }
        if (count($out) > RoleplayScenarioEntity::MAX_CRITERIA) {
            throw new InvalidArgumentException(sprintf(
                'La grille d’évaluation est limitée à %d critères maximum.',
                RoleplayScenarioEntity::MAX_CRITERIA,
            ));
        }

        return $out;
    }
}
