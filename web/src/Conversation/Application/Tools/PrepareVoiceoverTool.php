<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Application\VoiceProcessor;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Voice\Voices;
use Ai\Application\Voice\VoiceUnavailable;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Synthesizes voiceover tracks via the platform's configured TTS stack, trims long pauses (>280ms -> 200ms),
 * levels phrases 85% toward median RMS inside pauses, and aligns every spoken word to its exact millisecond
 * onset via local per-segment whisper-cli so Claude can lock captions, cuts, and music drops to the voice.
 */
final class PrepareVoiceoverTool extends TrainingTool
{
    public const MAX_LINES = 20;

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private MediaStore $store,
        private Voices $voices,
        private VoiceProcessor $processor,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'prepare_voiceover';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Génère la voix off avec le moteur vocal de la plateforme, raccourcit automatiquement les pauses > 0,28 s à 0,20 s, nivelle chaque phrase à 85 % vers la médiane dans les pauses, puis aligne CHAQUE MOT au milliseconde près par segment (≥ 100 ms) via Whisper recalé sur l\'attaque acoustique mesurée. '
                . 'Appelle cet outil AVANT `draft_2d_video` dès qu\'un film demande des sous-titres/légendes tapés mot à mot, un drop musical calé sur un mot précis, ou des transitions synchronisées au mot exact. '
                . 'La table `word_timings` renvoyée est aussi injectée automatiquement dans `window.__WORD_TIMINGS` lors du rendu.',
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre du film (si pas encore créé).'],
                'language' => ['type' => 'string', 'description' => 'Code langue ISO-2 pour Whisper ("en", "fr", etc., défaut "en").'],
                'voice' => ['type' => 'string', 'description' => 'Identifiant de la voix souhaitée (optionnel, sinon voix par défaut de la plateforme).'],
                'intro_pad_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 3000, 'description' => 'Respiration silencieuse avant la 1re ligne en ms (défaut 400 ms).'],
                'trim_pauses' => ['type' => 'boolean', 'description' => 'Raccourcir les pauses > 0,28 s à 0,20 s (défaut true).'],
                'level_phrases' => ['type' => 'boolean', 'description' => 'Niveler chaque phrase à 85 % vers la médiane dans les pauses (défaut true).'],
                'lines' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_LINES,
                    'description' => 'Les lignes/scènes parlées dans l\'ordre, avec une respiration optionnelle après chaque ligne (`gap_after_ms`) pour laisser respirer un drop musical, un moodboard ou un écran de fin.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'step' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LINES],
                            'text' => ['type' => 'string', 'description' => 'Texte lu à voix haute pour cette ligne/scène.'],
                            'gap_after_ms' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 5000, 'description' => 'Respiration visuelle après cette ligne en ms (ex. 200 ms entre phrases, 900 ms après le drop, 2000 ms de hold final).'],
                        ],
                        'required' => ['text'],
                    ],
                ],
            ], ['lines']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $provider = $this->voices->current();
        if (!$provider->isConfigured()) {
            throw new RuntimeException('Aucune voix off n\'est configurée dans l\'administration.');
        }

        $rawLines = is_array($input['lines'] ?? null) ? $input['lines'] : [];
        if ($rawLines === [] || count($rawLines) > self::MAX_LINES) {
            throw new RuntimeException('Indique entre 1 et ' . self::MAX_LINES . ' lignes à dire.');
        }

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
            $asset = MediaAssetEntity::for2d($request, 10000, [['step' => 1, 'start_ms' => 0, 'end_ms' => 10000]]);
            $this->em->persist($asset);
        }
        $this->em->flush();

        $chosenVoice = is_string($input['voice'] ?? null) ? $input['voice'] : null;
        $voiceIds = array_column($provider->voices(), 'id');
        $voice = ($chosenVoice !== null && in_array($chosenVoice, $voiceIds, true))
            ? $chosenVoice
            : $provider->defaultVoice();
        $lang = is_string($input['language'] ?? null) && preg_match('/\A[a-z]{2}\z/', strtolower($input['language'])) === 1
            ? strtolower($input['language'])
            : 'en';
        $introPadMs = max(0, min(3000, (int) ($input['intro_pad_ms'] ?? 400)));
        $trimPauses = ($input['trim_pauses'] ?? true) !== false;
        $levelPhrases = ($input['level_phrases'] ?? true) !== false;

        $narration = $asset->getNarration() ?? [];
        $spent = (int) ($narration['spent_micro_usd'] ?? 0);
        $known = [];
        foreach (is_array($narration['tracks'] ?? null) ? $narration['tracks'] : [] as $tr) {
            if (is_array($tr) && is_string($tr['hash'] ?? null)) {
                $known[$tr['hash']] = $tr;
            }
        }

        $cursorMs = $introPadMs;
        $tracks = [];
        $allWords = [];
        $phrasesSummary = [];
        $chapters = [];

        foreach ($rawLines as $idx => $line) {
            if (!is_array($line)) {
                continue;
            }
            $text = is_string($line['text'] ?? null) ? trim($line['text']) : '';
            if ($text === '') {
                continue;
            }
            $step = isset($line['step']) && is_int($line['step']) ? $line['step'] : ($idx + 1);
            $gapAfterMs = max(0, min(5000, (int) ($line['gap_after_ms'] ?? 220)));

            $hash = hash('sha256', 'v2_proc|' . $provider->key() . "\0" . $voice . "\0" . $text . "\0" . ($trimPauses ? '1' : '0') . ($levelPhrases ? '1' : '0'));
            $cached = $known[$hash] ?? null;
            if (is_array($cached) && is_string($cached['key'] ?? null) && ($wavBytes = $this->store->read($cached['key'])) !== '') {
                $durMs = (int) ($cached['duration_ms'] ?? 1000);
                $key = $cached['key'];
                $words = is_array($cached['words'] ?? null) ? $cached['words'] : null;
            } else {
                try {
                    $speech = $provider->synthesize($text, $voice);
                } catch (VoiceUnavailable $e) {
                    throw new RuntimeException($e->getMessage());
                }
                $proc = $this->processor->processWav($speech->wav, $trimPauses, $levelPhrases);
                $wavBytes = $proc['wav'];
                $durMs = max(250, $proc['duration_ms'] > 0 ? $proc['duration_ms'] : $speech->durationMs);
                $key = $asset->prefix() . 'voice/' . substr($hash, 0, 32) . '.wav';
                $this->store->put($key, $wavBytes, 'audio/wav');
                $spent += $provider->costMicroUsd($text, $speech) ?? 0;
                $words = null;
            }

            // Compute exact word timings shifted to this line's absolute timeline position!
            $lineWords = [];
            if ($words !== null) {
                $baseStart = (int) ($cached['start_ms'] ?? 0);
                $delta = $cursorMs - $baseStart;
                foreach ($words as $w) {
                    $s0 = max(0, (int) $w['start_ms'] + $delta);
                    $s1 = max($s0 + 40, (int) $w['end_ms'] + $delta);
                    $lineWords[] = [
                        'step' => $step,
                        'word' => (string) $w['word'],
                        'start_ms' => $s0,
                        'end_ms' => $s1,
                        'start' => round($s0 / 1000.0, 4),
                        'end' => round($s1 / 1000.0, 4),
                    ];
                }
            } else {
                foreach ($this->processor->alignWords($wavBytes, $lang, $cursorMs, $text) as $w) {
                    $lineWords[] = ['step' => $step] + $w;
                }
            }

            $allWords = array_merge($allWords, $lineWords);
            $tracks[] = [
                'part' => 'step',
                'step' => $step,
                'start_ms' => $cursorMs,
                'text' => $text,
                'key' => $key,
                'duration_ms' => $durMs,
                'hash' => $hash,
                'words' => $lineWords,
                'chars' => mb_strlen($text),
            ];
            $phrasesSummary[] = [
                'step' => $step,
                'text' => $text,
                'start_ms' => $cursorMs,
                'end_ms' => $cursorMs + $durMs,
                'start' => round($cursorMs / 1000.0, 3),
                'end' => round(($cursorMs + $durMs) / 1000.0, 3),
            ];
            $chapters[] = [
                'step' => $step,
                'start_ms' => $cursorMs,
                'end_ms' => $cursorMs + $durMs + $gapAfterMs,
            ];
            $cursorMs += $durMs + $gapAfterMs;
        }

        $totalMs = max(1000, $cursorMs);
        $narration['provider'] = $provider->key();
        $narration['voice'] = $voice;
        $narration['spent_micro_usd'] = $spent;
        $narration['tracks'] = $tracks;
        $narration['word_timings'] = [
            'total_ms' => $totalMs,
            'total_s' => round($totalMs / 1000.0, 3),
            'phrases' => $phrasesSummary,
            'words' => $allWords,
        ];
        $narration['voiceover_locked'] = true;
        $asset->narrate($narration);
        $asset->update2dPlan($totalMs, $chapters);
        $this->em->flush();

        return [
            'prepared' => true,
            'voice' => $voice,
            'available_voices' => $voiceIds,
            'total_ms' => $totalMs,
            'total_seconds' => round($totalMs / 1000.0, 3),
            'phrases' => $phrasesSummary,
            'word_timings' => $allWords,
            'next' => 'La voix off est générée, nivelée (pauses > 0,28 s raccourcies à 0,20 s, phrases nivelées à 85 %) et chaque mot est aligné au milliseconde près via Whisper. Utilise `word_timings` (également injecté dans `window.__WORD_TIMINGS`) pour caler ton drop musical, tes coupures en doubles-croches et tes légendes mot à mot dans `draft_2d_video` (passe les mêmes scènes et durées alignées).',
        ];
    }
}
