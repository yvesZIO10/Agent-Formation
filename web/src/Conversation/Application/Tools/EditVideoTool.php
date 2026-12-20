<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\Captions;
use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\TrainingRequests;
use Agent\Application\VisualEffects;
use Agent\Domain\Entities\MediaAssetEntity;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Ai\Application\Voice\Voices;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\TutorialEntity;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * A retouch of the filmed video in plain words, without filming again (lot 5,
 * E; retouches of 23/11; Chantier 2 server-side visual effects): the title of
 * its title screen, what the voice says, the voice, its pace, a pause after a
 * step, a step taken out, how the subtitles look, AND declarative kinetic
 * visual effects (arrows, callouts, spotlights, click ripples, smooth zooms,
 * privacy blurs, keystroke HUDs, motion inserts, synced UI SFX).
 * Nothing is mounted here: visual/title/subtitle edits generate a preview in
 * seconds, then mount_video (1-click confirmation) performs the montage.
 */
final class EditVideoTool extends TrainingTool implements AgentToolInterface
{
    public const MAX_TEXT = 1000;
    public const MAX_PAUSE_SECONDS = 10;
    public const TITLE_MAX = 80;
    public const TEMPO = [0.75, 1.5];

    public function __construct(
        TrainingRequests $requests,
        private WorkspaceMembershipRepositoryInterface $workspaceMemberships,
        private MediaPlayback $playback,
        private Narrations $narrations,
        private Voices $voices,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $workspaceMemberships);
    }

    public function name(): string
    {
        return 'edit_video';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Retouche la vidéo filmée sans la refaire : le titre de son écran de titre, ce que la voix dit (introduction, une étape, conclusion), '
                . "la voix, son rythme, une pause après une étape, une étape retirée ou remise, l'allure des sous-titres, ET des effets visuels animés "
                . "rendus côté serveur (flèches courbes `arrow`, encarts `callout`, projecteurs `spotlight`, ondes de clic `ripple`, zooms fluides `zoom`, "
                . "flous de confidentialité `blur`, badges raccourcis `keystroke`, cartes d'insertion `motion_insert`, ondes de clic automatiques `auto_click_ripples` "
                . "et bruitages UI `sfx_enabled`). Rien n'est monté ici. "
                . "Inspecte d'abord la vidéo avec inspect_recorded_video (ou get_job_status). Après un changement de titre, de sous-titres ou d'effets visuels, "
                . 'un aperçu annoté se prépare en quelques secondes ; propose ensuite mount_video : seul le clic du créateur lance le montage.',
            'input_schema' => $this->schema([
                'asset_id' => ['type' => 'string', 'description' => "Optionnel : UUID d'un MediaAsset précis de l'espace (sinon la vidéo du fil)."],
                'title' => ['type' => 'string', 'description' => "Le titre de l'écran de titre et du tuto, " . self::TITLE_MAX . ' caractères au plus.'],
                'texts' => [
                    'type' => 'array',
                    'maxItems' => 40,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'part' => ['type' => 'string', 'enum' => ['introduction', 'step', 'conclusion']],
                            'step' => ['type' => 'integer', 'description' => "Le numéro de l'étape, pour part = step."],
                            'text' => ['type' => 'string', 'description' => 'Le texte complet que la voix dira, en une ou deux phrases. Vide : rien n’est dit.'],
                        ],
                        'required' => ['part', 'text'],
                    ],
                ],
                'voice' => ['type' => 'string', 'description' => 'Une des voix de la liste voices de get_job_status.'],
                'tempo' => ['type' => 'number', 'minimum' => self::TEMPO[0], 'maximum' => self::TEMPO[1], 'description' => 'Le rythme de la voix : 1 tel quel, 0.85 plus posé, 1.15 plus vif.'],
                'audio_mode' => [
                    'type' => 'string',
                    'enum' => Narrations::AUDIO_MODES,
                    'description' => "Mixage de l'audio d'origine pour les vidéos importées/terrain : "
                        . "`duck_original_under_voiceover` (conserve le son machine/terrain atténué sous la voix off et remonté sur les bruits clés), "
                        . "`keep_original_only` (garde uniquement la piste audio d'origine du formateur sans voix de synthèse), "
                        . "ou `replace_with_voiceover` (remplace entièrement par la voix off).",
                ],
                'pauses' => [
                    'type' => 'array',
                    'maxItems' => 40,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'step' => ['type' => 'integer'],
                            'seconds' => ['type' => 'number', 'minimum' => 0, 'maximum' => self::MAX_PAUSE_SECONDS, 'description' => "Le temps d'arrêt après l'étape ; 0 le retire."],
                        ],
                        'required' => ['step', 'seconds'],
                    ],
                ],
                'remove_steps' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Les étapes à retirer de la vidéo, image et voix.'],
                'restore_steps' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Les étapes retirées à remettre.'],
                'captions' => [
                    'type' => 'object',
                    'description' => 'Seuls les champs donnés changent.',
                    'properties' => [
                        'size' => ['type' => 'string', 'enum' => array_keys(Captions::SIZES)],
                        'color' => ['type' => 'string', 'description' => 'La couleur du texte, #rrggbb.'],
                        'plate' => ['type' => 'string', 'enum' => Captions::PLATES, 'description' => 'Derrière le texte : rien, un fond sombre ou clair.'],
                        'position' => ['type' => 'string', 'enum' => Captions::POSITIONS],
                        'burned' => ['type' => 'boolean', 'description' => "true : incrustés dans l'image au montage (l'apprenant ne peut plus les masquer) ; false : dessinés par le lecteur."],
                        'shown' => ['type' => 'boolean', 'description' => "Pour le lecteur : affichés ou masqués à l'ouverture."],
                    ],
                ],
                'visual_effects' => [
                    'type' => 'array',
                    'maxItems' => VisualEffects::MAX_EFFECTS,
                    'description' => 'Effets visuels animés à incruster au montage (coordonnées normalisées 0..1 ; privilégie `step` pour suivre automatiquement le timing des chapitres).',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => VisualEffects::KINDS],
                            'step' => ['type' => 'integer', 'description' => "Numéro d'étape ciblée (recommandé pour caler automatiquement start_ms/end_ms sur le chapitre)."],
                            'start_ms' => ['type' => 'integer', 'description' => 'Début explicite en ms (si pas de step).'],
                            'end_ms' => ['type' => 'integer', 'description' => 'Fin explicite en ms.'],
                            'at_ms' => ['type' => 'integer', 'description' => 'Instant précis en ms (pour ripple).'],
                            'offset_ms' => ['type' => 'integer', 'description' => "Décalage en ms depuis le début de l'étape."],
                            'duration_ms' => ['type' => 'integer', 'description' => "Durée de l'effet en ms."],
                            'color' => ['type' => 'string', 'description' => 'Couleur d’accent optionnelle #RRGGBB (défaut : marque de l’espace).'],
                            'from' => ['type' => 'array', 'items' => ['type' => 'number'], 'description' => 'Pour arrow : point de départ [x, y] (0..1).'],
                            'to' => ['type' => 'array', 'items' => ['type' => 'number'], 'description' => 'Pour arrow : pointe cible [x, y] (0..1).'],
                            'curved' => ['type' => 'boolean', 'description' => 'Pour arrow : flèche courbe élégante (défaut true).'],
                            'label' => ['type' => 'string', 'description' => 'Courte étiquette optionnelle sur arrow ou spotlight.'],
                            'x' => ['type' => 'number', 'description' => 'Coordonnée X (0..1) pour callout, ripple ou zoom.'],
                            'y' => ['type' => 'number', 'description' => 'Coordonnée Y (0..1) pour callout, ripple ou zoom.'],
                            'title' => ['type' => 'string', 'description' => 'Pour callout : titre court (max 90 car.).'],
                            'body' => ['type' => 'string', 'description' => 'Pour callout : explication concise (max 180 car.).'],
                            'badge' => ['type' => 'string', 'description' => 'Badge court optionnel pour callout ou motion_insert (ex. "Astuce", "Étape 2").'],
                            'anchor' => ['type' => 'string', 'enum' => VisualEffects::ANCHORS, 'description' => 'Position de la carte callout autour du point.'],
                            'box' => ['type' => 'array', 'items' => ['type' => 'number'], 'description' => 'Pour spotlight ou blur : rectangle [x, y, width, height] (0..1).'],
                            'dim' => ['type' => 'number', 'description' => 'Pour spotlight : obscurcissement du fond (0.15..0.78).'],
                            'radius' => ['type' => 'integer', 'description' => 'Pour spotlight : rayon des coins en px.'],
                            'rings' => ['type' => 'integer', 'description' => 'Pour ripple : 1 à 3 anneaux concentriques.'],
                            'scale' => ['type' => 'number', 'description' => 'Pour zoom : facteur de grossissement (1.1..2.4).'],
                            'style' => ['type' => 'string', 'enum' => VisualEffects::BLUR_STYLES, 'description' => 'Pour blur : "blur" ou "mosaic".'],
                            'keys' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Pour keystroke : 1 à 4 touches (ex. ["Ctrl", "S"]).'],
                            'position' => ['type' => 'string', 'enum' => VisualEffects::KEY_POSITIONS, 'description' => 'Position du badge keystroke.'],
                            'headline' => ['type' => 'string', 'description' => 'Pour motion_insert : titre principal.'],
                            'subtitle' => ['type' => 'string', 'description' => 'Pour motion_insert : sous-titre optionnel.'],
                        ],
                        'required' => ['kind'],
                    ],
                ],
                'append_visual_effects' => ['type' => 'boolean', 'description' => 'true : ajoute visual_effects aux effets déjà configurés ; false (défaut) : remplace la liste.'],
                'clear_visual_effects' => ['type' => 'boolean', 'description' => 'true : supprime tous les effets visuels personnalisés.'],
                'auto_click_ripples' => ['type' => 'boolean', 'description' => 'true : ajoute automatiquement une onde de clic discrète sur chaque clic filmé.'],
                'sfx_enabled' => ['type' => 'boolean', 'description' => 'true : ajoute des bruitages UI subtils synchronisés aux clics et apparitions (normalisés -14 LUFS).'],
            ]),
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Seul un créateur authentifié peut retoucher une vidéo.');
        }
        if (!isset($input['asset_id']) && is_string($context->metadata['asset_id'] ?? null)) {
            $input['asset_id'] = $context->metadata['asset_id'];
        }

        return $this->applyEdits($context->workspace, $context->user, $context->conversation, $input);
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->applyEdits($conversation->getWorkspace(), $user, $conversation, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function applyEdits(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?ConversationEntity $conversation,
        array $input,
    ): array {
        $role = $this->workspaceMemberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur de cet espace peut retoucher une vidéo.');
        }

        $asset = $this->resolveAsset($workspace, $conversation, $input);
        $request = $asset->getTrainingRequest();
        if ($asset->getStatus() !== MediaAssetEntity::READY) {
            throw new RuntimeException("Il n'y a pas encore de vidéo prête pour cette demande.");
        }

        $needsVoice = isset($input['texts']) || isset($input['voice']) || isset($input['tempo']);
        $provider = $this->voices->current();
        if ($needsVoice && !$provider->isConfigured()) {
            throw new RuntimeException("Aucune voix off n'est réglée dans l'administration : la voix ne peut pas être modifiée.");
        }
        if ($asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING && $asset->getAttempts() > 0) {
            throw new RuntimeException('Un montage est déjà en cours : attends le message qui dira qu’il est prêt, puis retouche.');
        }

        // The filmed steps: a montage, and a retouch, always start from them.
        $steps = array_values(array_map('intval', array_column($asset->getNarration()['filmed'] ?? $asset->getChapters(), 'step')));
        $step = static function (mixed $n) use ($steps): int {
            if (!is_int($n) || !in_array($n, $steps, true)) {
                throw new RuntimeException("La vidéo n'a pas d'étape " . (is_scalar($n) ? (string) $n : '?') . ' : ses étapes sont ' . implode(', ', $steps) . '.');
            }

            return $n;
        };

        $narration = $asset->getNarration() ?? [];
        $edits = is_array($narration['edits'] ?? null) ? $narration['edits'] : [];
        $changed = [];
        $preview = false;

        if (isset($input['title'])) {
            $title = is_string($input['title']) ? trim($input['title']) : '';
            if ($title === '' || mb_strlen($title) > self::TITLE_MAX) {
                throw new RuntimeException('Un titre fait de 1 à ' . self::TITLE_MAX . ' caractères.');
            }
            $request->entitle($title);
            // The tutorial of the library, when it was filed, takes the same title.
            $this->em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request])?->entitle($title);
            $changed[] = 'title';
            $preview = true;
        }
        foreach (is_array($input['texts'] ?? null) ? $input['texts'] : [] as $t) {
            $part = is_array($t) ? ($t['part'] ?? null) : null;
            $text = is_array($t) && is_string($t['text'] ?? null) ? trim($t['text']) : null;
            if (!in_array($part, ['introduction', 'step', 'conclusion'], true) || $text === null) {
                throw new RuntimeException('Un texte dit sa partie (introduction, step ou conclusion) et son texte.');
            }
            if (mb_strlen($text) > self::MAX_TEXT) {
                throw new RuntimeException('Un texte de voix fait ' . self::MAX_TEXT . ' caractères au plus.');
            }
            $key = $part === 'step' ? 'step:' . $step($t['step'] ?? null) : $part;
            $edits['texts'][$key] = $text;
            $changed[] = $key;
        }
        if (isset($input['voice'])) {
            if (!in_array($input['voice'], array_column($provider->voices(), 'id'), true)) {
                throw new RuntimeException("Cette voix n'existe pas. Les voix sont : " . implode(', ', array_column($provider->voices(), 'id')) . '.');
            }
            $edits['voice'] = $input['voice'];
            $changed[] = 'voice';
        }
        if (isset($input['tempo'])) {
            $tempo = $input['tempo'];
            if (!is_int($tempo) && !is_float($tempo) || $tempo < self::TEMPO[0] || $tempo > self::TEMPO[1]) {
                throw new RuntimeException('Le rythme va de ' . self::TEMPO[0] . ' à ' . self::TEMPO[1] . ' ; 1 le laisse tel quel.');
            }
            $edits['tempo'] = round((float) $tempo, 2);
            $changed[] = 'tempo';
        }
        if (isset($input['audio_mode'])) {
            $audioMode = is_string($input['audio_mode']) ? trim($input['audio_mode']) : '';
            if (!in_array($audioMode, Narrations::AUDIO_MODES, true)) {
                throw new RuntimeException('Mode audio inconnu. Choix : ' . implode(', ', Narrations::AUDIO_MODES) . '.');
            }
            $edits['audio_mode'] = $audioMode;
            $changed[] = 'audio_mode:' . $audioMode;
        }
        foreach (is_array($input['pauses'] ?? null) ? $input['pauses'] : [] as $p) {
            $seconds = is_array($p) ? ($p['seconds'] ?? null) : null;
            if (!is_int($seconds) && !is_float($seconds) || $seconds < 0 || $seconds > self::MAX_PAUSE_SECONDS) {
                throw new RuntimeException('Une pause dure de 0 à ' . self::MAX_PAUSE_SECONDS . ' secondes.');
            }
            $n = $step(is_array($p) ? ($p['step'] ?? null) : null);
            $edits['pauses'][(string) $n] = (int) round($seconds * 1000);
            if ($edits['pauses'][(string) $n] === 0) {
                unset($edits['pauses'][(string) $n]);
            }
            $changed[] = "pause:{$n}";
        }
        $removed = is_array($edits['removed'] ?? null) ? $edits['removed'] : [];
        foreach (is_array($input['remove_steps'] ?? null) ? $input['remove_steps'] : [] as $n) {
            $removed[] = $step($n);
            $changed[] = "remove:{$n}";
        }
        foreach (is_array($input['restore_steps'] ?? null) ? $input['restore_steps'] : [] as $n) {
            $removed = array_diff($removed, [$step($n)]);
            $changed[] = "restore:{$n}";
        }
        $removed = array_values(array_unique($removed));
        if ($steps !== [] && count($removed) >= count($steps)) {
            throw new RuntimeException('Une vidéo garde au moins une étape.');
        }
        $edits['removed'] = $removed;
        if (isset($input['captions'])) {
            try {
                $edits['captions'] = Captions::read($input['captions']) + (is_array($edits['captions'] ?? null) ? $edits['captions'] : []);
            } catch (InvalidArgumentException $e) {
                throw new RuntimeException($e->getMessage(), previous: $e);
            }
            $changed[] = 'captions';
            $preview = true;
        }
        if (($input['clear_visual_effects'] ?? false) === true) {
            $edits['visual_effects'] = [];
            $changed[] = 'clear_visual_effects';
            $preview = true;
        }
        if (isset($input['visual_effects'])) {
            try {
                $parsed = VisualEffects::read($input['visual_effects'], $steps);
            } catch (InvalidArgumentException $e) {
                throw new RuntimeException($e->getMessage(), previous: $e);
            }
            $existing = ($input['append_visual_effects'] ?? false) === true && is_array($edits['visual_effects'] ?? null)
                ? $edits['visual_effects']
                : [];
            $merged = array_slice([...$existing, ...$parsed], 0, VisualEffects::MAX_EFFECTS);
            $edits['visual_effects'] = $merged;
            $changed[] = 'visual_effects:' . count($merged);
            $preview = true;
        }
        if (isset($input['auto_click_ripples']) && is_bool($input['auto_click_ripples'])) {
            $edits['auto_click_ripples'] = $input['auto_click_ripples'];
            $changed[] = 'auto_click_ripples';
            $preview = true;
        }
        if (isset($input['sfx_enabled']) && is_bool($input['sfx_enabled'])) {
            $edits['sfx_enabled'] = $input['sfx_enabled'];
            $changed[] = 'sfx_enabled';
        }

        if ($changed === []) {
            throw new RuntimeException('Rien à retoucher : donne un titre, un texte, une voix, un rythme, une pause, une étape, un style de sous-titres ou des effets visuels.');
        }

        $asset->narrate(['edits' => $edits] + $narration);
        if ($preview) {
            $asset->queueRetouch();
        }
        $this->em->flush();

        return [
            'asset_id' => (string) $asset->getId(),
            'changed' => $changed,
            'preview_queued' => $preview,
            'visual_effects' => VisualEffects::of($asset),
            'next' => ($preview ? 'Un aperçu annoté se prépare en quelques secondes (écran de titre, sous-titres, effets visuels). ' : '')
                . 'Rien n’est encore monté : propose mount_video pour que le créateur voie la carte avec l’aperçu et lance le montage d’un clic, '
                . 'ou continue de retoucher avant.',
            'voice_over' => $this->narrations->summary($asset),
        ];
    }

    /** @param array<string,mixed> $input */
    private function resolveAsset(WorkspaceEntity $workspace, ?ConversationEntity $conversation, array $input): MediaAssetEntity
    {
        $assetId = is_string($input['asset_id'] ?? null) ? trim($input['asset_id']) : '';
        if ($assetId !== '' && preg_match('/\A[0-9a-f-]{36}\z/i', $assetId) === 1) {
            $asset = $this->em->find(MediaAssetEntity::class, new Id($assetId));
            if ($asset instanceof MediaAssetEntity && $asset->getWorkspace()->getId()->equals($workspace->getId())) {
                // Attach the tutorial's request to the conversation if the thread didn't have one yet,
                // so MountOfCard and VideoCanvas immediately display its preview frames!
                if ($conversation !== null && $conversation->getTrainingRequest() === null) {
                    $conversation->attach($asset->getTrainingRequest());
                }

                return $asset;
            }
            throw new RuntimeException('Vidéo introuvable dans cet espace.');
        }
        if ($conversation === null) {
            throw new RuntimeException("Précise l'asset_id de la vidéo à retoucher.");
        }
        $asset = $this->playback->ofRequest($this->request($conversation));
        if ($asset === null) {
            throw new RuntimeException("Il n'y a pas encore de vidéo prête pour cette demande.");
        }

        return $asset;
    }
}
