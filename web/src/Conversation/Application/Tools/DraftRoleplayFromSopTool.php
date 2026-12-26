<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Application\Roleplays;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 17, PR 17.1: Creator-only chat tool `draft_roleplay_from_sop`.
 * Builds a structured AI Oral Roleplay draft (persona, context, objective, weighted rubric)
 * from a verified workspace SOP (`kb_item`), and can optionally attach it as a draft
 * `LessonEntity::ROLEPLAY` inside a draft course (Criteria 14: never publishes or overwrites
 * existing published content without human confirmation).
 */
final class DraftRoleplayFromSopTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
        private Roleplays $roleplays,
        private Courses $courses,
        private PlanEntitlements $entitlements,
    ) {
    }

    public function name(): string
    {
        return 'draft_roleplay_from_sop';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Prépare le brouillon d'une mise en situation orale, un jeu de rôle où l'IA joue un client ou un collègue, à partir d'une procédure de l'entreprise : personnage, contexte, objectif de l'apprenant et grille d'évaluation. "
                . 'La procédure se trouve avec search_knowledge_base. Le créateur relit le brouillon avant de le publier.',
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'sop_id' => ['type' => 'string', 'description' => 'Identifiant UUID ou titre/mot-clé de la procédure (SOP) source dans la base de connaissances.'],
                    'focus' => ['type' => 'string', 'description' => 'Optionnel : angle ou objection métier à travailler en priorité.'],
                    'course_id' => ['type' => 'string', 'description' => 'Optionnel : identifiant d’une formation brouillon dans laquelle ajouter la leçon mise en situation orale.'],
                    'section_id' => ['type' => 'string', 'description' => 'Optionnel : identifiant du module cible dans la formation (par défaut le premier module).'],
                    'title' => ['type' => 'string', 'description' => 'Optionnel : titre personnalisé de la leçon.'],
                    'mode' => ['type' => 'string', 'enum' => ['formative', 'certifying'], 'description' => 'Optionnel : mode formatif (entraînement) ou certifiant.'],
                ],
                'required' => ['sop_id'],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut préparer une mise en situation orale.');
        }

        return $this->run($context->workspace, $context->user, $input);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if (!$conversation->isOwnedBy($user) || $role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur peut préparer une mise en situation orale.');
        }

        return $this->run($conversation->getWorkspace(), $user, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function run(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_AI_ROLEPLAY);

        $sopRef = is_string($input['sop_id'] ?? null) ? trim($input['sop_id']) : '';
        $focus = is_string($input['focus'] ?? null) ? trim($input['focus']) : null;
        if ($sopRef === '') {
            throw new ToolRefusal(
                'Indiquez la procédure (SOP) source pour préparer la mise en situation orale.',
                'Fournissez l’identifiant ou le titre d’une procédure présente dans la base de connaissances de l’entreprise.',
            );
        }

        try {
            $draft = $this->roleplays->draftFromSop($workspace, $user, $sopRef, $focus);
        } catch (InvalidArgumentException $e) {
            throw new ToolRefusal(
                ProviderNames::hide($e->getMessage()),
                'Vérifiez les procédures disponibles dans la base de connaissances puis réessayez.',
            );
        }

        if (is_string($input['title'] ?? null) && trim($input['title']) !== '') {
            $draft['title'] = mb_substr(ProviderNames::hide(trim($input['title'])), 0, LessonEntity::TITLE_MAX);
        }
        if (in_array($input['mode'] ?? null, ['formative', 'certifying'], true)) {
            $draft['mode'] = (string) $input['mode'];
        }

        $attachedLessonId = null;
        $attachedCourseId = null;
        $courseId = is_string($input['course_id'] ?? null) ? trim($input['course_id']) : '';
        if ($courseId !== '') {
            $course = $this->courses->find(CourseEntity::class, $courseId, $workspace);
            if ($course === null) {
                throw new ToolRefusal(
                    'Formation cible introuvable dans cette entreprise.',
                    'Vérifiez l’identifiant de la formation avant d’y ajouter la mise en situation.',
                );
            }
            if ($course->getStatus() !== CourseEntity::DRAFT) {
                throw new ToolRefusal(
                    'Cette formation est déjà publiée : créez une nouvelle version brouillon avant d’y ajouter une mise en situation orale.',
                    'Critère 14 : l’outil prépare des brouillons et ne modifie jamais une formation publiée sans validation humaine.',
                );
            }
            $sections = $this->courses->sectionsOf($course);
            $sectionId = is_string($input['section_id'] ?? null) ? trim($input['section_id']) : '';
            $targetSection = null;
            foreach ($sections as $sec) {
                if ($sectionId === '' || (string) $sec->getId()->getValue() === $sectionId) {
                    $targetSection = $sec;
                    break;
                }
            }
            if ($targetSection !== null) {
                $targetSectionId = (string) $targetSection->getId()->getValue();
                $added = $this->courses->addLesson($targetSection, [
                    'type' => LessonEntity::ROLEPLAY,
                    'title' => $draft['title'],
                    'roleplay' => $draft,
                ]);
                $attachedCourseId = (string) $course->getId()->getValue();
                foreach ($added['sections'] ?? [] as $secView) {
                    if (($secView['id'] ?? null) === $targetSectionId && is_array($secView['lessons'] ?? null) && $secView['lessons'] !== []) {
                        $lastLesson = $secView['lessons'][count($secView['lessons']) - 1];
                        $attachedLessonId = is_string($lastLesson['id'] ?? null) ? $lastLesson['id'] : null;
                        break;
                    }
                }
            }
        }

        return [
            'status' => 'draft',
            'attached_course_id' => $attachedCourseId,
            'attached_lesson_id' => $attachedLessonId,
            'draft' => $draft,
            'message' => $attachedLessonId !== null
                ? 'Brouillon de mise en situation orale ajouté à la formation. Ouvrez l’éditeur de grille pour relire et valider les critères.'
                : 'Brouillon de mise en situation orale prêt. Vous pouvez l’ajuster ou l’ajouter dans une formation brouillon.',
        ];
    }
}
