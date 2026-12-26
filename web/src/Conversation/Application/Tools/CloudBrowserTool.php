<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTool;
use Conversation\Application\OutgoingAddress;
use Conversation\Application\ShownByServer;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Learning\Application\DemoBrowserClient;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * The browser of the agent, in the cloud: a new profile that no account knows (demo-browser/agent-browser.mjs). What it
 * writes in a form is kept there, and leaves on a click of the creator: the card shows it as that browser gives it.
 */
final class CloudBrowserTool implements ConversationTool, ConfirmedWhen, ShownByServer
{
    public const NAME = 'cloud_browser';

    private const SEND = 'send';
    public const ACTIONS = ['open', 'read', 'look', 'click', 'type', 'choose', 'press', 'scroll', 'back', self::SEND, 'close'];
    /** Run again, they only look. */
    public const LOOKS = ['open', 'read', 'look'];
    private const CLOSED = 'Aucune page n\'est ouverte : le navigateur se ferme après un quart d\'heure sans rien faire. Rouvre la page avec `open`.';

    public function __construct(private DemoBrowserClient $browser, private ConversationAttachments $attachments, private OutgoingAddress $addresses)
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
            'description' => 'Ton navigateur à toi, dans le cloud, sans aucun compte connecté. Il ouvre une page publique comme on la voit à l\'écran, clique, cherche, remplit un formulaire. '
                . 'Prends-le quand web_fetch ne suffit pas : page qui s\'affiche vide, menu ou onglet à ouvrir, recherche sur un site, formulaire. Pour lire un texte, web_fetch va plus vite. Pour un site où le créateur est connecté, prends son Chrome (chrome_browser). '
                . '`open` rend la page : son texte, avec une référence comme e12 pour ce qui se clique ou se remplit. `click`, `type`, `choose`, `press`, `scroll` rendent ce qui a changé, `back` la page d\'avant. `read` relit la page, `from` donne la suite d\'une longue. `look` te la montre en image ; le créateur, lui, ne la voit dans ta réponse que si tu y écris ![ce qu\'on y voit](preview_url). '
                . "\nCe que tu écris ou coches dans un formulaire ne part pas tout seul. Le formulaire prêt, clique donc sur le bouton du site sans demander avant : l'envoi est retenu et te revient dans `waiting`. Propose-le aussitôt avec `send` : c'est là que le créateur relit le contenu exact et décide. Avant son accord, rien n'est parti ; un autre geste abandonne ce qui attendait. "
                . 'Un mot de passe, un code ou un paiement se fait par le créateur. Si un site vérifie que tu n\'es pas un robot, dis-le au lieu de passer outre.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                    'url' => ['type' => 'string', 'description' => 'Pour open.'],
                    'element' => ['type' => 'string', 'description' => 'La référence d\'un élément dans la dernière lecture, comme e12. Pour click, type, choose ; pour look, l\'endroit à montrer.'],
                    'text' => ['type' => 'string', 'description' => 'Pour type : le texte entier du champ.'],
                    'submit' => ['type' => 'boolean', 'description' => 'Pour type : appuie sur Entrée ensuite.'],
                    'value' => ['type' => 'string', 'description' => 'Pour choose : la ligne à choisir dans la liste.'],
                    'key' => ['type' => 'string', 'description' => 'Pour press : Enter, Escape, Tab, ArrowDown…'],
                    'direction' => ['type' => 'string', 'enum' => ['down', 'up'], 'description' => 'Pour scroll.'],
                    'from' => ['type' => 'integer', 'description' => 'Pour read : le caractère où reprendre, donné par `part.to`.'],
                    'ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Pour send : les id de `waiting` à proposer. Sans eux, tout ce qui attend.'],
                ],
                'required' => ['action'],
            ],
        ];
    }

    /** Where it acted, never what was written there. */
    public static function sites(ConversationToolCallEntity $call): string
    {
        $input = $call->getInput();
        $sites = array_column((array) ($input['sends'] ?? []), 'site') ?: [parse_url((string) ($call->getResult()['url'] ?? $input['url'] ?? ''), PHP_URL_HOST)];

        return implode(', ', array_unique(array_filter($sites, 'is_string')));
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        $action = $input['action'] ?? '';

        return $action === self::SEND || ($action === 'open' && $this->addresses->isMadeUp($conversation, trim((string) ($input['url'] ?? ''))));
    }

    public function shown(ConversationEntity $conversation, array $input): array
    {
        if (($input['action'] ?? '') !== self::SEND) {
            return $input;
        }
        $waiting = $conversation->getBrowserSession() === null ? [] : ($this->act($conversation, ['action' => 'waiting'])['waiting'] ?? []);
        $ids = array_filter((array) ($input['ids'] ?? []), 'is_string');
        $sends = $ids === [] ? $waiting : array_values(array_filter($waiting, static fn(array $one): bool => in_array($one['id'], $ids, true)));
        if ($sends === []) {
            throw new RuntimeException('Rien n\'attend d\'être envoyé. Clique d\'abord sur le bouton du site qui envoie : ce qui est retenu te revient dans `waiting`, et tu peux alors le proposer.');
        }

        return ['action' => self::SEND, 'sends' => $sends];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$conversation->home()->isOwnedBy($user)) {
            throw new RuntimeException('Seul le créateur de ce fil peut y ouvrir un navigateur.');
        }
        $action = (string) ($input['action'] ?? '');
        if ($action === 'close') {
            $this->browser->closeSession((string) $conversation->getBrowserSession());
            $conversation->browseWith(null);

            return ['did' => 'Ferme le navigateur'];
        }
        $said = match ($action) {
            'open' => $this->open($conversation, trim((string) ($input['url'] ?? ''))),
            self::SEND => $this->act($conversation, ['action' => self::SEND, 'ids' => array_column((array) ($input['sends'] ?? []), 'id')]),
            default => $this->act($conversation, array_diff_key($input, ['ids' => 1, 'sends' => 1])),
        };
        $result = array_intersect_key($said, array_flip(['did', 'url', 'title', 'sent', 'waiting', 'notes', 'part', 'page', 'changed']));
        if (array_any($said['sent'] ?? [], static fn(array $sent): bool => ($sent['status'] ?? null) === null || $sent['status'] >= 400)) {
            $result['notes'][] = 'Le site n\'a pas confirmé la réception : ne dis pas que c\'est fait, vérifie sur la page.';
        }

        return is_string($said['picture'] ?? null) ? $result + $this->attachments->ofPage($conversation, (string) $said['url'], $said['picture']) : $result;
    }

    /** @return array<string,mixed> */
    private function open(ConversationEntity $conversation, string $url): array
    {
        if ($url === '') {
            throw new RuntimeException('Donne l\'adresse à ouvrir (`url`).');
        }
        if ($conversation->getBrowserSession() !== null) {
            try {
                return $this->act($conversation, ['action' => 'open', 'url' => $url]);
            } catch (RuntimeException $e) {
                if ($conversation->getBrowserSession() !== null) {
                    throw $e;
                }
            }
        }
        try {
            $opened = $this->browser->startSession(['agent' => true, 'target_url' => $url]);
        } catch (RuntimeException $e) {
            throw new ToolRefusal($e->getMessage(), 'Si le texte de la page suffit à répondre, lis-la tout de suite avec `web_fetch`, si tu l\'as, et dis que tu ne l\'as pas vue à l\'écran.');
        }
        $conversation->browseWith((string) $opened['session_id']);

        return $opened;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function act(ConversationEntity $conversation, array $payload): array
    {
        $session = $conversation->getBrowserSession() ?? throw new RuntimeException(self::CLOSED);
        try {
            return $this->browser->action($session, $payload);
        } catch (RuntimeException $e) {
            if (!in_array($e->getCode(), [404, 410], true)) {
                throw $e;
            }
            $conversation->browseWith(null);

            throw new RuntimeException($payload['action'] === self::SEND ? 'La page s\'est refermée avant la réponse du créateur : rien n\'est parti. Refais le formulaire, puis propose l\'envoi de nouveau.' : self::CLOSED, 0, $e);
        }
    }
}
