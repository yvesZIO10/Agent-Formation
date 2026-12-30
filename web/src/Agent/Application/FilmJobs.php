<?php

declare(strict_types=1);

namespace Agent\Application;

use Ai\Application\ModuleModels;
use Billing\Application\Services\CreditMeter;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Agent\Infrastructure\SceneVisualGenerator;
use Conversation\Application\ConversationNotes;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The work of the film studio (film-studio/), one film at a time: take the oldest film asked, give it the brief
 * and a link to write its MP4, then record what it sent. The media worker prepares the MP4 afterwards, like any video.
 * A film waits as `uploading` with `narration.film`; what the studio says back is kept there too.
 *
 * A film is made in two times, like a filmed tutorial: the studio writes its scenario (`plan`), the creator reads
 * it and validates it or asks for changes (`review`), then the studio makes the film (`make`). A retouch of a
 * finished film goes straight to `make`. Films wait in a queue; the scenarios, short, go first.
 */
class FilmJobs
{
    /** A try costs about an hour and real money: two at most. A try silent for three hours counts as failed. */
    public const MAX_ATTEMPTS = 2;
    public const STALE_MINUTES = 180;
    public const LINK_SECONDS = 4 * 3600;
    public const MAX_SUBTITLES_BYTES = 200_000;
    public const MAX_DURATION_MS = 20 * 60_000;
    /** The film as a file to download, beside its HLS: what Export, the SCORM package and a reuse in another film read. */
    public const DOWNLOAD = 'film.mp4';
    /** The drawings a film may ask the image generator of the platform, retries included. */
    public const MAX_IMAGES = 60;
    public const MAX_IMAGE_BYTES = 8 * 1024 * 1024;
    public const PLAN = 'plan';
    public const REVIEW = 'review';
    public const MAKE = 'make';
    /** Films of one company asked and not finished, at most: each one costs. */
    public const MAX_ACTIVE = 3;
    public const CANCELLED = 'Annulé par son créateur.';
    public const MAX_PLAN_BYTES = 40_000;
    /** The captures, photos and clips of its creator a film may be given (a hybrid film). */
    public const MAX_MEDIA = 60;
    public const PLAN_IMAGES = 3;
    /** What the studio says it is doing, in the order it does it. */
    public const STEPS = ['plan', 'voix', 'dessin', 'controle', 'rendu', 'son', 'verification', 'livraison'];
    /** What the studio may take: a scenario to write, or a film to make. */
    public const WAITING = "status = ? AND JSON_UNQUOTE(JSON_EXTRACT(narration, '$.film.stage')) IN ('plan', 'make')";

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private MediaAssets $media,
        private ConversationNotes $notes,
        private CompanyLogos $logos,
        private FilmStyles $styles,
        private SceneVisualGenerator $images,
        private CreditMeter $meter,
        private WorkspaceScope $scope,
        private ModuleModels $modules,
    ) {
        $this->store = $store->forFilmStudio();
    }

    /** The films of this company asked and not finished: in the queue, being made, or waiting for their creator. */
    public function active(WorkspaceEntity $workspace): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM media_asset WHERE workspace_id = ? AND status = ? AND JSON_EXTRACT(narration, '$.film') IS NOT NULL",
            [$workspace->getId()->getValue()->getBytes(), MediaAssetEntity::UPLOADING],
        );
    }

    /** The films of every company no studio has taken yet, for Statut: with no studio, they wait for ever. */
    public function waiting(): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM media_asset WHERE ' . self::WAITING . ' AND attempts = 0',
            [MediaAssetEntity::UPLOADING],
        );
    }

    /** The films a studio could take right now: as many studios are lit. */
    public function ready(): int
    {
        $this->retire();
        [$from, $params, $types] = self::takeable();

        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) {$from}", $params, $types);
    }

    public static function stage(MediaAssetEntity $asset): ?string
    {
        $stage = $asset->getNarration()['film']['stage'] ?? null;

        return in_array($stage, [self::PLAN, self::REVIEW, self::MAKE], true) ? $stage : null;
    }

    /**
     * The next film to make, taken: a try is counted at once, so two studios never make the same one.
     *
     * @return array<string,mixed>|null
     */
    public function next(): ?array
    {
        $this->retire();
        while (($id = $this->take()) !== null) {
            $asset = $this->em->find(MediaAssetEntity::class, new Id(Uuid::fromBytes($id)->toString()));
            if (!$asset instanceof MediaAssetEntity) {
                continue;
            }
            $this->em->refresh($asset);
            $narration = $asset->getNarration();
            $film = $narration['film'];
            $stage = (string) $film['stage'];
            // Freeze the swatches agreed at the scenario stage through validation and retouches.
            $film['palette'] ??= FilmColorExports::palette($asset->getWorkspace());
            // When the studio started, for the time the creator sees pass; what a try before said is gone, not the time.
            $narration['film'] = ['started_at' => is_int($film['started_at'] ?? null) ? $film['started_at'] : time(), 'progress' => null] + $film;
            $asset->narrate($narration);
            $this->em->flush();
            $version = (int) ($film['plan']['version'] ?? 0) + 1;
            // A film asked before there was a choice was made in « Avancé ».
            $module = $this->modules->of(($film['quality'] ?? null) === 'standard' ? ModuleModels::FILM_STANDARD : ModuleModels::FILM_ADVANCED);
            $pictures = [];
            for ($n = 1; $stage === self::PLAN && $n <= self::PLAN_IMAGES; $n++) {
                $pictures["plan{$version}_{$n}.png"] = $this->store->putUrl($asset->prefix() . "hls/plan{$version}_{$n}.png", self::LINK_SECONDS, public: true);
            }

            return [
                'id' => (string) $asset->getId(),
                'attempt' => $asset->getAttempts(),
                // `plan`: write the scenario and stop. `make`: make the film.
                'stage' => $stage,
                // first (a new film), revise (the scenario, as the creator asks), produce (the validated scenario), retouch (a finished film).
                'mode' => (string) ($film['mode'] ?? 'first'),
                'plan_upload_urls' => (object) $pictures,
                // A style of its own the company is making: the studio follows the library's guide for it.
                'new_style' => is_string($film['new_style'] ?? null) ? $film['new_style'] : null,
                // What its creator gathered for this film (real captures of the product, photos, clips): to be shown as they are.
                'media' => $this->mediaOf($asset),
                // The styles this company deleted: the studio removes their files. Nothing else is ever removed there.
                'deleted_styles' => array_map('strval', array_keys(array_filter($asset->getWorkspace()->getFilmStyles(), static fn(array $s): bool => ($s['deleted'] ?? false) === true))),
                'quality' => is_string($film['quality'] ?? null) ? $film['quality'] : null,
                // Set in the back office for the quality of this film, with its prices: the studio may not know them yet.
                'model' => $module['model'],
                'effort' => $module['effort'],
                'prices' => $module['model'] === null ? null : $this->modules->prices($module['model']),
                // Where the studio keeps the project and the company its own styles: a retouch reopens the same project.
                'job' => (string) ($film['job'] ?? $asset->getId()),
                'workspace' => (string) $asset->getWorkspace()->getId(),
                'resume' => is_string($film['session'] ?? null) ? $film['session'] : null,
                'brief' => $this->brief($asset),
                'logo_url' => $this->logos->workerUrl($asset->getWorkspace(), self::LINK_SECONDS, inside: false),
                'probe_url' => $this->store->putUrl($asset->prefix() . 'studio-probe', 300, public: true),
                'upload_url' => $this->store->putUrl($asset->sourceKey(), self::LINK_SECONDS, public: true),
                'download_upload_url' => $this->store->putUrl($asset->prefix() . 'hls/' . self::DOWNLOAD, self::LINK_SECONDS, public: true),
            ];
        }

        return null;
    }

    /**
     * Takes the id of the next film, one studio at a time. The scenarios first, then a film cut short, then the company
     * least served over the last day, then the oldest. Never a film whose project another studio has open: two retouches of one film.
     */
    private function take(): ?string
    {
        $db = $this->em->getConnection();
        if ((int) $db->fetchOne("SELECT GET_LOCK('film_next', 5)") !== 1) {
            return null;
        }
        try {
            [$from, $params, $types] = self::takeable();
            $id = $db->fetchOne(
                "SELECT m.id {$from}
                 ORDER BY JSON_UNQUOTE(JSON_EXTRACT(m.narration, '$.film.stage')) = 'plan' DESC, m.updated_at < '2001-01-01' DESC,
                   (SELECT COUNT(*) FROM media_asset s WHERE s.workspace_id = m.workspace_id AND s.attempts > 0 AND s.updated_at >= :day
                       AND JSON_EXTRACT(s.narration, '$.film') IS NOT NULL),
                   m.updated_at
                 LIMIT 1",
                $params + ['day' => (new DateTimeImmutable())->modify('-1 day')->format('Y-m-d H:i:s')],
                $types,
            );
            if ($id === false) {
                return null;
            }
            $db->executeStatement('UPDATE media_asset SET attempts = attempts + 1, updated_at = ? WHERE id = ?', [(new DateTimeImmutable())->format('Y-m-d H:i:s'), $id]);

            return (string) $id;
        } finally {
            $db->fetchOne("SELECT RELEASE_LOCK('film_next')");
        }
    }

    /**
     * The films waiting for a studio, but one whose project another studio has open.
     *
     * @return array{string,array<string,mixed>,array<string,ArrayParameterType>}
     */
    private static function takeable(): array
    {
        $project = static fn(string $m): string => "COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT({$m}.narration, '$.film.job')), 'null'), BIN_TO_UUID({$m}.id))";
        $stage = static fn(string $m): string => "JSON_UNQUOTE(JSON_EXTRACT({$m}.narration, '$.film.stage'))";

        return [
            "FROM media_asset m
             WHERE m.status = :uploading AND {$stage('m')} IN (:stages) AND m.attempts < :max AND (m.attempts = 0 OR m.updated_at < :stale)
               AND NOT EXISTS (SELECT 1 FROM media_asset o WHERE o.workspace_id = m.workspace_id AND o.id <> m.id AND o.status = :uploading
                   AND o.attempts > 0 AND o.updated_at >= :stale AND {$stage('o')} IN ('plan', 'make') AND {$project('o')} = {$project('m')})",
            [
                'uploading' => MediaAssetEntity::UPLOADING,
                'stages' => [self::PLAN, self::MAKE],
                'max' => self::MAX_ATTEMPTS,
                'stale' => (new DateTimeImmutable())->modify('-' . self::STALE_MINUTES . ' minutes')->format('Y-m-d H:i:s'),
            ],
            ['stages' => ArrayParameterType::STRING],
        ];
    }

    /**
     * The media gathered in the thread for this film (`narration.assets`, written by the capture, stock, image, clip,
     * music and import tools), as links the studio downloads.
     *
     * A reference video comes with its sheet: the studio imitates it, never shows it.
     *
     * @return list<array{name:string,kind:string,url:string,reference?:bool,sheet_url?:string}>
     */
    private function mediaOf(MediaAssetEntity $asset): array
    {
        $media = [];
        foreach (is_array($asset->getNarration()['assets'] ?? null) ? $asset->getNarration()['assets'] : [] as $name => $meta) {
            if (is_string($name) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,80}\z/', $name) === 1 && is_array($meta) && is_string($meta['key'] ?? null)) {
                $media[] = [
                    'name' => $name,
                    'kind' => in_array($meta['kind'] ?? null, ['video', 'audio'], true) ? $meta['kind'] : 'image',
                    'url' => $this->store->getUrl($meta['key'], self::LINK_SECONDS),
                ] + (($meta['reference'] ?? false) === true ? array_filter([
                    'reference' => true,
                    'sheet_url' => is_string($meta['sheet_key'] ?? null) ? $this->store->getUrl($meta['sheet_key'], self::LINK_SECONDS) : null,
                ]) : []);
            }
        }

        return array_slice($media, 0, self::MAX_MEDIA);
    }

    /** What the studio reads: the words of the creator, then what the platform knows (style, format, brand). */
    private function brief(MediaAssetEntity $asset): string
    {
        $film = $asset->getNarration()['film'];
        // The studio already has the brief in its session: it reads only what changes, or nothing at all.
        // The scenario its creator rewrote by hand is the one that counts: the studio has an older one in its session.
        $written = ($film['plan']['edited'] ?? false) === true ? trim((string) ($film['plan']['text'] ?? '')) : '';
        if (($film['mode'] ?? null) === 'revise') {
            return trim((string) ($film['changes'] ?? ''))
                . ($written === '' ? '' : "\n\nLe créateur a aussi corrigé le scénario à la main. Pars de son texte, que voici, et non de ton TREATMENT.md :\n\n" . $written);
        }
        if (($film['mode'] ?? null) === 'produce') {
            return $written;
        }
        if (($film['mode'] ?? null) === 'retouch') {
            return trim((string) $film['brief']);
        }
        $lines = [];
        $style = $this->styles->find((string) ($film['style'] ?? ''));
        $own = $asset->getWorkspace()->getFilmStyles()[(string) ($film['style'] ?? '')] ?? null;
        if (is_string($film['new_style'] ?? null)) {
            $lines[] = "- Ce travail crée un style propre à l'entreprise, nommé « {$film['new_style']} » : "
                . ($style !== null ? "pars du style {$style['name_en']} (dossier `{$style['slug']}`) et change-le comme le brief le dit." : "pars d'une page blanche, et choisis toi-même la base technique la plus proche.");
        } elseif ($style !== null) {
            $lines[] = "- Style : {$style['name_en']} (dossier `{$style['slug']}`).";
        } elseif (is_array($own) && ($own['kept'] ?? false) === true) {
            $lines[] = "- Style : le style de l'entreprise « {$own['name']} » (dossier `~/lemo-my-styles/{$film['style']}/`).";
        }
        $all = $this->mediaOf($asset);
        $references = array_values(array_filter($all, static fn(array $m): bool => ($m['reference'] ?? false) === true));
        $sounds = array_values(array_filter($all, static fn(array $m): bool => $m['kind'] === 'audio'));
        $media = array_values(array_filter($all, static fn(array $m): bool => ($m['reference'] ?? false) !== true && $m['kind'] !== 'audio'));
        if ($media !== []) {
            $lines[] = '- Médias fournis par le créateur, dans `medias/` : ' . implode(', ', array_map(static fn(array $m): string => "`{$m['name']}`", $media))
                . ". Ce sont de vraies captures de son produit, des photos ou des plans : montre-les tels qu'ils sont (cadrés, zoomés, annotés, animés), sans les redessiner.";
        }
        if ($sounds !== []) {
            $lines[] = '- Sons fournis par le créateur, dans `medias/` : ' . implode(', ', array_map(static fn(array $m): string => "`{$m['name']}`", $sounds))
                . ". Sauf si le brief leur donne un autre rôle, c'est la musique du film : mixe-la sous la voix au lieu d'en composer une.";
        }
        if ($references !== []) {
            $lines[] = '- Vidéos de référence, dans `medias/` : ' . implode(', ', array_map(
                static fn(array $m): string => "`{$m['name']}`" . (isset($m['sheet_url']) ? " (sa fiche : `{$m['name']}.reference.md`)" : ''),
                $references,
            )) . ". Le créateur veut que le film s'en inspire : lis chaque fiche en entier (plans, textes, son, palette, typographie, rythme) et regarde la vidéo"
                . " (images extraites avec ffmpeg) avant d'écrire le scénario. Reprends-en le style, le rythme, le cadrage, les transitions et l'habillage sonore"
                . " comme le brief le demande ; ne montre jamais ces vidéos dans le film et n'en copie ni le texte, ni la marque, ni le logo.";
        }
        if (is_string($film['format'] ?? null)) {
            $lines[] = "- Format : {$film['format']}.";
        }
        $accent = $asset->getWorkspace()->getAppearance()['accent'] ?? null;
        if (!empty($film['palette'])) {
            $lines[] = '- Charte du film en sRGB, valeurs exactes par rôle : ' . json_encode($film['palette'], JSON_THROW_ON_ERROR) . '.'
                . ' Utilise ces couleurs dès les images du scénario puis dans le film. Pour les graphismes, applique background au fond,'
                . ' primary aux formes principales, secondary aux traits ou titres, text au texte si défini et accent aux repères importants.'
                . ' Conserve des aplats francs, sans filtre ni teinte par-dessus. Ne crée ni nuancier ni barre de contrôle.'
                . ' Si le brief veut toutes les couleurs en continu, conserve un élément utile et visible de chaque rôle sur chaque image,'
                . ' y compris la première et la dernière. Anime à partir de cette composition, sans fondu initial ni final.'
                . ' Dans ce cas, vérifie sur le vrai rendu à 0 %, 10 %, 50 %, 90 % et sur la dernière image que chaque aplat reste présent.'
                . ' Garde les messages essentiels à distance du bas de l’écran pour les sous-titres et les contrôles du lecteur.'
                . ' Respecte une palette différente explicitement demandée par le créateur et préserve ses médias.';
        } elseif (!is_array($film['palette'] ?? null) && is_string($accent) && preg_match('/\A#[0-9a-f]{6}\z/i', $accent) === 1) {
            $lines[] = "- Couleur de la marque : {$accent}, à employer si le style le permet.";
        }
        if ($asset->getWorkspace()->getLogoKey() !== null) {
            $lines[] = "- Le logo de l'entreprise est fourni : `logo.png`, dans le dossier de travail. Ne le montre que si le brief parle de la marque.";
        }

        return trim((string) $film['brief']) . ($lines === [] ? '' : "\n\n" . implode("\n", $lines));
    }

    /** The film of a job the studio holds: asked, taken, not sent yet. */
    public function find(string $id): ?MediaAssetEntity
    {
        $asset = preg_match('/\A[0-9a-f-]{36}\z/i', $id) === 1 ? $this->em->find(MediaAssetEntity::class, new Id($id)) : null;

        return $asset instanceof MediaAssetEntity && $asset->isFilm() && $asset->getStatus() === MediaAssetEntity::UPLOADING
            && in_array(self::stage($asset), [self::PLAN, self::MAKE], true) && $asset->getAttempts() > 0 ? $asset : null;
    }

    /**
     * The studio wrote the scenario: it waits for its creator, who validates it or asks for changes.
     *
     * @param array<string,mixed> $made untrusted
     */
    public function planned(MediaAssetEntity $asset, array $made): void
    {
        $text = is_string($made['treatment'] ?? null) ? trim($made['treatment']) : '';
        $db = $this->em->getConnection();
        $lock = 'film_settle:' . (string) $asset->getId();
        $gotLock = (int) $db->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) === 1;
        try {
            $this->em->refresh($asset);
            if (self::stage($asset) !== self::PLAN || $text === '' || strlen($text) > self::MAX_PLAN_BYTES) {
                throw new InvalidArgumentException('A scenario is a text, for a film whose scenario is being written.');
            }
            $narration = $asset->getNarration() ?? [];
            $version = (int) ($narration['film']['plan']['version'] ?? 0) + 1;
            $pictures = [];
            foreach (is_array($made['images'] ?? null) ? $made['images'] : [] as $name) {
                if (
                    is_string($name) && preg_match('/\Aplan' . $version . '_[1-' . self::PLAN_IMAGES . ']\.png\z/', $name) === 1
                    && $this->store->size($asset->prefix() . 'hls/' . $name) !== null
                ) {
                    $pictures[] = $name;
                }
            }
            $said = is_array($made['bilan'] ?? null) ? $made['bilan'] : [];
            $narration['film'] = [
                'stage' => self::REVIEW,
                'plan' => ['version' => $version, 'text' => $text, 'images' => array_values(array_unique($pictures))],
                // The session of the studio: the film is made, or the scenario corrected, in the same conversation.
                'session' => is_string($said['session'] ?? null) && preg_match('/\A[0-9a-f-]{36}\z/i', $said['session']) === 1 ? $said['session'] : ($narration['film']['session'] ?? null),
                'job' => (string) ($narration['film']['job'] ?? $asset->getId()),
                'progress' => null,
                'started_at' => null,
                'reached' => null,
                'draft' => null,
            ] + $narration['film'];
            $asset->narrate($narration);
            $asset->resetTries();
            $this->em->flush();
            $this->pay($asset, $said);
            $this->notes->filmPlanned($asset->getTrainingRequest(), $version > 1);
        } finally {
            if ($gotLock) {
                $db->executeStatement('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    /**
     * The studio made the style this film was for, and kept its files on its side: the company has it once its
     * creator, who has now seen the demo film, keeps it (`keepStyle`).
     */
    private function styleMade(MediaAssetEntity $asset, mixed $made): void
    {
        $film = $asset->getNarration()['film'];
        $slug = is_array($made) && is_string($made['slug'] ?? null) ? $made['slug'] : '';
        if (!is_string($film['new_style'] ?? null) || !$this->styles->isFree($slug)) {
            return;
        }
        $workspace = $asset->getWorkspace();
        $picture = $film['plan']['images'][0] ?? null;
        $workspace->setFilmStyles([$slug => [
            'name' => mb_substr($film['new_style'], 0, 60),
            'base' => is_string($film['style'] ?? null) ? $film['style'] : null,
            'asset' => (string) $asset->getId(),
            'poster' => is_string($picture) ? $asset->prefix() . 'hls/' . $picture : null,
            'kept' => false,
            'at' => time(),
        ]] + $workspace->getFilmStyles());
        $narration = $asset->getNarration();
        $narration['film']['made_style'] = $slug;
        $asset->narrate($narration);
    }

    /** The creator keeps the style its demo film shows, or not: kept, it joins the gallery of the company. */
    public function keepStyle(MediaAssetEntity $asset, bool $keep): void
    {
        $slug = $asset->getNarration()['film']['made_style'] ?? null;
        $styles = $asset->getWorkspace()->getFilmStyles();
        if (!is_string($slug) || !isset($styles[$slug]) || ($styles[$slug]['deleted'] ?? false) === true) {
            throw new InvalidArgumentException('This film made no style.');
        }
        $styles[$slug]['kept'] = $keep;
        $asset->getWorkspace()->setFilmStyles($styles);
        $this->em->flush();
    }

    /** A style of the company deleted for good: gone from its gallery now, and from the studio at its next film for this company. */
    public function deleteStyle(WorkspaceEntity $workspace, string $slug): bool
    {
        $styles = $workspace->getFilmStyles();
        if (!isset($styles[$slug]) || ($styles[$slug]['deleted'] ?? false) === true) {
            return false;
        }
        // Kept as a mark, hidden everywhere, until the studio has removed its files; making a style of that name again replaces it.
        $styles[$slug] = ['deleted' => true, 'kept' => false, 'at' => time()];
        $workspace->setFilmStyles($styles);
        $this->em->flush();

        return true;
    }

    /**
     * The creator rewrote the scenario in the canvas: a new version, the one the studio will follow.
     */
    public function rewrite(MediaAssetEntity $asset, string $text): void
    {
        $text = trim($text);
        if ($asset->getStatus() !== MediaAssetEntity::UPLOADING || self::stage($asset) !== self::REVIEW) {
            throw new InvalidArgumentException('This film has no scenario waiting for its creator.');
        }
        if ($text === '' || strlen($text) > self::MAX_PLAN_BYTES) {
            throw new InvalidArgumentException('A scenario is a text, neither empty nor too long.');
        }
        $narration = $asset->getNarration() ?? [];
        $plan = $narration['film']['plan'];
        if ($text === trim((string) $plan['text'])) {
            return;
        }
        $narration['film']['plan'] = ['version' => (int) $plan['version'] + 1, 'text' => $text, 'edited' => true] + $plan;
        $asset->narrate($narration);
        $this->em->flush();
    }

    /** The creator validated the scenario: the film joins the queue of the studio. */
    public function validate(MediaAssetEntity $asset): void
    {
        $this->move($asset, self::MAKE, 'produce');
    }

    /** The creator asks for changes to the scenario: the studio writes it again, in the same conversation. */
    public function revise(MediaAssetEntity $asset, string $changes, ?int $seconds = null): void
    {
        $this->move($asset, self::PLAN, 'revise', $changes, $seconds);
    }

    private function move(MediaAssetEntity $asset, string $stage, string $mode, ?string $changes = null, ?int $seconds = null): void
    {
        if ($asset->getStatus() !== MediaAssetEntity::UPLOADING || self::stage($asset) !== self::REVIEW) {
            throw new InvalidArgumentException('This film has no scenario waiting for its creator.');
        }
        $narration = $asset->getNarration() ?? [];
        $narration['film'] = ['stage' => $stage, 'mode' => $mode, 'progress' => null, 'started_at' => null, 'reached' => null]
            + ($changes === null ? [] : ['changes' => $changes]) + ($seconds === null ? [] : ['seconds' => $seconds]) + $narration['film'];
        $asset->narrate($narration);
        $asset->resetTries();
        $this->em->flush();
    }

    /** The creator gives the film up, whatever its stage: the studio, if it holds it, stops at its next sign of life. */
    public function cancel(MediaAssetEntity $asset): void
    {
        if (!$asset->isFilm() || $asset->getStatus() !== MediaAssetEntity::UPLOADING) {
            throw new InvalidArgumentException('This film is not being made.');
        }
        $this->media->fail($asset, self::CANCELLED);
    }

    /**
     * Where the studio is, said by the studio: shown to the creator, and a sign of life of the try.
     *
     * @param array<string,mixed> $said untrusted
     */
    public function progress(MediaAssetEntity $asset, array $said): void
    {
        $step = $said['step'] ?? null;
        $narration = $asset->getNarration() ?? [];
        // The words of the scenario, before its pictures: to read, not to validate yet. `planned` replaces them. One too
        // long is left out, never refused: this call is also the sign of life of the try.
        $draft = is_string($said['treatment'] ?? null) ? trim($said['treatment']) : '';
        if ($draft !== '' && strlen($draft) <= self::MAX_PLAN_BYTES && self::stage($asset) === self::PLAN) {
            $narration['film']['draft'] = ['text' => $draft, 'at' => time()];
        }
        if ($step === null) {
            // Nothing new to say: only the sign of life.
            $asset->narrate($narration);
            $this->em->flush();

            return;
        }
        if (!in_array($step, self::STEPS, true)) {
            throw new InvalidArgumentException('A step of the studio: ' . implode(', ', self::STEPS) . '.');
        }
        // The furthest step reached: the creator never sees the film go backwards when a picture is drawn again.
        $before = array_search($narration['film']['reached'] ?? null, self::STEPS, true);
        $narration['film']['reached'] = self::STEPS[max((int) $before, (int) array_search($step, self::STEPS, true))];
        $narration['film']['progress'] = [
            'step' => $step,
            'detail' => is_string($said['detail'] ?? null) ? mb_substr(trim(strip_tags($said['detail'])), 0, 160) : '',
            'at' => time(),
        ];
        $asset->narrate($narration);
        $this->em->flush();
    }

    /**
     * The studio sent the film: it must be in the storage, with the size it says.
     *
     * @param array<string,mixed> $made untrusted
     */
    public function complete(MediaAssetEntity $asset, array $made): void
    {
        $size = $made['size'] ?? null;
        $sha = $made['sha256'] ?? null;
        $duration = $made['duration_ms'] ?? null;
        if (
            !is_int($size) || $size < 1 || !is_string($sha) || preg_match('/\A[0-9a-f]{64}\z/i', $sha) !== 1
            || !is_int($duration) || $duration < 1000 || $duration > self::MAX_DURATION_MS
        ) {
            throw new InvalidArgumentException('A film says its size, its SHA-256 and its length.');
        }
        $db = $this->em->getConnection();
        $lock = 'film_settle:' . (string) $asset->getId();
        $gotLock = (int) $db->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) === 1;
        try {
            $this->em->refresh($asset);
            if (self::stage($asset) !== self::MAKE) {
                throw new InvalidArgumentException('The scenario of this film is not validated.');
            }
            if ($this->store->size($asset->sourceKey()) !== $size) {
                throw new InvalidArgumentException('The film is not in the storage, or not whole.');
            }
            $subtitles = is_string($made['subtitles'] ?? null) && strlen($made['subtitles']) <= self::MAX_SUBTITLES_BYTES ? $made['subtitles'] : '';
            $said = is_array($made['bilan'] ?? null) ? $made['bilan'] : [];
            $narration = $asset->getNarration() ?? [];
            $narration['film'] = [
                'cues' => self::cues($subtitles, $duration),
                // The session of the studio: a retouch takes the conversation up where it stopped.
                'session' => is_string($said['session'] ?? null) && preg_match('/\A[0-9a-f-]{36}\z/i', $said['session']) === 1 ? $said['session'] : null,
                'job' => (string) ($narration['film']['job'] ?? $asset->getId()),
                'cost_usd' => is_int($said['cout_usd_estime'] ?? null) || is_float($said['cout_usd_estime'] ?? null) ? round((float) $said['cout_usd_estime'], 2) : null,
                'turns' => is_int($said['tours'] ?? null) ? $said['tours'] : null,
                'made_ms' => is_int($said['duree_ms'] ?? null) ? $said['duree_ms'] : null,
                'progress' => null,
            ] + $narration['film'];
            $asset->narrate($narration);
            $asset->filmDelivered($size, $sha, $duration);
            $this->styleMade($asset, $made['style'] ?? null);
            $this->em->flush();
            $this->pay($asset, $said);
        } finally {
            if ($gotLock) {
                $db->executeStatement('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    /**
     * Crédit unifié: each passage of the studio (the scenario, the film, a retouch) says what it cost, and the company
     * of the film pays it, in the name of who asked for it.
     *
     * ponytail: a try that fails says no price and is not paid; read it from the studio's failure when it says one.
     *
     * @param array<string,mixed> $said the bilan of the studio
     */
    private function pay(MediaAssetEntity $asset, array $said): void
    {
        $cost = $said['cout_usd_estime'] ?? null;
        $request = $asset->getTrainingRequest();
        $this->meter->charge('film', ['real:film' => is_int($cost) || is_float($cost) ? (float) $cost : null], (string) $asset->getId(), $request->getWorkspace(), $request->getRequestedBy());
    }

    /**
     * The cues of an SRT file, inside the film: what the player draws.
     *
     * @return list<array{0:int,1:int,2:string}>
     */
    public static function cues(string $srt, int $durationMs): array
    {
        $time = '(\d+):(\d\d):(\d\d)[,.](\d{3})';
        preg_match_all("/{$time}[ \\t]*-->[ \\t]*{$time}[^\\n]*\\n(.*?)(?=\\n[ \\t]*\\n|\\z)/s", str_replace("\r", '', $srt), $found, PREG_SET_ORDER);
        $cues = [];
        foreach (array_slice($found, 0, 2000) as $m) {
            $start = (((int) $m[1] * 60 + (int) $m[2]) * 60 + (int) $m[3]) * 1000 + (int) $m[4];
            $end = min($durationMs, (((int) $m[5] * 60 + (int) $m[6]) * 60 + (int) $m[7]) * 1000 + (int) $m[8]);
            $text = trim(strip_tags($m[9]));
            if ($end > $start && $text !== '') {
                $cues[] = [$start, $end, mb_substr($text, 0, 500)];
            }
        }

        return $cues;
    }

    /**
     * A drawing for a film being made, by the image generator of the platform: the studio has none of its own, and
     * the styles that draw their characters need one. Counted on the film, so that a runaway agent stops.
     *
     * @param array<string,mixed> $asked untrusted
     * @return array{image:string,mime:string}
     */
    public function image(MediaAssetEntity $asset, array $asked): array
    {
        $prompt = is_string($asked['prompt'] ?? null) ? trim($asked['prompt']) : '';
        if ($prompt === '' || strlen($prompt) > 20_000) {
            throw new InvalidArgumentException('A drawing is asked by its prompt.');
        }
        // Refused before anything is spent or counted when the company of the film has no credit left: a film already
        // started does not draw on.
        $by = $asset->getTrainingRequest()->getRequestedBy();
        $this->meter->assertCanPay($asset->getWorkspace(), $by);
        if (!$this->images->isConfigured()) {
            throw new InvalidArgumentException('The image generator of the platform is not set.');
        }
        $references = [];
        foreach (array_slice(is_array($asked['references'] ?? null) ? $asked['references'] : [], 0, SceneVisualGenerator::MAX_REFERENCES) as $r) {
            $bytes = is_string($r) ? base64_decode($r, true) : false;
            if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                throw new InvalidArgumentException('A reference is an image in base64, of 8 MB at most.');
            }
            $references[] = ['bytes' => $bytes, 'mime' => SceneVisualGenerator::detectImageFormat($bytes)[0]];
        }
        $narration = $asset->getNarration() ?? [];
        $count = (int) ($narration['film']['images'] ?? 0);
        if ($count >= self::MAX_IMAGES) {
            throw new InvalidArgumentException('This film has asked all the drawings it may.');
        }
        // Counted before the call: a drawing that fails at the provider was still asked.
        $narration['film']['images'] = $count + 1;
        $asset->narrate($narration);
        $this->em->flush();
        // As the library writes it (`2.35:1`, `3:2`): the generator draws that format, or the nearest its model has.
        $aspect = is_string($asked['aspect'] ?? null) ? $asked['aspect'] : '16:9';
        // The studio works for every company: the one of the film pays its drawings (crédit unifié), in the name of
        // who asked for the film, as its scenario and its making are.
        $made = $this->scope->within(
            $asset->getWorkspace(),
            fn(): array => $this->images->generate($prompt, $aspect, null, $references, raw: true, by: $by),
        );

        $this->keepDrawing($asset, $made['bytes'], $count + 1);

        return ['image' => base64_encode($made['bytes']), 'mime' => $made['mime']];
    }

    /** A small copy of what was just drawn, for its creator to see the film coming. Never a reason to lose the drawing. */
    private function keepDrawing(MediaAssetEntity $asset, string $bytes, int $number): void
    {
        try {
            $source = @imagecreatefromstring($bytes);
            $small = $source === false ? false : imagescale($source, 640);
            if ($small === false) {
                return;
            }
            ob_start();
            imagejpeg($small, null, 80);
            $name = "drawing_{$number}.jpg";
            $this->store->put($asset->prefix() . 'hls/' . $name, (string) ob_get_clean(), 'image/jpeg');
            // The drawing took a while: what the studio said meanwhile is kept.
            $this->em->refresh($asset);
            $narration = $asset->getNarration() ?? [];
            $narration['film']['drawings'] = array_slice([...($narration['film']['drawings'] ?? []), $name], -3);
            $asset->narrate($narration);
            $this->em->flush();
        } catch (\Throwable $e) {
            error_log('Film drawing preview: ' . $e->getMessage());
        }
    }

    /**
     * A try that failed: another one at once, or the end after the last. A try the studio itself cut short (it was
     * restarted) is not a failure of the film: it is given back, uncounted, and the studio takes its session up again.
     */
    public function fail(MediaAssetEntity $asset, string $reason, bool $interrupted = false): void
    {
        if ($interrupted) {
            $this->em->getConnection()->executeStatement(
                'UPDATE media_asset SET attempts = GREATEST(attempts, 1) - 1, updated_at = ? WHERE id = ?',
                ['2000-01-01 00:00:00', $asset->getId()->getValue()->getBytes()],
            );

            return;
        }
        if ($asset->getAttempts() >= self::MAX_ATTEMPTS) {
            $this->media->fail($asset, $reason);
            $this->notes->filmFailed($asset->getTrainingRequest(), $reason);

            return;
        }
        $this->em->getConnection()->executeStatement(
            'UPDATE media_asset SET updated_at = ? WHERE id = ?',
            ['2000-01-01 00:00:00', $asset->getId()->getValue()->getBytes()],
        );
    }

    /** Films whose last try went silent: they will not come. */
    private function retire(): void
    {
        $stale = (new DateTimeImmutable())->modify('-' . self::STALE_MINUTES . ' minutes')->format('Y-m-d H:i:s');
        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM media_asset WHERE ' . self::WAITING . ' AND attempts >= ? AND updated_at < ?',
            [MediaAssetEntity::UPLOADING, self::MAX_ATTEMPTS, $stale],
        );
        foreach ($ids as $id) {
            $asset = $this->em->find(MediaAssetEntity::class, new Id(Uuid::fromBytes((string) $id)->toString()));
            if ($asset instanceof MediaAssetEntity) {
                $this->fail($asset, "l'atelier n'a pas répondu");
            }
        }
    }
}
