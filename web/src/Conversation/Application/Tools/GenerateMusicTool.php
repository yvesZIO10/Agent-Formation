<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\MusicAnalyzer;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\MusicGenerator;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Generates an original studio music track via Google Lyria 3 on OpenRouter,
 * automatically measures its exact BPM, beat grid, drop timestamp, and 1s energy curve,
 * stores it privately in object storage, and wires it into the 3-band -14 LUFS cinema mixer
 * (with automatic drop alignment onto the chosen voiceover/scene moment).
 */
final class GenerateMusicTool extends TrainingTool
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private MediaStore $store,
        private MusicGenerator $generator,
        private MusicAnalyzer $analyzer,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'generate_music';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Compose une vraie piste musicale studio originale sur mesure (stéréo 44,1/48 kHz) adaptée au sujet et à l\'émotion du film, puis mesure automatiquement son vrai BPM, sa grille rythmique (temps et doubles-croches), l\'instant exact de son drop (`drop_s`) et sa courbe d\'énergie seconde par seconde. '
                . 'Utilise cet outil en Directeur Artistique dès qu\'une vraie bande-son originale élève le film (lancement produit, film de marque, showreel, storytelling) plutôt que de te limiter à des accords synthétisés ; tu peux même combiner cette piste musicale (mixée automatiquement en sidechain 3 bandes +9 dB / -14 LUFS sous la voix off) avec des micro-SFX précis dans `window.renderAudio()`. '
                . 'Indique `target_drop_s` (ou passe ensuite `music_target_drop_s` dans `draft_2d_video`) pour que le vrai drop mesuré de la musique tombe au milliseconde près sur la phrase clé du film. '
                . 'Rédige `prompt` en ANGLAIS musical précis (genre, instruments, texture, tempo cible en BPM, progression intro → montée → drop). Ne mentionne jamais le nom du modèle ni du fournisseur au créateur.',
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre du film en préparation (si pas encore créé).'],
                'prompt' => ['type' => 'string', 'description' => 'Brief musical précis en anglais : genre, instruments, ambiance, tempo cible (ex. 122 BPM), structure (ex. minimal felt piano intro building into an energetic warm synth drop). Instrumental par défaut.'],
                'duration_mode' => ['type' => 'string', 'enum' => ['clip', 'full'], 'description' => '"clip" (~30 s, rapide, idéal pour films de 15 à 30 s — défaut) ou "full" (piste complète 1 à 3 min pour formations longues).'],
                'target_drop_s' => ['type' => 'number', 'minimum' => 0, 'maximum' => 180, 'description' => 'Seconde exacte dans ton film où tu veux que le drop mesuré de la musique tombe (ex. début de la phrase clé issue de `prepare_voiceover`). Optionnel : modifiable ensuite via `music_target_drop_s` dans `draft_2d_video`.'],
                'allow_vocals' => ['type' => 'boolean', 'description' => 'False par défaut (recommandé dès qu\'il y a une voix off : 100 % instrumental). Passe à true uniquement pour un film sans voix off où tu veux du chant.'],
            ], ['prompt']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$this->generator->isConfigured()) {
            throw new RuntimeException("La génération musicale n'est pas configurée sur cette plateforme (clé API manquante).");
        }
        $prompt = is_string($input['prompt'] ?? null) ? trim($input['prompt']) : '';
        if ($prompt === '') {
            throw new RuntimeException('Indique une description musicale précise (genre, instruments, tempo, structure).');
        }
        $mode = ($input['duration_mode'] ?? 'clip') === 'full' ? 'full' : 'clip';
        $allowVocals = ($input['allow_vocals'] ?? false) === true;
        $targetDropS = isset($input['target_drop_s']) && (is_int($input['target_drop_s']) || is_float($input['target_drop_s']))
            ? round(max(0.0, min(180.0, (float) $input['target_drop_s'])), 3)
            : null;

        $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
            ? mb_substr(trim($input['title']), 0, Draft2dVideoTool::TITLE_MAX)
            : 'Film animé';

        $request = $conversation->getTrainingRequest();
        if ($request === null || $request->getSoftware() !== TrainingSoftware::ANIMATION_2D) {
            $request = new TrainingRequestEntity($conversation->getWorkspace(), $user, $title, TrainingSoftware::ANIMATION_2D);
            $request->entitle($title);
            $request->markServerRendered();
            $this->em->persist($request);
            $conversation->attach($request);
        }
        $asset = $this->playback->ofRequest($request);
        if ($asset === null) {
            $asset = MediaAssetEntity::for2d($request, 20000, [['step' => 1, 'start_ms' => 0, 'end_ms' => 20000]]);
            $this->em->persist($asset);
        }
        $this->em->flush();

        $generated = $this->generator->generate($prompt, $mode, $allowVocals);
        $analysis = $this->analyzer->analyzeBytes($generated['bytes'], $generated['ext']);

        $fileName = 'lyria_soundtrack.' . $generated['ext'];
        $key = $asset->prefix() . 'assets/' . $fileName;
        $this->store->put($key, $generated['bytes'], $generated['mime']);

        $offsetS = self::computeOffset($analysis['drop_s'], $targetDropS, $analysis['bpm'], $analysis['duration_s']);

        $narration = $asset->getNarration() ?? [];
        $narration['music'] = [
            'key' => $key,
            'name' => $fileName,
            'mime' => $generated['mime'],
            'model' => $generated['model'],
            'prompt' => mb_substr($prompt, 0, 500),
            'duration_s' => $analysis['duration_s'],
            'bpm' => $analysis['bpm'],
            'beat_s' => $analysis['beat_s'],
            'sixteenth_s' => $analysis['sixteenth_s'],
            'drop_s' => $analysis['drop_s'],
            'drop_strength' => $analysis['drop_strength'],
            'target_drop_s' => $targetDropS,
            'offset_s' => $offsetS,
            'energy_curve' => $analysis['energy_curve'],
        ];
        $asset->narrate($narration);
        $this->em->flush();

        return [
            'generated' => true,
            'asset' => 'assets/' . $fileName,
            'duration_s' => $analysis['duration_s'],
            'bpm' => $analysis['bpm'],
            'beat_s' => $analysis['beat_s'],
            'sixteenth_s' => $analysis['sixteenth_s'],
            'drop_s' => $analysis['drop_s'],
            'drop_strength' => $analysis['drop_strength'],
            'target_drop_s' => $targetDropS,
            'recommended_offset_s' => $offsetS,
            'energy_curve' => $analysis['energy_curve'],
            'next' => "Piste musicale originale enregistrée et analysée ({$analysis['bpm']} BPM, drop mesuré à {$analysis['drop_s']} s, durée {$analysis['duration_s']} s). "
                . "Lors de `draft_2d_video`, passe `music_target_drop_s` (ex. le début exact de ta phrase clé dans `word_timings`) pour que le mixeur 3-bandes `-14 LUFS` cale automatiquement le vrai drop dessus ; "
                . "`window.__MUSIC_TIMING` (`{bpm, beat_s, sixteenth_s, drop_s, target_drop_s, offset_s}`) sera injecté dans ta composition HTML/SVG/Canvas pour rythmer tes cuts, rafales et transitions sur le vrai tempo ! "
                . "Tu peux aussi garder `window.renderAudio()` uniquement pour des micro-SFX secs (clics, touches, whooshes) qui se superposeront proprement par-dessus la musique.",
        ];
    }

    /**
     * Computes the clean playback start offset into the music file so its measured `drop_s`
     * aligns with `target_drop_s` without leaving dead air at `t = 0`.
     */
    public static function computeOffset(float $dropS, ?float $targetDropS, float $bpm, float $durationS): float
    {
        if ($targetDropS === null || $targetDropS <= 0.0) {
            return 0.0;
        }
        $raw = $dropS - $targetDropS;
        if ($raw >= 0.0) {
            return round(min($raw, max(0.0, $durationS - 2.0)), 3);
        }
        // Measured drop is earlier than target_drop_s: shift forward by integer bars if possible, else start at 0.
        $barS = max(1.0, 4.0 * 60.0 / max(60.0, $bpm));
        while ($raw < 0.0 && ($raw + $barS) < max(0.0, $durationS - 4.0)) {
            $raw += $barS;
        }

        return round(max(0.0, $raw), 3);
    }
}
