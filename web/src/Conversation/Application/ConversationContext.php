<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Application\MediaPlayback;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\Tools\MemoryTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Application\BrandKitExtractor;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * What the agent is told of the moment, beside its instructions: the hour of the creator, who they are, what is being
 * made for them, the folder of the thread, the memory of the company.
 *
 * It is written in the thread, just before the agent answers someone, and only what changed since it was last told. The
 * instructions and the past stay the same from one answer to the next: they are read from the cache, not paid again.
 */
class ConversationContext
{
    /** The type of its blocks, in a message of the platform the page does not show. */
    public const BLOCK = 'context';

    /** The hour is told again when another quarter began. */
    private const QUARTER = 900;

    /** What the memory holds is given whole up to this size, the latest files first; past it, by name. */
    private const MEMORY_BYTES = 6000;

    private const DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    public const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /** What to say when a part told before has nothing to say any more. */
    private const GONE = [
        'saisie' => 'Les choix faits dans la zone de saisie sont retirés.',
        'dossier' => 'Ce fil n\'est plus dans un dossier : ses consignes ne s\'appliquent plus.',
        'marque' => 'L\'entreprise n\'a plus d\'identité de marque enregistrée.',
        'styles' => 'L\'entreprise n\'a plus de style de film à elle.',
        'memoire' => 'La mémoire de l\'entreprise est vide.',
        'savoir-faire' => 'L\'entreprise n\'a plus de savoir-faire gardé.',
        'connaissances' => 'La base de connaissances est vide.',
        'travaux' => 'Plus rien n\'est en cours, et aucune carte n\'attend.',
        'programmes' => 'Plus aucun rappel ni aucune tâche n\'est programmé.',
    ];

    public function __construct(
        private WorkInProgress $work,
        private MemoryTool $memory,
        private WorkspaceKnowledge $knowledge,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private Schedules $schedules,
    ) {
    }

    /**
     * What changed since the thread was last told, ready to be written in it.
     *
     * @param list<ConversationMessageEntity> $rows The thread, in the order the model reads it.
     * @return list<array{type:string,name:string,key:string,text:string}>
     */
    public function news(ConversationEntity $conversation, UserEntity $user, array $rows, ?DateTimeImmutable $now = null): array
    {
        $known = [];
        foreach ($rows as $row) {
            $blocks = $row->getContent();
            // The model forgets what came before a summary: it is all to tell again.
            if (array_any($blocks, static fn(array $b): bool => in_array($b['type'] ?? '', ['compaction', 'summary'], true))) {
                $known = [];
            }
            if ($row->isContext()) {
                $known = array_column($blocks, 'key', 'name') + $known;
            }
        }
        $news = [];
        foreach ($this->parts($conversation, $user, $now ?? new DateTimeImmutable()) as $name => [$key, $text]) {
            if (($known[$name] ?? '') !== $key) {
                $news[] = ['type' => self::BLOCK, 'name' => $name, 'key' => $key, 'text' => $key === '' ? self::GONE[$name] : trim(is_string($text) ? $text : $text())];
            }
        }

        return $news;
    }

    /** All of it at once, for the voice, which starts without the thread. */
    public function whole(ConversationEntity $conversation, UserEntity $user): string
    {
        return implode("\n\n", array_column($this->news($conversation, $user, []), 'text'));
    }

    /**
     * Each part with the key that changes when it does ('' when there is nothing to say), and its text or how to get it.
     *
     * @return array<string,array{0:string,1:string|callable():string}>
     */
    private function parts(ConversationEntity $conversation, UserEntity $user, DateTimeImmutable $now): array
    {
        $workspace = $conversation->getWorkspace();
        $texts = [
            'createur' => $this->creator($conversation, $user),
            'saisie' => self::choices($conversation),
            'dossier' => $this->folder($conversation, $user),
            'marque' => BrandKitExtractor::promptSummary($workspace),
            'styles' => self::styles($conversation),
            'connaissances' => $this->knowledge->promptSummary($workspace, $user),
            'travaux' => $this->works($conversation, $user),
            'programmes' => $this->planned($conversation, $user),
        ];
        $parts = array_map(static fn(string $text): array => [trim($text) === '' ? '' : md5($text), $text], $texts);
        $files = $this->memory->listing($workspace);
        $isMethod = static fn(array $file): bool => str_starts_with($file['path'], MemoryTool::KNOW_HOW);
        $methods = array_values(array_filter($files, $isMethod));
        $notes = array_values(array_filter($files, static fn(array $file): bool => !$isMethod($file)));
        $parts['memoire'] = [$notes === [] ? '' : md5(json_encode($notes, JSON_THROW_ON_ERROR)), fn(): string => $this->memory->contents($workspace, $notes, self::MEMORY_BYTES)];
        $parts['savoir-faire'] = [$methods === [] ? '' : md5(json_encode($methods, JSON_THROW_ON_ERROR)), fn(): string => $this->memory->knowHow($workspace, $methods)];
        // Last, right before the answer.
        $zone = $conversation->getTimezone();
        $parts['heure'] = [intdiv($now->getTimestamp(), self::QUARTER) . ' ' . $zone, self::hour($now, $zone)];

        return $parts;
    }

