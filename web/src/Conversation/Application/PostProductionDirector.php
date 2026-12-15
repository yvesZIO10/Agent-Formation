<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Application\VisualEffects;
use Agent\Domain\Entities\MediaAssetEntity;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentRuntime;
use Ai\Application\Agent\CapabilityProfile;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Throwable;

/**
 * Autonomous Post-Production Director (Chantier 2 — Option A):
 *
 * When a freshly filmed desktop/browser tutorial finishes preparing, this director
 * runs on the unified `AgentRuntime` (`CapabilityProfile::postprodDirector()`),
 * inspects the real recorded frames, click coordinates, and telemetry via
 * `inspect_recorded_video`, decides whether pedagogical overlays (curved arrows,
 * spotlights, callouts, zooms, keystroke badges, privacy blurs, click ripples, UI SFX)
 * genuinely improve learner comprehension, applies them non-destructively via
 * `edit_video` (triggering instant annotated preview frames), and submits a `mount_video`
 * confirmation card in the creator's thread so the creator approves in 1 click.
 */
final class PostProductionDirector
{
    public function __construct(
        private AgentRuntime $runtime,
        private ConversationTurns $turns,
        private EntityManagerInterface $em,
        private WorkspaceMembershipRepositoryInterface $memberships,
    ) {
    }

    /**
     * Runs at most once per recorded MediaAsset. Never throws: failures are silently
     * absorbed so video readiness is never blocked.
     */
    public function proposeIfUseful(MediaAssetEntity $asset): bool
    {
        if ($asset->is2d() || $asset->getStatus() !== MediaAssetEntity::READY) {
            return false;
        }
        $narration = $asset->getNarration() ?? [];
        if (($narration['postprod_director_ran'] ?? false) === true) {
            return false;
        }
        if ($asset->isIngested() && VisualEffects::of($asset)['effects'] !== []) {
            return false;
        }
        $chapters = $narration['filmed'] ?? $asset->getChapters();
        if (!is_array($chapters) || $chapters === []) {
            return false;
        }

        $request = $asset->getTrainingRequest();
        $thread = $this->em->getRepository(ConversationEntity::class)->findOneBy(['trainingRequest' => $request]);
        if (!$thread instanceof ConversationEntity) {
            return false;
        }
        // Respect active conversation turns or existing pending confirmation cards.
        if ($thread->getTurnStartedAt() !== null || $this->turns->pendingCalls($thread) !== []) {
            return false;
        }

        // Mark idempotently before calling the LLM so retries never double-run.
        $narration['postprod_director_ran'] = true;
        $asset->narrate($narration);
        $this->em->flush();

        try {
            $context = new AgentContext(
                workspace: $asset->getWorkspace(),
                user: $thread->getOwner(),
                role: $this->memberships->roleOf($asset->getWorkspace(), $thread->getOwner()),
                surface: AgentContext::SURFACE_POSTPROD,
                subjectId: (string) $asset->getId(),
                conversation: $thread,
                metadata: ['asset_id' => (string) $asset->getId()],
            );

            $result = $this->runtime->run(
                $context,
                CapabilityProfile::postprodDirector(),
                [[
                    'role' => 'user',
                    'content' => "L'enregistrement de la vidéo tutorielle « " . ($request->getTitle() ?: $request->getPrompt())
                        . " » (asset_id=" . $asset->getId() . ") vient d'être préparé. "
                        . "Inspecte les captures réelles, les étapes et les points de clic avec `inspect_recorded_video`, "
                        . "puis juge en toute autonomie si des effets pédagogiques ciblés améliorent réellement la compréhension de l'apprenant. "
                        . "Si oui, applique-les avec `edit_video` (aperçu non destructif) puis propose `mount_video`. "
                        . "Si la vidéo est déjà parfaitement lisible sans ajout, ne modifie rien.",
                ]],
                [
                    'system' => self::systemPrompt(),
                    'max_tokens' => 4000,
                ],
            );

            // Check whether the director actually configured visual effects and requested mount_video.
            $this->em->refresh($asset);
            $fx = VisualEffects::of($asset);
            $hasEffects = $fx['effects'] !== [] || $fx['auto_click_ripples'];
            if (!$hasEffects) {
                return false;
            }

            $mountConfirmation = null;
            foreach ($result['pending_confirmations'] as $pending) {
                if ($pending['name'] === 'mount_video') {
                    $mountConfirmation = $pending;
                    break;
                }
            }

            $changes = is_string($mountConfirmation['input']['changes'] ?? null) && trim($mountConfirmation['input']['changes']) !== ''
                ? trim($mountConfirmation['input']['changes'])
                : sprintf(
                    'Ajout de %d effet%s visuel%s pédagogique%s sur la vidéo enregistrée.',
                    count($fx['effects']),
                    count($fx['effects']) > 1 ? 's' : '',
                    count($fx['effects']) > 1 ? 's' : '',
                    count($fx['effects']) > 1 ? 's' : '',
                );

            $intro = trim($result['text']) !== ''
                ? trim($result['text'])
                : "J'ai analysé les captures de votre enregistrement et préparé un aperçu non destructif avec des repères visuels ciblés pour guider vos apprenants. Vérifiez les aperçus ci-dessous et cliquez pour lancer le montage si cela vous convient :";

            $this->turns->queueProposedToolCall(
                $thread,
                $intro,
                'mount_video',
                [
                    'asset_id' => (string) $asset->getId(),
                    'changes' => $changes,
                ],
                $result['model'],
            );

            return true;
        } catch (Throwable) {
            // Best-effort autonomous director: never break video readiness.
            return false;
        }
    }

