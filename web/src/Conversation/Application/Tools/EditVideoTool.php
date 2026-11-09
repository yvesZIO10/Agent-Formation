<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Ai\Application\Voice\Voices;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A correction of the filmed video in plain words (lot 5, E): what the voice
 * says, the voice itself, a pause after a step. It makes a new montage from
 * the filmed video, without filming again: it publishes nothing, so it needs
 * no click, as a correction of the scenario.
 */
final class EditVideoTool extends TrainingTool
{
    public const MAX_TEXT = 1000;
    public const MAX_PAUSE_SECONDS = 10;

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
            'description' => 'Corrige la vidéo filmée sans la refaire : réécrit ce que la voix dit (introduction, une étape, conclusion), change de voix, '
                . "ou ajoute une pause après une étape pour la ralentir. Un nouveau montage part aussitôt ; un message dira quand il est prêt. "
                . "Lis d'abord ce que la voix dit avec get_job_status (partie voice_over). Pour raccourcir, écris un texte plus court ou retire la pause.",
            'input_schema' => $this->schema([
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
            ]),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $asset = $this->playback->ofRequest($this->request($conversation));
        if ($asset === null || $asset->getStatus() !== MediaAssetEntity::READY) {
            throw new RuntimeException("Il n'y a pas encore de vidéo prête pour cette demande.");
        }
        $provider = $this->voices->current();
        if (!$provider->isConfigured()) {
            throw new RuntimeException("Aucune voix off n'est réglée dans l'administration : la vidéo ne peut pas être remontée.");
        }
        if ($asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING && $asset->getAttempts() > 0) {
            throw new RuntimeException('Un montage est déjà en cours : attends le message qui dira qu’il est prêt, puis corrige.');
        }

        $steps = array_column($asset->getChapters(), 'step');
        $step = static function (mixed $n) use ($steps): int {
            if (!is_int($n) || !in_array($n, $steps, true)) {
                throw new RuntimeException("La vidéo n'a pas d'étape " . (is_scalar($n) ? (string) $n : '?') . ' : ses étapes sont ' . implode(', ', $steps) . '.');
            }

            return $n;
        };

        $narration = $asset->getNarration() ?? [];
        $edits = is_array($narration['edits'] ?? null) ? $narration['edits'] : [];
        $changed = [];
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
        if ($changed === []) {
            throw new RuntimeException('Rien à corriger : donne un texte, une voix ou une pause.');
        }

        $asset->narrate(['edits' => $edits] + $narration);
        $asset->queueMontage();
        $this->em->flush();

        return [
            'changed' => $changed,
            'next' => 'Le montage corrigé est en cours, à partir de la vidéo filmée : un message dira dans ce fil quand il sera prêt.',
            'voice_over' => $this->narrations->summary($asset),
        ];
    }
}
