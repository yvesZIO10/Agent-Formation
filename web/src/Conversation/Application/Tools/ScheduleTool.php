<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationWorks;
use Conversation\Application\Schedules;
use Conversation\Application\ShownByServer;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationScheduleEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Something to say to the creator, or to do for them, later (Schedules). A task that comes back is paid every time: it
 * waits for a click, on a card that says when in the words of the server. So does one the agent gives itself when the
 * creator asked for nothing: one after the other, they would renew its budget without end.
 */
final class ScheduleTool implements ConversationTool, ConfirmedWhen, ShownByServer
{
    public const NAME = 'schedule';

    public function __construct(private Schedules $schedules, private ConversationWorks $works)
    {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Programme un rappel ou une tâche pour plus tard, une fois ou à intervalles réguliers, quand le créateur le demande : « rappelle-moi jeudi », « chaque lundi matin, dis-moi qui est en retard ». '
                . 'Un rappel (`reminder`) lui est remis tel quel, dans ce fil, dans ses notifications et par e-mail. Une tâche (`task`) te réveille dans ce fil, à l\'heure dite, avec tous tes outils : tu la fais et tu rends compte, même s\'il est absent. '
                . 'Une tâche régulière consomme des crédits à chaque fois : elle attend son clic, comme celle que tu ajoutes de toi-même quand c\'est une tâche ou la fin d\'un travail qui t\'a réveillé. Le plus souvent possible est une fois par jour. '
                . 'Ce qui est déjà programmé est dans ton contexte, avec son `id` : regarde-le avant d\'ajouter, pour changer l\'existant au lieu de le doubler.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => ['create', 'update', 'delete'], 'description' => 'update : donne l\'`id` et seulement ce qui change.'],
                    'id' => ['type' => 'string', 'description' => 'Pour update et delete.'],
                    'kind' => ['type' => 'string', 'enum' => [ConversationScheduleEntity::REMINDER, ConversationScheduleEntity::TASK]],
                    'text' => ['type' => 'string', 'description' => 'Ce que le créateur lira, sur la carte et dans « En cours ». Un rappel : sa phrase. Une tâche : la demande entière, comme il te l\'écrirait ce jour-là, avec les noms, les limites et ce qu\'il attend, car le fil aura pu changer de sujet. Quand et à qui sont affichés à côté : ne les redis pas, et ne nomme aucun outil. ' . Schedules::TEXT_MAX . ' caractères au plus.'],
                    'in_minutes' => ['type' => 'integer', 'description' => 'Pour « dans dix minutes », « dans deux heures » : à la place de date et time.'],
                    'date' => ['type' => 'string', 'description' => 'AAAA-MM-JJ, chez le créateur. Une seule fois : ce jour-là. Régulier : le premier jour possible, aujourd\'hui par défaut.'],
                    'time' => ['type' => 'string', 'description' => 'HH:MM, à l\'heure du créateur.'],
                    'every' => ['type' => 'string', 'enum' => ['day', 'week', 'month'], 'description' => 'Pour ce qui revient. Sans lui, une seule fois.'],
                    'interval' => ['type' => 'integer', 'description' => 'Un sur combien : 2 avec week pour une semaine sur deux, 3 avec month pour chaque trimestre, 12 avec month pour chaque année. 1 par défaut.'],
                    'days' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Avec week : 1 (lundi) à 7 (dimanche). Avec month : 1 à 31, 31 étant le dernier jour du mois.'],
                    'until' => ['type' => 'string', 'description' => 'AAAA-MM-JJ, le dernier jour possible, s\'il y en a un.'],
                ],
                'required' => ['action'],
            ],
        ];
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        $shown = $this->shown($conversation, $input);

        return ($shown['kind'] ?? null) === ConversationScheduleEntity::TASK && ($shown['repeats'] || $this->works->isOnItsOwn($conversation));
    }

    /** What is asked, whole and checked: the same is shown, clicked and kept. */
    public function shown(ConversationEntity $conversation, array $input): array
    {
        if (($input['action'] ?? '') === 'delete') {
            return ['action' => 'delete', 'id' => (string) $this->known($conversation, $input)->getId()];
        }
        $before = ($input['action'] ?? '') === 'update' ? $this->known($conversation, $input) : null;
        $timezone = self::timezone($conversation);
        $read = $this->schedules->read($input, $before, $timezone);

        return ['action' => $before === null ? 'create' : 'update']
            + ($before === null ? [] : ['id' => (string) $before->getId()])
            + ['kind' => $read['kind'], 'text' => $read['text'], 'when' => Schedules::inWords($read['rule'], $timezone), 'repeats' => $read['rule']['every'] !== null, 'next' => Schedules::moment($read['next'], $timezone)]
            + array_filter($read['rule'], static fn(mixed $v): bool => $v !== null && $v !== []);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (($input['action'] ?? '') === 'delete') {
            $schedule = $this->known($conversation, $input);
            $was = Schedules::view($schedule);
            $this->schedules->drop($schedule);

            return ['deleted' => true] + $was;
        }
        $before = ($input['action'] ?? '') === 'update' ? $this->known($conversation, $input) : null;
        $timezone = self::timezone($conversation);

        return ['scheduled' => true] + Schedules::view($this->schedules->keep($conversation, $user, $this->schedules->read($input, $before, $timezone), $timezone, $before));
    }

    /** @param array<string,mixed> $input */
    private function known(ConversationEntity $conversation, array $input): ConversationScheduleEntity
    {
        return $this->schedules->find($conversation->getWorkspace(), $conversation->getOwner(), is_string($input['id'] ?? null) ? $input['id'] : '')
            ?? throw new RuntimeException('Rien n\'est programmé avec cet id : ceux qui existent sont dans ton contexte.');
    }

    private static function timezone(ConversationEntity $conversation): string
    {
        return $conversation->getTimezone() ?? 'UTC';
    }
}