    /** The hour where the creator is, which the model does not know: « demain 9 h » and « avant le 20/11 » depend on it. */
    public static function hour(DateTimeImmutable $now, ?string $zone): string
    {
        $there = $now->setTimezone(new DateTimeZone($zone ?? 'UTC'));

        return sprintf(
            'Il est %s, le %s (%s, %s). Une date dite sans année est la prochaine à venir.',
            $there->format('H:i'),
            self::date($there),
            $there->format('Y-m-d'),
            $zone === null ? 'heure UTC : le fuseau du créateur n\'est pas connu' : 'à l\'heure du créateur, fuseau ' . $zone,
        );
    }

    /** « vendredi 1er janvier 2027 », where that moment already is. */
    public static function date(DateTimeImmutable $there): string
    {
        $day = (int) $there->format('j');

        return self::DAYS[(int) $there->format('w')] . ' ' . ($day === 1 ? '1er' : $day) . ' ' . self::MONTHS[(int) $there->format('n') - 1] . ' ' . $there->format('Y');
    }

    private function creator(ConversationEntity $conversation, UserEntity $user): string
    {
        $role = match ($this->memberships->roleOf($conversation->getWorkspace(), $user)) {
            WorkspaceMembershipRole::OWNER => 'propriétaire de l\'espace',
            WorkspaceMembershipRole::ADMIN => 'administration de l\'espace',
            default => 'création de contenus',
        };

        return sprintf('Tu parles avec %s, de l\'entreprise « %s » (rôle : %s). Dans ce que tu écris ou fais fabriquer (documents, quiz, films), prix, billets et pièces sont en francs CFA, avec des montants réalistes, sauf si le créateur ou ses documents disent une autre monnaie.', trim($user->getFirstName()->value) ?: 'le créateur', $conversation->getWorkspace()->getName()->value, $role);
    }

    /** What the creator chose in the composer: a start, which their words may contradict. */
    private static function choices(ConversationEntity $conversation): string
    {
        $lines = match ($conversation->getCreationMode()) {
            'tutorial' => ['Type choisi : tuto logiciel, une tâche filmée dans un vrai logiciel (`create_training_request`).'],
            'capsule' => ['Type choisi : film, une vidéo animée faite par l\'atelier (`make_film`), avec de vrais écrans du produit s\'ils servent le film.'],
            'webinar' => ['Type choisi : Agent Live ou webinaire (`draft_webinar`).'],
            'course' => ['Type choisi : formation complète (`find_tutorials` pour voir ce qui existe, puis `build_course`).'],
            default => [],
        };
        if ($conversation->getExecutionTarget() === 'cloud') {
            $lines[] = 'Filmer dans le navigateur cloud, sans rien installer : `execution_target` = « cloud » pour `create_training_request` (avec `software` = « web » et l\'adresse) et pour `start_recording`. Si aucune session cloud n\'est connectée pour ce site, le créateur en ouvre une dans Postes › Sessions web cloud.';
        }
        $ratio = $conversation->getAspectRatio();
        if ($ratio !== null) {
            $lines[] = "Format de la vidéo : {$ratio}, à passer en `aspect_ratio` à `make_film`.";
        }
        $seconds = $conversation->getTargetDurationS();
        if ($seconds !== null) {
            $lines[] = "Durée visée de la vidéo : {$seconds} secondes, à écrire dans le brief.";
        }
        if ($conversation->getFilmQuality() === 'advanced') {
            $lines[] = 'Qualité des films : Avancé (`quality` = « advanced » de `make_film`), des images plus travaillées et un prix plus élevé.';
        }

        return $lines === [] ? '' : "Choix du créateur dans la zone de saisie (ne les redemande pas ; si ses mots disent autre chose, suis ses mots) :\n- " . implode("\n- ", $lines);
    }

