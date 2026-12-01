<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\MediaAssets;
use Agent\Application\TrainingRequests;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * A retouch of the filmed picture in OpenScreen (23/11), on the workstation
 * that filmed it: a text or a callout, an arrow on what to click, a blur that
 * follows the zooms, the zooms themselves, the background and the frame.
 * Nothing changes the timing: the steps and the voice stay where they are.
 * The workstation sends the video again, which gets its voice-over back;
 * a lesson keeps the former video until its creator takes the new one, so
 * it needs no click.
 */
final class RetouchInOpenScreenTool extends TrainingTool
{
    public const MAX_OPS = 30;
    public const MAX_WORDS = 200;
    public const FRAMES = ['none', 'window', 'laptop', 'monitor'];

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaAssets $media,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'retouch_in_openscreen';
    }

    public function definition(): array
    {
        $step = ['type' => 'integer', 'description' => "Le numéro de l'étape filmée."];
        $target = ['type' => 'string', 'description' => "Ce qu'il faut viser, en mots, comme on le voit à l'écran : « le bouton Tableau », « l'adresse e-mail en haut à droite »."];

        return [
            'name' => $this->name(),
            'description' => "Retouche l'image filmée dans OpenScreen, sur le poste qui a filmé ce tuto : un texte ou une bulle, une flèche vers ce qu'il faut cliquer, "
                . "un flou sur une donnée à cacher (il suit les zooms), les zooms d'une étape, le fond et le cadre. Rien ne change le minutage : les étapes et la voix restent calées. "
                . "L'agent du poste voit l'image et place lui-même chaque élément d'après ce que tu vises en mots. Le poste doit être allumé ; un message dira quand la vidéo "
                . "retouchée est prête, avec sa voix off. Une leçon garde l'ancienne vidéo tant que le créateur ne prend pas la nouvelle. Pour le titre, les sous-titres "
                . 'ou la voix, utilise edit_video.',
            'input_schema' => $this->schema([
                'ops' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_OPS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['text', 'arrow', 'blur', 'zoom', 'look', 'clear'], 'description' => 'clear retire les textes, flèches et flous des retouches précédentes.'],
                            'step' => $step + ['description' => "L'étape. Pour un flou, sans étape : toute la vidéo."],
                            'text' => ['type' => 'string', 'description' => 'Pour text : les mots affichés, courts.'],
                            'place' => ['type' => 'string', 'enum' => ['top', 'bottom', 'near'], 'description' => 'Pour text : en haut, en bas, ou près de target.'],
                            'target' => $target,
                            'color' => ['type' => 'string', 'description' => 'Pour arrow : #rrggbb.'],
                            'style' => ['type' => 'string', 'enum' => ['blur', 'mosaic'], 'description' => 'Pour blur.'],
                            'depth' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 6, 'description' => 'Pour zoom : 0 retire les zooms de l’étape, 1 à 6 du plus léger au plus fort.'],
                            'background' => ['type' => 'string', 'description' => 'Pour look : une couleur CSS ou un dégradé.'],
                            'padding' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'radius' => ['type' => 'number', 'minimum' => 0, 'maximum' => 64],
                            'shadow' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                            'frame' => ['type' => 'string', 'enum' => self::FRAMES],
                        ],
                        'required' => ['kind'],
                    ],
                ],
            ], ['ops']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $request = $this->request($conversation);
        $asset = $this->media->latestReady($request);
        if ($asset === null) {
            throw new RuntimeException("Il n'y a pas encore de vidéo filmée prête pour cette demande.");
        }
        if (in_array($request->getStatus(), [TrainingRequestStatus::RETOUCH_QUEUED, TrainingRequestStatus::RETOUCHING], true)) {
            throw new RuntimeException('Une retouche est déjà en cours sur le poste : attends le message qui dira que la vidéo retouchée est prête.');
        }
        $steps = array_column($asset->getNarration()['filmed'] ?? $asset->getChapters(), 'step');
        $ops = is_array($input['ops'] ?? null) ? array_values($input['ops']) : [];
        if ($ops === [] || count($ops) > self::MAX_OPS) {
            throw new RuntimeException('Donne de 1 à ' . self::MAX_OPS . ' retouches.');
        }
        $read = array_map(fn(mixed $op): array => $this->read($op, $steps), $ops);
        if (!$request->retouch()) {
            throw new RuntimeException("Ce tuto n'est pas filmé : il n'y a rien à retoucher dans OpenScreen.");
        }
        $asset->narrate(['openscreen' => ['ops' => $read]] + ($asset->getNarration() ?? []));
        $this->em->flush();

        return [
            'queued' => count($read),
            'next' => 'Le poste qui a filmé ce tuto va faire ces retouches dans OpenScreen, puis renvoyer la vidéo, qui retrouvera sa voix off. '
                . "Un message dira dans ce fil quand elle sera prête. Si ce poste est éteint, la retouche attend qu'il se rallume.",
        ];
    }

    /**
     * One retouch, checked; only its own fields are kept.
     *
     * @param list<int> $steps
     * @return array<string,mixed>
     */
    private function read(mixed $op, array $steps): array
    {
        if (!is_array($op)) {
            throw new RuntimeException('Chaque retouche est un objet avec son kind.');
        }
        $kind = $op['kind'] ?? null;
        $step = function (bool $optional = false) use ($op, $steps): ?int {
            $n = $op['step'] ?? null;
            if ($n === null && $optional) {
                return null;
            }
            if (!is_int($n) || !in_array($n, $steps, true)) {
                throw new RuntimeException("La vidéo n'a pas d'étape " . (is_scalar($n) ? (string) $n : '?') . ' : ses étapes sont ' . implode(', ', $steps) . '.');
            }

            return $n;
        };
        $words = static function (string $key) use ($op): string {
            $text = is_string($op[$key] ?? null) ? trim($op[$key]) : '';
            if ($text === '' || mb_strlen($text) > self::MAX_WORDS) {
                throw new RuntimeException("{$key} est un texte de 1 à " . self::MAX_WORDS . ' caractères.');
            }

            return $text;
        };
        $number = static function (string $key, float $max) use ($op): ?float {
            if (!array_key_exists($key, $op)) {
                return null;
            }
            $v = $op[$key];
            if (!is_int($v) && !is_float($v) || $v < 0 || $v > $max) {
                throw new RuntimeException("{$key} va de 0 à {$max}.");
            }

            return (float) $v;
        };
        $blurStyle = ($op['style'] ?? 'blur') === 'mosaic' ? 'mosaic' : 'blur';

        return match ($kind) {
            'text' => (static function () use ($op, $step, $words): array {
                $place = $op['place'] ?? 'bottom';
                if (!in_array($place, ['top', 'bottom', 'near'], true)) {
                    throw new RuntimeException('place vaut top, bottom ou near.');
                }

                return ['kind' => 'text', 'step' => $step(), 'text' => $words('text'), 'place' => $place] + ($place === 'near' ? ['target' => $words('target')] : []);
            })(),
            'arrow' => ['kind' => 'arrow', 'step' => $step(), 'target' => $words('target')] + (isset($op['color']) ? ['color' => self::color($op['color'])] : []),
            'blur' => ['kind' => 'blur', 'step' => $step(true), 'target' => $words('target'), 'style' => $blurStyle],
            'zoom' => is_int($op['depth'] ?? null) && $op['depth'] >= 0 && $op['depth'] <= 6
                ? ['kind' => 'zoom', 'step' => $step(), 'depth' => $op['depth']]
                : throw new RuntimeException('depth va de 0 (aucun zoom) à 6.'),
            'look' => (static function () use ($op, $number): array {
                $look = array_filter([
                    'background' => is_string($op['background'] ?? null) && trim($op['background']) !== '' ? mb_substr(trim($op['background']), 0, 300) : null,
                    'padding' => $number('padding', 100),
                    'radius' => $number('radius', 64),
                    'shadow' => $number('shadow', 1),
                    'frame' => isset($op['frame']) ? (in_array($op['frame'], self::FRAMES, true) ? $op['frame'] : throw new RuntimeException('frame vaut ' . implode(', ', self::FRAMES) . '.')) : null,
                ], static fn(mixed $v): bool => $v !== null);
                if ($look === []) {
                    throw new RuntimeException('Un look change au moins le fond, la marge, les coins, l’ombre ou le cadre.');
                }

                return ['kind' => 'look'] + $look;
            })(),
            'clear' => ['kind' => 'clear'],
            default => throw new RuntimeException('kind vaut text, arrow, blur, zoom, look ou clear.'),
        };
    }

    private static function color(mixed $color): string
    {
        $color = is_string($color) ? strtolower(trim($color)) : '';

        return preg_match('/\A#[0-9a-f]{6}\z/', $color) === 1 ? $color : throw new RuntimeException('La couleur s’écrit #rrggbb.');
    }
}
