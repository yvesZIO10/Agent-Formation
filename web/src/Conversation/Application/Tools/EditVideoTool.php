<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\Captions;
use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Ai\Application\Voice\Voices;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\TutorialEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A retouch of the filmed video in plain words, without filming again (lot 5,
 * E; retouches of 23/11): the title of its title screen, what the voice says,
 * the voice, its pace, a pause after a step, a step taken out, and how the
 * subtitles look. Nothing is mounted here: a change of title or subtitles
 * makes a preview in seconds, then mount_video, on a click, makes the montage.
 */
final class EditVideoTool extends TrainingTool
{
    public const MAX_TEXT = 1000;
    public const MAX_PAUSE_SECONDS = 10;
    public const TITLE_MAX = 80;
    public const TEMPO = [0.75, 1.5];

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private Narrations $narrations,
        private Voices $voices,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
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
                . "la voix, son rythme, une pause après une étape, une étape retirée ou remise, et l'allure des sous-titres (taille, couleur, fond, "
                . "position, incrustés dans l'image ou dessinés par le lecteur, affichés ou masqués à l'ouverture). Rien n'est monté ici. "
                . "Lis d'abord l'état avec get_job_status (partie voice_over). Après un changement de titre ou de sous-titres, un aperçu se prépare en quelques "
                . 'secondes ; propose ensuite mount_video, dont la carte montre cet aperçu : seul le clic du créateur lance le montage.',
            'input_schema' => $this->schema([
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
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $request = $this->request($conversation);
        $asset = $this->playback->ofRequest($request);
        if ($asset === null || $asset->getStatus() !== MediaAssetEntity::READY) {
            throw new RuntimeException("Il n'y a pas encore de vidéo prête pour cette demande.");
        }
        $provider = $this->voices->current();
        if (!$provider->isConfigured()) {
            throw new RuntimeException("Aucune voix off n'est réglée dans l'administration : la vidéo ne peut pas être remontée.");
        }
        if ($asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING && $asset->getAttempts() > 0) {
            throw new RuntimeException('Un montage est déjà en cours : attends le message qui dira qu’il est prêt, puis retouche.');
        }

        // The filmed steps: a montage, and a retouch, always start from them.
        $steps = array_column($asset->getNarration()['filmed'] ?? $asset->getChapters(), 'step');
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
        if (count($removed) >= count($steps)) {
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
        if ($changed === []) {
            throw new RuntimeException('Rien à retoucher : donne un titre, un texte, une voix, un rythme, une pause, une étape ou un style de sous-titres.');
        }

        $asset->narrate(['edits' => $edits] + $narration);
        if ($preview) {
            $asset->queueRetouch();
        }
        $this->em->flush();

        return [
            'changed' => $changed,
            'next' => ($preview ? 'Un aperçu se prépare en quelques secondes (écran de titre, sous-titres). ' : '')
                . 'Rien n’est encore monté : propose mount_video pour que le créateur voie la carte et lance le montage d’un clic, '
                . 'ou continue de retoucher avant.',
            'voice_over' => $this->narrations->summary($asset),
        ];
    }
}