    /** The instructions of the folder the creator sorted the thread in, and the documents they linked to it. */
    private function folder(ConversationEntity $conversation, UserEntity $user): string
    {
        $folder = $conversation->getFolder();
        if ($folder === null) {
            return '';
        }
        $parts = ["Ce fil est dans le dossier « {$folder->getName()} »."];
        if ($folder->getDescription() !== null) {
            $parts[] = 'Description : ' . $folder->getDescription();
        }
        if ($folder->getInstructions() !== null) {
            $parts[] = "Consignes du créateur pour ce dossier :\n" . $folder->getInstructions();
        }
        $linked = [];
        foreach (array_slice($folder->getKbItemIds(), 0, 10) as $id) {
            try {
                $item = $this->knowledge->getItem($conversation->getWorkspace(), $id, $user);
            } catch (Throwable) {
                // Deleted since, or closed to them.
                continue;
            }
            $excerpt = trim((string) ($item['summary'] ?? $item['content'] ?? ''));
            $linked[] = "- {$item['title']} (id : {$id})" . ($excerpt === '' ? '' : ' : ' . mb_strimwidth($excerpt, 0, 600, '…'));
        }
        if ($linked !== []) {
            $parts[] = "Documents de la base de connaissances liés à ce dossier (`use_knowledge_asset` les lit en entier) :\n" . implode("\n", $linked);
        }

        return implode("\n", $parts);
    }

    /** The film styles this company made with the film studio and kept: chosen by `style` in `make_film`, like those of the library. */
    private static function styles(ConversationEntity $conversation): string
    {
        $lines = [];
        foreach ($conversation->getWorkspace()->getFilmStyles() as $slug => $style) {
            if (($style['kept'] ?? false) === true && is_string($style['name'] ?? null)) {
                $lines[] = "- `{$slug}` : {$style['name']}";
            }
        }

        return $lines === [] ? '' : "Styles de film que l'entreprise a gardés (à passer en `style` à `make_film`) :\n" . implode("\n", $lines);
    }

    /** What the creator asked for later, over all their threads. */
    private function planned(ConversationEntity $conversation, UserEntity $user): string
    {
        $lines = array_map(static function (array $s) use ($conversation): string {
            $where = $s['conversation_id'] === (string) $conversation->getId() ? 'dans ce fil' : "dans un autre fil, « {$s['conversation']} »";

            return sprintf('- %s %s, la prochaine fois %s, %s (id %s) : %s', $s['kind'] === 'task' ? 'Tâche' : 'Rappel', $s['when'], $s['next'], $where, $s['id'], mb_strimwidth($s['text'], 0, 200, '…'));
        }, array_map(Schedules::view(...), $this->schedules->of($conversation->getWorkspace(), $user)));

        return $lines === [] ? '' : "Rappels et tâches programmés par le créateur (outil `schedule`) :\n" . implode("\n", $lines);
    }

    /** What is being made for the creator and what waits for them, in this thread and in the others. */
    private function works(ConversationEntity $conversation, UserEntity $user): string
    {
        $lines = [];
        foreach ($this->work->of($conversation->getWorkspace(), $user) as $line) {
            $here = $line['id'] === (string) $conversation->getId();
            $request = is_array($line['request']) ? $line['request'] : [];
            $states = array_filter([
                $line['running'] && !$here ? 'tu y travailles en ce moment' : null,
                $line['question'] !== null ? "une carte `{$line['question']}` attend son clic" : null,
                match ($line['held']) {
                    'paused' => 'ton travail est en pause, à sa demande',
                    'budget' => 'ton travail a atteint sa limite de crédits, il peut le poursuivre par « Continuer »',
                    default => null,
                },
                $request === [] ? null : "production « {$request['title']} », " . MediaPlayback::inWords($request['status'], $request['video'], $request['reason'] ?? null)
                    . ($request['version'] === null ? '' : ", scénario version {$request['version']}" . ($request['rehearsed'] ? ' répété avec succès' : '')),
            ]);
            if ($states !== []) {
                $lines[] = '- ' . ($here ? 'Ce fil' : "« {$line['title']} » (fil {$line['id']})") . ' : ' . implode(' ; ', $states) . '.';
            }
        }

        return $lines === [] ? '' : "Travaux en cours, terminés cette semaine ou en attente du créateur :\n" . implode("\n", $lines);
    }
}
