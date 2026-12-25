<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaPlayback;
use Agent\Application\MusicAnalyzer;
use Agent\Application\TrainingRequests;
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
            'description' => "Compose une musique originale pour le film en préparation dans ce fil : l'atelier la reçoit et la mixe sous la voix. "
                . "Sers-t'en quand le créateur veut une musique précise (un style, un instrument, une humeur). Sans elle, make_film compose déjà la musique du film. "
                . 'Appelle-le avant make_film, puis dis dans son brief où la musique doit monter.',
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Titre du film en préparation (si pas encore créé).'],
                'prompt' => ['type' => 'string', 'description' => 'Brief musical précis en anglais : genre, instruments, ambiance, tempo cible (ex. 122 BPM), structure (ex. minimal felt piano intro building into an energetic warm synth drop). Instrumental par défaut.'],
                'duration_mode' => ['type' => 'string', 'enum' => ['clip', 'full'], 'description' => '"clip" (~30 s, rapide, idéal pour films de 15 à 30 s — défaut) ou "full" (piste complète 1 à 3 min pour formations longues).'],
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

        $title = is_string($input['title'] ?? null) && trim($input['title']) !== ''
            ? mb_substr(trim($input['title']), 0, MakeFilmTool::TITLE_MAX)
            : 'Film animé';

        $asset = Studio2dProjects::ensure($this->em, $this->playback, $conversation->getWorkspace(), $user, $conversation, $title, 20000, [['step' => 1, 'start_ms' => 0, 'end_ms' => 20000]])['asset'];
        $this->em->flush();

        $generated = $this->generator->generate($prompt, $mode, $allowVocals);
        $analysis = $this->analyzer->analyzeBytes($generated['bytes'], $generated['ext']);

        $fileName = 'bande-son.' . $generated['ext'];
        $key = $asset->prefix() . 'assets/' . $fileName;
        $this->store->put($key, $generated['bytes'], $generated['mime']);

        $narration = $asset->getNarration() ?? [];
        // With the media of the film: the studio receives it, and the creator hears it in the thread.
        $assets = is_array($narration['assets'] ?? null) ? $narration['assets'] : [];
        $assets[$fileName] = ['key' => $key, 'kind' => 'audio', 'source' => 'generated'] + array_intersect_key($analysis, ['duration_s' => 1, 'bpm' => 1, 'drop_s' => 1]);
        $narration['assets'] = $assets;
        $asset->narrate($narration);
        $this->em->flush();

        return [
            'generated' => [[
                'name' => $fileName,
                'url' => sprintf('/api/workspaces/%s/media/%s/assets/%s', $conversation->getWorkspace()->getId(), $asset->getId(), $fileName),
                'duration' => $analysis['duration_s'],
            ]],
            'bpm' => $analysis['bpm'],
            'drop_s' => $analysis['drop_s'],
            'duration_s' => $analysis['duration_s'],
            'next' => "Le créateur peut l'écouter dans le fil, et l'atelier la recevra avec `make_film`. Son moment fort arrive à {$analysis['drop_s']} s : dis dans le `brief` quelle scène il doit porter.",
        ];
    }
}