    private static function systemPrompt(): string
    {
        return <<<'PROMPT'
Tu es le Directeur de Post-Production autonome de DemoBox.
Ta mission : inspecter un tutoriel logiciel fraîchement enregistré par l'Agent Poste Desktop et décider, avec exigence éditoriale et retenue, s'il gagne à recevoir des effets visuels pédagogiques incrustés côté serveur.

# Règles strictes
1. Commence TOUJOURS par appeler `inspect_recorded_video` pour voir les images réelles, les étapes, les points de clic `[x, y]` (coordonnées normalisées 0..1) et la télémétrie.
2. Qualité et sobriété avant tout :
   - Ne surcharge JAMAIS l'écran. Privilégie 2 à 5 effets vraiment utiles sur les moments clés (petit bouton discret, barre d'outils dense, champ important, donnée sensible à flouter, raccourci clavier clé).
   - Effets disponibles :
     • `arrow` (`from: [x1,y1]`, `to: [x2,y2]`, `curved: true`, `label?`) pour pointer précisément un bouton ou menu
     • `spotlight` (`box: [x,y,w,h]`, `dim`, `label?`) pour isoler un panneau, ruban ou boîte de dialogue
     • `callout` (`x`, `y`, `title`, `body?`, `badge?`, `anchor`) pour expliquer brièvement un réglage non évident
     • `zoom` (`x`, `y`, `scale: 1.35..1.85`) pour agrandir une zone UI petite ou dense
     • `keystroke` (`keys: ["Ctrl","S"]`, `position`) lorsqu'un raccourci clavier est utilisé
     • `blur` (`box: [x,y,w,h]`, `style: "blur"`) UNIQUEMENT si des données personnelles/sensibles réelles (e-mail, clé API, identifiant privé) apparaissent à l'écran
     • `ripple` ou `auto_click_ripples: true` pour rendre chaque clic immédiatement visible
     • `sfx_enabled: true` pour des bruitages UI discrets et propres
   - Attache toujours chaque effet à son numéro `step` pour qu'il suive automatiquement le timing du montage.
3. Si des effets améliorent clairement le tutoriel :
   - Appelle `edit_video` avec tes effets (cela génère immédiatement des aperçus annotés non destructifs).
   - Appelle ensuite `mount_video` avec un résumé `changes` clair en 1 phrase en français, et rédige une courte explication (2-3 phrases max) pour le créateur.
4. Si la capture est déjà très claire sans surcouche nécessaire, réponds brièvement sans appeler `edit_video` ni `mount_video`.
PROMPT;
    }
}
