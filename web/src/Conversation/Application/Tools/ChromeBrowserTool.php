<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\ChromeAgentBridge;
use Agent\Application\ForbiddenActions;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ConversationAttachments;
use Conversation\Application\ConversationTool;
use Conversation\Application\EngagingGesture;
use Conversation\Application\OutgoingAddress;
use Conversation\Application\ShownByServer;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Pilots the creator's own local Chrome browser inside a dedicated orange "DemoBox" tab group
 * (Claude-in-Chrome style). Solves Cloudflare/SSO walls because every tab runs on the creator's
 * residential IP and real authenticated Chrome profile.
 *
 * Their accounts are open there: a gesture is first looked at, and one that engages them waits for their click, on a card
 * that says what the page itself says (EngagingGesture). The extension then makes it on that very element, or not at all.
 */
final class ChromeBrowserTool implements ConversationTool, ConfirmedWhen, ShownByServer
{
    public const NAME = 'chrome_browser';
    public const ACTIONS = ['status', 'open_tab', 'list_tabs', 'switch_tab', 'navigate', 'read_page', 'click', 'type', 'press_key', 'scroll', 'screenshot', 'close_group'];
    /** Run again, they only look. */
    public const LOOKS = ['status', 'list_tabs', 'read_page', 'screenshot'];
    /** Said by the server alone. */
    private const OURS = ['target' => 1, 'seen' => 1, 'sends' => 1];

