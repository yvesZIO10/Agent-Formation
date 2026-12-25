<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Learning\Application\Courses;
use Learning\Application\Library;
use Learning\Application\SimulationBuilder;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 13, PR 13.2: Creator-only chat tool `generate_simulation`.
 * Builds (or refreshes) a DemoBox Mirror Niveau 1 interactive clickable simulation
 * from any filmed Windows tutorial or Cloud Capture Web recording (`MediaAssetEntity`),
 * and optionally attaches it as a `LessonEntity::SIMULATION` inside a course.
 */
final class GenerateSimulationTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private Library $library,
        private SimulationBuilder $builder,
        private Courses $courses,
        private PlanEntitlements $entitlements,
    ) {
    }

    public function name(): string
    {
        return 'generate_simulation';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Transforme un tuto filmé en exercice cliquable : l'apprenant refait lui-même les gestes sur les vrais écrans du logiciel, guidé d'abord, puis noté. "
                . "Avec `course_id`, l'exercice entre tout de suite comme leçon dans cette formation. L'identifiant du tuto vient de find_tutorials, sauf si c'est celui de ce fil.",
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) [
                    'request_id' => ['type' => 'string', 'description' => 'Identifiant de la demande de tutoriel source (optionnel si ce fil porte déjà un tutoriel).'],
                    'asset_id' => ['type' => 'string', 'description' => 'Identifiant direct d’un enregistrement média (Windows ou Cloud Capture).'],
                    'course_id' => ['type' => 'string', 'description' => 'Optionnel : identifiant de la formation dans laquelle ajouter la leçon simulation.'],
                    'section_id' => ['type' => 'string', 'description' => 'Optionnel : identifiant du module cible dans la formation (par défaut le premier module).'],
                    'title' => ['type' => 'string', 'description' => 'Optionnel : titre de la leçon simulation.'],
                    'pass_percent' => ['type' => 'integer', 'description' => 'Optionnel : seuil de réussite en Mode Évaluation (1 à 100, par défaut 80).'],
                ],
                'required' => [],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut générer une simulation interactive.');
        }

        return $this->run($context->workspace, $context->user, $context->conversation, $input);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if (!$conversation->isOwnedBy($user) || $role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur peut générer une simulation interactive.');
        }

        return $this->run($conversation->getWorkspace(), $user, $conversation, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function run(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        array $input,
    ): array {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MIRROR_N1);

        $asset = $this->resolveAsset($workspace, $conversation, $input);
        if ($asset === null) {
            throw new ToolRefusal(
                'Aucun enregistrement prêt n’a été trouvé pour générer cette simulation.',
                'Filme d’abord le tutoriel (sur PC Windows ou dans le navigateur cloud), puis relance la génération de la simulation.',
            );
        }

        $manifest = $asset->getSimulationManifest();
        if (!is_array($manifest) || !is_array($manifest['steps'] ?? null)) {
            $manifest = $this->builder->buildForAsset($asset);
            $this->em->flush();
        }

        $passPercent = isset($input['pass_percent']) && is_numeric($input['pass_percent'])
            ? max(1, min(100, (int) $input['pass_percent']))
            : 80;

        $lessonAdded = null;
        if (is_string($input['course_id'] ?? null) && trim($input['course_id']) !== '') {
            $course = $this->courses->find(CourseEntity::class, trim($input['course_id']), $workspace);
            if (!$course instanceof CourseEntity) {
                throw new ToolRefusal('Cette formation est introuvable dans votre entreprise.', 'Vérifie l’identifiant de la formation.');
            }
            $section = null;
            if (is_string($input['section_id'] ?? null) && trim($input['section_id']) !== '') {
                $candidateSection = $this->courses->find(CourseSectionEntity::class, trim($input['section_id']), $workspace);
                if ($candidateSection instanceof CourseSectionEntity && $candidateSection->getCourse()->getId()->equals($course->getId())) {
                    $section = $candidateSection;
                }
            }
            if ($section === null) {
                $sections = $this->em->getRepository(CourseSectionEntity::class)->findBy(
                    ['course' => $course],
                    ['position' => 'ASC', 'id.value' => 'ASC'],
                    1,
                );
                $section = $sections[0] ?? null;
            }
            if ($section === null) {
                throw new ToolRefusal('Cette formation n’a pas encore de module.', 'Crée d’abord un module dans la formation.');
            }

            $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
                ? ProviderNames::hide(trim($input['title']))
                : ProviderNames::hide('Simulation · ' . ($asset->getTrainingRequest()->getTitle() ?: 'Mise en pratique'));

            $this->courses->addLesson($section, [
                'type' => LessonEntity::SIMULATION,
                'title' => mb_substr($title, 0, LessonEntity::TITLE_MAX),
                'asset_id' => (string) $asset->getId(),
                'request_id' => (string) $asset->getTrainingRequest()->getId(),
                'pass_percent' => $passPercent,
            ]);
            $lessonAdded = [
                'course_id' => (string) $course->getId(),
                'course_title' => ProviderNames::hide($course->getTitle()),
                'title' => mb_substr($title, 0, LessonEntity::TITLE_MAX),
                'pass_percent' => $passPercent,
                'url' => '/app/courses/' . $course->getId(),
            ];
        }

        return [
            'generated' => true,
            'asset_id' => (string) $asset->getId(),
            'request_id' => (string) $asset->getTrainingRequest()->getId(),
            'source' => is_string($manifest['source'] ?? null) ? $manifest['source'] : 'workstation',
            'step_count' => is_array($manifest['steps'] ?? null) ? count($manifest['steps']) : 0,
            'interactive_count' => (int) ($manifest['interactive_count'] ?? 0),
            'pass_percent' => $passPercent,
            'lesson' => $lessonAdded,
        ];
    }

    /** @param array<string,mixed> $input */
    private function resolveAsset(
        WorkspaceEntity $workspace,
        ?ConversationEntity $conversation,
        array $input,
    ): ?MediaAssetEntity {
        if (is_string($input['asset_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', trim($input['asset_id'])) === 1) {
            $found = $this->em->find(MediaAssetEntity::class, new Id(trim($input['asset_id'])));
            if ($found instanceof MediaAssetEntity && $found->getWorkspace()->getId()->equals($workspace->getId())) {
                return $found;
            }
        }

        $request = null;
        if (is_string($input['request_id'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', trim($input['request_id'])) === 1) {
            $foundReq = $this->em->find(TrainingRequestEntity::class, new Id(trim($input['request_id'])));
            if ($foundReq instanceof TrainingRequestEntity && $foundReq->getWorkspace()->getId()->equals($workspace->getId())) {
                $request = $foundReq;
            }
        }
        $request ??= $conversation?->getTrainingRequest();
        if ($request === null || !$request->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        return $this->library->latest($request);
    }
}
