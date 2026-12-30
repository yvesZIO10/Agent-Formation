<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\FilmJobs;
use Agent\Application\FilmStyles;
use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\MediaAssetEntity;
use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Asks the film studio (film-studio/) for a film, in two times like a filmed tutorial: the studio writes the scenario
 * (minutes), the creator reads it in the canvas and validates it by its button, then the studio makes the film alone
 * (one to several hours: 38 minutes measured for 15 seconds in 2D, more than 5 hours for 2 min 30 in 3D).
 *
 * Asking for a scenario costs little and runs at once. Making the film costs real money and waits for a click: the
 * button of the canvas for a new film (FilmDecisionRequestHandler), the card of this tool for a retouch (ConfirmedWhen).
 */
final class MakeFilmTool extends TrainingTool implements ConfirmedWhen
{
    public const TITLE_MAX = 80;
    public const BRIEF_MAX = 6000;
    public const FORMATS = ['16:9' => '1920×1080', '9:16' => '1080×1920', '1:1' => '1080×1080', '4:5' => '1080×1350'];

    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private MediaPlayback $playback,
        private FilmJobs $films,
        private FilmStyles $styles,
        private EntityManagerInterface $em,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'make_film';
    }

    /** A retouch makes a film again, at once: on a click. A scenario is only written, and waits for its own click. */
    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        return ($input['retouch'] ?? false) === true;
    }

    public function definition(): array
    {
        $styles = implode(' ; ', array_map(static fn(array $s): string => "{$s['slug']} = {$s['name']}", $this->styles->all()));

        return [
            'name' => $this->name(),
            'description' => "Demande un film à l'atelier : il écrit le scénario, dessine le film dans le style choisi, enregistre la voix, compose la musique et livre le film fini avec ses sous-titres. C'est l'outil de toute vidéo qui ne filme pas un logiciel : film, capsule, explication animée, vidéo de marque, annonce.\n"
                . "Avant un nouveau film, il te faut la durée, le public, le message et le ton ; demande en une seule carte (ask_questions) ce qui manque. L'atelier, lui, ne pose pas de question : mets dans `brief` tout ce qu'il doit savoir.\n"
                . "Il travaille en deux temps. 1) Cet appel demande le scénario : il est écrit en quelques minutes, plus s'il y a de l'attente, et s'affiche dans le canevas avec des images du style. 2) Le créateur le relit et lance lui-même la fabrication par le bouton du canevas. Elle dure de quelques minutes à plusieurs heures (les styles 3D sont les plus longs : préviens-le), sans heure à promettre.\n"
                . "Corriger ce scénario : `revise_plan: true`, et dans `brief` seulement ce qui change. Corriger un film fini : `retouch: true`, et seulement ce qui change ; l'atelier reprend le même film après le clic du créateur sur la carte.\n"
                . "Montrer le vrai produit, des photos, des plans ou une musique précise : réunis-les d'abord dans ce fil avec capture_product_visual, import_media_to_project, use_knowledge_asset, fetch_stock_media, generate_scene_images, generate_scene_videos ou generate_music. L'atelier les reçoit tous et les emploie tels quels ; dis dans `brief` où chacun sert.\n"
                . "Plusieurs films à la fois : une conversation n'en porte qu'un, open_conversation en ouvre une pour chacun des autres.\n"
                . "Faire un film « comme cette vidéo » : importe d'abord la vidéo jointe avec import_media_to_project et `as_reference: true`, puis dis dans `brief` ce qu'il faut en reprendre. L'atelier s'en inspire sans la montrer.\n"
                . "Créer un style propre à l'entreprise : donne son nom dans `new_style_name` et décris-le dans `brief` ; `style` est alors le style dont on part, ou vide pour une page blanche. L'atelier montre le style, à valider comme un scénario, puis un court film de démonstration, et le créateur le garde par le bouton du canevas.\n"
                . "Si le créateur n'a pas choisi de style, propose-lui-en deux ou trois qui servent le sujet, ou laisse l'atelier choisir. Ceux de l'entreprise sont dans le contexte du fil ; ceux de la bibliothèque (`style`) : "
                . "{$styles}.",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Le titre du film, ' . self::TITLE_MAX . ' caractères au plus.'],
                'brief' => ['type' => 'string', 'description' => "Le brief complet, en phrases : le sujet, le public, le message, la durée voulue, la langue de la voix et des sous-titres, "
                    . "le ton de la voix, ce qu'il faut montrer et éviter. Pour `revise_plan` ou `retouch` : seulement ce qui doit changer. " . self::BRIEF_MAX . ' caractères au plus.'],
                'style' => ['type' => 'string', 'description' => "Le style choisi avec le créateur, par son identifiant : un style de la bibliothèque, ou un style gardé par l'entreprise. Sans lui, l'atelier choisit le style qui sert le mieux le sujet."],
                'new_style_name' => ['type' => 'string', 'description' => "Pour créer un style propre à l'entreprise : le nom qu'elle lui donne, 60 caractères au plus."],
                'aspect_ratio' => ['type' => 'string', 'enum' => array_keys(self::FORMATS), 'description' => 'Le format : 16:9 par défaut.'],
                'duration_sec' => ['type' => 'integer', 'description' => "La durée voulue, en secondes : le prix annoncé au créateur en dépend. Avec `revise_plan`, seulement si elle change."],
                'quality' => ['type' => 'string', 'enum' => ['standard', 'advanced'], 'description' => "La qualité : `standard` (« Standard », la moins chère) ou `advanced` (« Avancé », des images plus travaillées, plus chère). Sans elle, celle que le créateur a choisie dans la zone de saisie : ne la donne que si ses mots en demandent une autre. Elle vaut pour tout le film : pour en changer, le créateur annule le film et tu en demandes un nouveau."],
                'brand_colors' => ['type' => 'boolean', 'description' => "Faux seulement si le créateur demande d'autres couleurs que celles de son entreprise. Vrai par défaut : l'atelier reçoit la palette du Brand Kit."],
                'revise_plan' => ['type' => 'boolean', 'description' => 'Vrai pour corriger le scénario qui attend la validation du créateur.'],
                'retouch' => ['type' => 'boolean', 'description' => 'Vrai pour corriger le dernier film fini de ce fil au lieu d\'en faire un nouveau.'],
            ], ['title', 'brief']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $brief = is_string($input['brief'] ?? null) ? trim($input['brief']) : '';
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX || $brief === '' || mb_strlen($brief) > self::BRIEF_MAX) {
            throw new RuntimeException('Un film a un titre de 1 à ' . self::TITLE_MAX . ' caractères et un brief de 1 à ' . self::BRIEF_MAX . ' caractères.');
        }
        $seconds = is_int($input['duration_sec'] ?? null) ? max(5, min(600, $input['duration_sec'])) : null;
        $previous = $conversation->getTrainingRequest() === null ? null : $this->playback->ofRequest($conversation->getTrainingRequest());

        if (($input['revise_plan'] ?? false) === true) {
            if ($previous === null || $previous->getStatus() !== MediaAssetEntity::UPLOADING || FilmJobs::stage($previous) !== FilmJobs::REVIEW) {
                throw new ToolRefusal("Ce fil n'a pas de scénario de film en attente de validation.", "Si l'atelier l'écrit encore, attends son message. Pour un nouveau film, rappelle make_film sans `revise_plan`.");
            }
            $this->films->revise($previous, $brief, $seconds);

            return [
                'planning' => true,
                'next' => "L'atelier corrige le scénario : il reviendra dans le canevas, et un message le dira dans ce fil. Dis-le au créateur en une phrase.",
            ];
        }

        $style = is_string($input['style'] ?? null) && $input['style'] !== '' ? $input['style'] : null;
        $ofCompany = array_column($this->styles->ofCompany($conversation->getWorkspace()), null, 'slug');
        if ($style !== null && $this->styles->find($style) === null && !isset($ofCompany[$style])) {
            throw new ToolRefusal("Le style « {$style} » n'existe pas.", 'Choisis un identifiant de la liste de la description, ou laisse `style` vide.');
        }
        if ($this->films->active($conversation->getWorkspace()) >= FilmJobs::MAX_ACTIVE) {
            throw new RuntimeException('Cette entreprise a déjà ' . FilmJobs::MAX_ACTIVE . ' films demandés et pas encore finis : il faut en attendre un, ou en annuler un dans son canevas.');
        }
        // A new film starts by its scenario, which the creator validates before anything is made.
        $film = ['stage' => FilmJobs::PLAN, 'mode' => 'first', 'brief' => $brief, 'style' => $style, 'format' => self::FORMATS[$input['aspect_ratio'] ?? ''] ?? self::FORMATS['16:9'],
            'quality' => in_array($input['quality'] ?? null, ['standard', 'advanced'], true) ? $input['quality'] : $conversation->getFilmQuality(),
            'seconds' => $seconds ?? $conversation->getTargetDurationS()];
        if (($input['brand_colors'] ?? true) === false) {
            // No palette of the company: FilmJobs gives it only to a film that has none.
            $film['palette'] = [];
        }
        $newStyle = is_string($input['new_style_name'] ?? null) ? trim($input['new_style_name']) : '';
        if ($newStyle !== '') {
            if (mb_strlen($newStyle) > 60 || isset($ofCompany[$style ?? ''])) {
                throw new ToolRefusal("Un style d'entreprise a un nom de 60 caractères au plus, et part d'un style de la bibliothèque ou d'une page blanche.", 'Corrige `new_style_name` ou `style`.');
            }
            $film['new_style'] = $newStyle;
        }

        $retouch = ($input['retouch'] ?? false) === true;
        if ($retouch) {
            $made = $previous?->getNarration()['film'] ?? null;
            if ($previous?->getStatus() !== MediaAssetEntity::READY || !is_array($made) || !is_string($made['session'] ?? null)) {
                throw new ToolRefusal("Ce fil n'a pas de film fini à retoucher.", 'Demande un nouveau film, sans `retouch`.');
            }
            // The same project and the same conversation of the studio: only what the brief says changes, and the film is made again.
            $film = ['stage' => FilmJobs::MAKE, 'mode' => 'retouch', 'brief' => $brief, 'style' => $made['style'] ?? null, 'format' => $made['format'] ?? null, 'job' => $made['job'], 'session' => $made['session'], 'palette' => $made['palette'] ?? null, 'quality' => $made['quality'] ?? null];
        }

        if (!$retouch) {
            self::oneAtATime($this->playback, $conversation);
        }
        $resolved = Studio2dProjects::ensure($this->em, $this->playback, $conversation->getWorkspace(), $user, $conversation, $title, 0, [], updateTitleIfExisting: true);
        $asset = $resolved['asset'];
        // The media gathered in this thread (captures of the product, photos, clips) go with the film: a hybrid film.
        $gathered = is_array($asset->getNarration()['assets'] ?? null) ? $asset->getNarration()['assets'] : [];
        // A film is a video of its own: the one before stays as it is until the new one is ready.
        if ($asset->getStatus() !== MediaAssetEntity::UPLOADING || $asset->getNarration() !== null && array_diff_key($asset->getNarration(), ['linked_filmed' => 1, 'assets' => 1]) !== []) {
            $asset = MediaAssetEntity::for2d($resolved['request'], 0, []);
            $this->em->persist($asset);
        }
        $asset->narrate(['film' => $film] + array_filter(['linked_filmed' => $resolved['linked_filmed'], 'assets' => $gathered]));
        $this->em->flush();

        return $retouch ? [
            'making' => true,
            'next' => "La retouche est commandée à l'atelier : elle dure de quelques minutes à plusieurs heures. Dis-le au créateur en une phrase, sans promettre d'heure ; un message dira dans ce fil quand le film sera prêt.",
        ] : [
            'planning' => true,
            'next' => "L'atelier écrit le scénario du film : quelques minutes, plus s'il a d'autres films avant. Il s'affichera dans le canevas, et un message le dira dans ce fil. "
                . "Dis au créateur, en une ou deux phrases, qu'il pourra le relire, le faire corriger ici, puis lancer la fabrication par le bouton du canevas. Rien n'est fabriqué avant son clic. N'appelle aucun autre outil vidéo pour ce film.",
        ];
    }
}
