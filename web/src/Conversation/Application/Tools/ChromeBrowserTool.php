<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\ChromeAgentBridge;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use InvalidArgumentException;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Pilots the creator's own local Chrome browser inside a dedicated orange "DemoBox" tab group
 * (Claude-in-Chrome style). Solves Cloudflare/SSO walls because every tab runs on the creator's
 * residential IP and real authenticated Chrome profile.
 */
final class ChromeBrowserTool implements ConversationTool
{
    public function __construct(
        private ChromeAgentBridge $bridge,
    ) {
    }

    public function name(): string
    {
        return 'chrome_browser';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Pilote directement le navigateur Chrome du créateur dans un groupe d'onglets orange dédié « DemoBox » (1, 2, 3, 4+ onglets groupés), comme Claude dans Chrome. "
                . "Idéal dès qu'un site bloque le navigateur cloud (Cloudflare, SSO Google/Microsoft, intranet) ou que le créateur souhaite que tu ouvres plusieurs onglets groupés dans son vrai Chrome pour consulter, démontrer ou préparer une formation. "
                . "Commence toujours par `action=\"status\"` pour vérifier si l'extension Chrome est connectée et voir les onglets déjà présents dans le groupe DemoBox. "
                . "L'extension n'accède jamais aux autres onglets hors du groupe orange DemoBox et masque automatiquement les champs mot de passe/paiement.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'enum' => [
                            'status',
                            'open_tab',
                            'list_tabs',
                            'switch_tab',
                            'navigate',
                            'read_page',
                            'click',
                            'type',
                            'press_key',
                            'scroll',
                            'screenshot',
                            'close_group',
                        ],
                        'description' => "Action à exécuter dans le groupe d'onglets orange DemoBox du Chrome du créateur.",
                    ],
                    'url' => [
                        'type' => 'string',
                        'description' => 'URL http:// ou https:// (requise pour open_tab et navigate).',
                    ],
                    'tab_id' => [
                        'type' => 'integer',
                        'description' => "Identifiant numérique d'un onglet du groupe DemoBox (retourné par status, open_tab ou list_tabs).",
                    ],
                    'element_id' => [
                        'type' => 'integer',
                        'description' => "Identifiant d'élément interactif retourné par read_page (pour click ou type).",
                    ],
                    'selector' => [
                        'type' => 'string',
                        'description' => 'Sélecteur CSS ciblé (optionnel pour click ou type).',
                    ],
                    'text' => [
                        'type' => 'string',
                        'description' => 'Texte visible à cliquer (pour click) ou texte à saisir (pour type).',
                    ],
                    'x' => [
                        'type' => 'number',
                        'description' => 'Coordonnée X dans la fenêtre de l’onglet (optionnel pour click).',
                    ],
                    'y' => [
                        'type' => 'number',
                        'description' => 'Coordonnée Y dans la fenêtre de l’onglet (optionnel pour click).',
                    ],
                    'key' => [
                        'type' => 'string',
                        'description' => 'Touche sûre pour press_key : Enter, Tab, Escape, Backspace, Delete, ArrowUp, ArrowDown, ArrowLeft, ArrowRight.',
                    ],
                    'direction' => [
                        'type' => 'string',
                        'enum' => ['up', 'down', 'top', 'bottom'],
                        'description' => 'Direction de défilement pour scroll.',
                    ],
                    'delta_y' => [
                        'type' => 'integer',
                        'description' => 'Amplitude verticale en pixels pour scroll (positif = bas, négatif = haut).',
                    ],
                    'clear' => [
                        'type' => 'boolean',
                        'description' => 'Effacer le champ avant de saisir (par défaut true pour type).',
                    ],
                    'submit' => [
                        'type' => 'boolean',
                        'description' => 'Appuyer sur Entrée après la saisie (par défaut false pour type).',
                    ],
                    'active' => [
                        'type' => 'boolean',
                        'description' => 'Activer le nouvel onglet au premier plan lors de open_tab (par défaut true).',
                    ],
                ],
                'required' => ['action'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if ($action === '') {
            throw new ToolRefusal(
                'Action Chrome manquante.',
                'Précise le paramètre `action` (ex. `status`, `open_tab`, `read_page`, `click`, `type`, `switch_tab`).',
            );
        }

        try {
            if ($action === 'status') {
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
                    'tab_group_title' => $status['session']['tab_group_title'] ?? 'DemoBox',
                    'tabs' => $status['tabs'],
                    'tabs_count' => count($status['tabs']),
                    'note' => 'Chrome connecté. Tu peux ouvrir un ou plusieurs onglets groupés (`open_tab`), lire une page (`read_page`), cliquer (`click`), saisir (`type`) ou basculer entre onglets (`switch_tab`).',
                ];
            }

            $payload = $input;
            unset($payload['action']);

            $res = $this->bridge->dispatchAndWait($workspace, $user, $action, $payload);
            if (!($res['ok'] ?? false)) {
                return [
                    'ok' => false,
                    'action' => $action,
                    'status' => $res['status'] ?? 'failed',
                    'error' => $res['error'] ?? 'Impossible d’exécuter cette action dans Chrome.',
                ];
            }

            return [
                'ok' => true,
                'action' => $action,
                'command_id' => $res['command_id'] ?? null,
                ...((is_array($res['result'] ?? null)) ? $res['result'] : []),
            ];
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
    }
}
