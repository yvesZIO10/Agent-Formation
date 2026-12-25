<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationWorks;
use Conversation\Application\SubAgents;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * A thread carries one production at a time (TrainingTool::oneAtATime). For another one meanwhile, the agent opens a
 * conversation of the creator, with its own canvas, and works there from the same words. The one it comes from is told
 * once, when all those opened from it are over (ConversationTurns::sweepOpened).
 */
final class OpenConversationTool implements ConversationTool
{
    public const NAME = 'open_conversation';

    /** At once, from one thread. */
    public const MOST = 5;

    /** For one request of the creator: each has its own budget. */
    public const MOST_IN_ALL = 10;

    private const TITLE_MAX = 80;
    private const REQUEST_MAX = 8000;

    /** The letters of the creator that go along, the last ones when there are more. */
    private const WORDS = 8000;

    private const BEGIN = "Tu as ouvert cette conversation depuis « %s » (conversation_id %s) pour y faire la part de la demande du créateur que décrit le message ci-dessus. "
        . "Fais-la maintenant, jusqu'au bout, comme s'il venait de l'écrire ici ; le reste se fait là-bas. Il est peut-être absent : une carte attendra son retour. "
        . "Ce qu'il a écrit là-bas, mot pour mot :\n%s";

    public function __construct(
        private EntityManagerInterface $em,
        private ConversationWorks $works,
        private ConversationAttachments $attachments,
        private SubAgents $helpers,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Ouvre une autre conversation du créateur et t\'y confie une part de sa demande : tu y travailles en même temps qu\'ici, avec un canevas à part. '
                . 'Utilise-le quand il faut plusieurs productions à la fois, puisqu\'une conversation n\'en porte qu\'une : trois films, deux tutoriels. Garde la première ici et ouvre une conversation pour chacune des autres. '
                . 'Pour des recherches ou des documents, `delegate` suffit. '
                . 'Le créateur la trouve dans sa liste, peut y écrire, et y valide ce qui attend son clic. Quand toutes celles que tu as ouvertes d\'ici ont fini, un message te réveille avec ce qu\'elles ont donné : enchaîne alors sur la suite prévue.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'description' => 'Le sujet en quelques mots, ' . self::TITLE_MAX . ' caractères au plus : le créateur le lit dans sa liste.'],
                    'request' => ['type' => 'string', 'description' => 'La part à faire là-bas, complète : le résultat attendu, le sujet, le public, la durée, le ton, ce qui est décidé ici. Le créateur la lit en haut de la conversation. Ce qu\'il a écrit ici y est joint mot pour mot, pour toi.'],
                    'files' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Les fichiers de ce fil dont cette part a besoin, par leur nom.'],
                ],
                'required' => ['title', 'request'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$conversation->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut en ouvrir un autre.');
        }
        [$title, $request] = array_map(static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '', ['title', 'request']);
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX || $request === '' || mb_strlen($request) > self::REQUEST_MAX) {
            throw new RuntimeException(sprintf('Il faut un titre de %d caractères au plus et la part à faire, de %d au plus.', self::TITLE_MAX, self::REQUEST_MAX));
        }
        if ($conversation->getOpenedFrom() !== null) {
            throw new RuntimeException('Cette conversation est elle-même une part d\'un travail plus grand : fais ici ce qui t\'y est confié, une production après l\'autre.');
        }
        $repository = $this->em->getRepository(ConversationEntity::class);
        if ($repository->count(['openedFrom' => $conversation]) >= self::MOST) {
            throw new RuntimeException(self::MOST . ' conversations ouvertes d\'ici travaillent déjà. Quand elles auront fini, un message te réveillera ici : ouvre alors les suivantes.');
        }
        if ($this->works->usesSinceAsked($conversation, self::NAME) >= self::MOST_IN_ALL) {
            throw new RuntimeException(self::MOST_IN_ALL . ' conversations ont déjà été ouvertes pour cette demande. Dis au créateur ce qui est fait et ce qui reste, et demande-lui s\'il faut continuer.');
        }
        $files = $this->files($conversation, is_array($input['files'] ?? null) ? $input['files'] : []);

        $opened = $this->em->wrapInTransaction(function () use ($conversation, $user, $title, $request, $files): ConversationEntity {
            $opened = $conversation->open($title);
            $this->em->persist($opened);
            $note = new ConversationMessageEntity($opened, 1, MessageRole::ASSISTANT, [['type' => 'text', 'text' => sprintf("Conversation ouverte depuis « %s », pour cette part de votre demande :\n\n%s", $conversation->getTitle(), $request)]]);
            $this->em->persist($note);
            foreach ($files as $file) {
                $this->attachments->share($file, $opened)->attachTo($note);
            }
            $this->em->persist(new ConversationMessageEntity($opened, 2, MessageRole::SYSTEM, [['type' => 'text', 'text' => sprintf(self::BEGIN, $conversation->getTitle(), $conversation->getId(), $this->helpers->said($conversation, self::WORDS))]]));
            $this->em->flush();
            $this->works->wake($opened, $user, 'open');

            return $opened;
        });

        return [
            'opened' => true,
            'conversation_id' => (string) $opened->getId(),
            // As navigate_app: the page shows a card that leads there.
            'label' => $title,
            'route' => '/app/chat/' . $opened->getId(),
            'note' => 'Le travail y a commencé. Une carte « Ouvrir » y mène déjà : dis en une phrase ce qui s\'y fait.',
        ];
    }

    /**
     * @param array<mixed> $names
     * @return list<\Conversation\Domain\Entities\ConversationAttachmentEntity>
     */
    private function files(ConversationEntity $conversation, array $names): array
    {
        $known = [];
        foreach ($this->attachments->of($conversation) as $file) {
            if (!$file->isInternal()) {
                $known[$file->getName()] = $known[(string) $file->getId()] = $file;
            }
        }
        $files = [];
        foreach ($names as $name) {
            $file = $known[is_string($name) ? $name : ''] ?? null;
            if ($file === null) {
                throw new RuntimeException(sprintf('Ce fil n\'a pas de fichier « %s ». Il a : %s.', is_string($name) ? $name : '', implode(', ', array_unique(array_map(static fn($f): string => $f->getName(), $known))) ?: 'aucun fichier'));
            }
            $files[(string) $file->getId()] = $file;
        }

        return array_values($files);
    }
}