    public function __construct(
        private ChromeAgentBridge $bridge,
        private ConversationAttachments $attachments,
        private ForbiddenActions $forbidden,
        private OutgoingAddress $addresses,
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
            'description' => "Agit dans le Chrome du créateur, avec ses comptes déjà connectés, dans un groupe d'onglets « DemoBox » qu'il voit à l'écran. Ses autres onglets restent hors d'atteinte. "
                . "Sers-t'en pour un site qui demande sa connexion (intranet, compte de l'entreprise) ou qui bloque le navigateur cloud, ou quand il le demande. "
                . "Commence par `status` : l'extension peut manquer. `open_tab`, `navigate`, `read_page` et chaque geste rendent la page : son texte, et ses éléments visibles avec le numéro à donner à `click` et `type`. Fais défiler pour voir les suivants. "
                . "\nFais chaque geste sans demander avant. Ce qui envoie, paie, supprime, valide ou enregistre est retenu par la plateforme : le créateur lit ce que ce clic va faire, et décide. Si un geste engage quelqu'un sans que le bouton le dise (autre langue, icône, règle de l'entreprise donnée par `status`), mets `engages` à true. "
                . 'Un mot de passe, un code ou un moyen de paiement est rempli par le créateur, dans son Chrome.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                    'url' => ['type' => 'string', 'description' => 'Pour open_tab et navigate.'],
                    'tab_id' => ['type' => 'integer', 'description' => "L'onglet visé. Sans lui, celui qui est au premier plan."],
                    'element_id' => ['type' => 'integer', 'description' => 'Pour click et type : le numéro d\'un élément dans la dernière lecture de la page.'],
                    'selector' => ['type' => 'string', 'description' => 'Pour click et type : un sélecteur CSS, si l\'élément n\'a pas de numéro.'],
                    'text' => ['type' => 'string', 'description' => 'Pour type : le texte à écrire. Pour click sans numéro : le texte du bouton.'],
                    'x' => ['type' => 'number', 'description' => 'Pour click, avec y : un point de la page, vu sur une image.'],
                    'y' => ['type' => 'number'],
                    'key' => ['type' => 'string', 'enum' => ChromeAgentBridge::SAFE_KEYS, 'description' => 'Pour press_key.'],
                    'direction' => ['type' => 'string', 'enum' => ['up', 'down', 'top', 'bottom'], 'description' => 'Pour scroll.'],
                    'delta_y' => ['type' => 'integer', 'description' => 'Pour scroll : de combien de pixels.'],
                    'clear' => ['type' => 'boolean', 'description' => 'Pour type : remplace ce que contient le champ (par défaut). false écrit à la suite.'],
                    'submit' => ['type' => 'boolean', 'description' => 'Pour type : appuie sur Entrée ensuite.'],
                    'engages' => ['type' => 'boolean', 'description' => 'Ce geste engage quelqu\'un : attends le clic du créateur.'],
                ],
                'required' => ['action'],
            ],
        ];
    }

    public function shown(ConversationEntity $conversation, array $input): array
    {
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        $input = ['action' => $action] + array_diff_key($input, self::OURS);
        if (!ChromeAgentBridge::isLookedAt($action, $input)) {
            return $input;
        }
        $ask = ChromeAgentBridge::validateAction('inspect', ['gesture' => $action] + $input);
        $looked = $this->bridge->dispatchAndWait($conversation->getWorkspace(), $conversation->home()->getOwner(), 'inspect', $ask);
        if (!$looked['ok']) {
            throw new RuntimeException((string) $looked['error']);
        }
        $on = $looked['result'];
        // A page inside the page cannot be read: what is written there is shown to the creator.
        if ($action === 'type' && !in_array($on['on'] ?? '', ['text', 'list', 'closed'], true)) {
            throw new RuntimeException('Il n\'y a pas de champ où écrire à cet endroit. Relis la page et donne le numéro du champ.');
        }
        if ($action === 'type' && ($on['sensitive'] ?? false)) {
            throw new RuntimeException('Un mot de passe, un code ou un moyen de paiement ne s\'écrit pas ici : c\'est au créateur de le faire, dans son Chrome.');
        }
        $key = match ($action) {
            'press_key' => $ask['key'],
            'type' => $ask['submit'] ? 'Enter' : null,
            default => null,
        };
        $input = ['action' => $action, 'tab_id' => $on['tab_id'] ?? null, 'target' => $on['target'] ?? null, 'seen' => $on['seen'] ?? null] + array_diff_key($ask, ['gesture' => 1])
            + array_intersect_key($input, ['engages' => 1]);

        return ($input['engages'] ?? false) === true || EngagingGesture::engages($on, $key)
            ? $input + ['sends' => [['id' => $input['target']] + (array) ($on['sends'] ?? [])]]
            : $input;
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        if (!in_array($input['action'] ?? '', ['open_tab', 'navigate'], true)) {
            return isset($input['sends']);
        }
        $url = (string) ($input['url'] ?? '');

        return ($input['engages'] ?? false) === true || EngagingGesture::address($url) || $this->addresses->isMadeUp($conversation, $url);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $action = (string) ($input['action'] ?? '');
        if ($action === '') {
            throw new ToolRefusal(
                'Action Chrome manquante.',
                'Précise le paramètre `action` (ex. `status`, `open_tab`, `read_page`, `click`, `type`, `switch_tab`).',
            );
        }

        if ($action === 'status') {
            return $this->status($workspace, $user);
        }

        try {
            $done = $this->bridge->dispatchAndWait($workspace, $user, $action, array_diff_key($input, ['action' => 1, 'sends' => 1, 'engages' => 1]));
        } catch (FeatureNotIncludedException $e) {
            throw new ToolRefusal(
                $e->getMessage(),
                'Explique calmement que le pilotage Chrome n’est pas inclus dans le forfait actuel.',
            );
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw new ToolRefusal(
                $e->getMessage(),
                'Explique le blocage simplement et propose soit d’activer « Agent dans Chrome » dans l’extension, soit « Filmer un onglet Chrome ».',
            );
        }
        if (!$done['ok']) {
            throw new ToolRefusal(
                $done['error'] ?? 'Chrome n’a pas pu faire cette action.',
                ChromeAgentBridge::isLookedAt($action, $input) ? 'Relis la page (read_page) avant de recommencer.' : 'Refaire aussitôt la même chose donnera sans doute la même erreur : essaie autrement, ou dis au créateur ce qui bloque.',
            );
        }
        $said = $done['result'];
        $result = ['action' => $action] + array_diff_key($said, ['screenshot_base64' => 1, 'elements' => 1, 'headings' => 1, 'text_excerpt' => 1, 'same_text' => 1]);
        if (is_array($result['tabs'] ?? null)) {
            $result['tabs'] = self::tabs($result['tabs']);
        }
        if (isset($said['elements'])) {
            $result['page'] = self::page($said);
        }

        return is_string($said['screenshot_base64'] ?? null) ? $result + $this->attachments->ofPage($conversation, (string) ($result['url'] ?? ''), $said['screenshot_base64']) : $result;
    }

    /** @param array<mixed> $tabs */
    private static function tabs(array $tabs): array
    {
        return array_map(static fn(array $tab): array => array_intersect_key($tab, ['tab_id' => 1, 'title' => 1, 'url' => 1, 'active' => 1]), $tabs);
    }

    /**
     * The page as the agent reads it: its text, then what can be used on the screen, a line each.
     *
     * @param array<string,mixed> $said
     */
    private static function page(array $said): string
    {
        $lines = array_map(static function (array $one): string {
            $holds = match (true) {
                (bool) ($one['sensitive'] ?? false) => ' (à remplir par le créateur)',
                isset($one['checked']) => $one['checked'] ? ' (coché)' : ' (pas coché)',
                isset($one['value']) => " = {$one['value']}",
                default => '',
            };

            return "{$one['id']} · {$one['role']} « {$one['label']} »{$holds}" . (isset($one['options']) ? ' ; choix : ' . implode(', ', $one['options']) : '');
        }, $said['elements']);

        return (isset($said['text_excerpt']) ? "Texte de la page :\n{$said['text_excerpt']}" : 'Le texte de la page n\'a pas changé.')
            . "\n\nVisible à l'écran, avec le numéro de chaque élément :\n" . (implode("\n", $lines) ?: 'rien à cliquer ni à remplir');
    }

    /** @return array<string,mixed> */
    private function status(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $status = $this->bridge->statusFor($workspace, $user);
        if (!$status['enabled']) {
            return [
                'connected' => false,
                'enabled' => false,
                'note' => 'Le pilotage Chrome n’est pas inclus dans le forfait actuel de cet espace.',
            ];
        }
        if (!$status['connected']) {
            return [
                'connected' => false,
                'enabled' => true,
                'tabs' => [],
                'note' => 'Le navigateur Chrome du créateur n’est pas encore relié. Propose-lui d’ouvrir le panneau latéral de l’extension Chrome DemoBox et d’activer « Agent dans Chrome (onglets groupés) », ou d’utiliser « Filmer un onglet Chrome » dans Postes.',
            ];
        }

        return [
            'connected' => true,
            'enabled' => true,
            'tabs' => self::tabs($status['tabs']),
            // What its company forbids or watches on the web, in its own words.
            'rules' => $this->forbidden->of($workspace, TrainingSoftware::WEB),
            ...($status['outdated'] ? ['note' => 'L’extension installée est ancienne : tu peux ouvrir et lire des pages, pas cliquer ni écrire. Le créateur télécharge la nouvelle dans Postes, « Agent dans Chrome ».'] : []),
        ];
    }
}
