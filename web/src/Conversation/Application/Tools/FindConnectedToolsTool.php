<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\ComposioConnector;
use User\Domain\Entities\UserEntity;

/**
 * The apps the company connected (Notion, Drive, Slack, HubSpot…), and what can be done in each, for the creator's
 * agent (the founder, 05/12): every connected app, every action, none chosen for it.
 */
class FindConnectedToolsTool implements ConversationTool
{
    public function __construct(private ComposioConnector $composio)
    {
    }

    public function name(): string
    {
        return 'find_connected_tools';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Liste les applications que l'entreprise a branchées (Notion, Google Drive, Slack, Teams, HubSpot, Jira, Zendesk, Google Agenda…) et, pour une application, les actions possibles avec leurs paramètres. "
                . "Sers-t'en dès que le créateur parle d'un contenu ou d'une action qui vit dans un de ses outils : bâtir une formation ou un SOP à partir d'une page Notion ou d'un document Drive, partir des tickets fréquents, annoncer une formation dans Slack ou Teams, poser une date dans l'agenda. "
                . "Sans `toolkit`, rend les applications branchées. Avec `toolkit` (et au besoin `search`, en anglais : « page », « message », « file »…), rend ses actions ; `read_only: true` signale une lecture, qui s'exécute sans clic. Exécute ensuite avec `use_connected_tool`. "
                . "Si l'application voulue n'est pas branchée, dis au créateur de la brancher dans Configuration › Intégrations.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'toolkit' => ['type' => 'string', 'description' => "L'application, par son identifiant rendu sans paramètre (ex. « notion », « googledrive », « slack »)."],
                    'search' => ['type' => 'string', 'description' => "Mots en anglais pour trouver l'action (ex. « search page », « send message »)."],
                ],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        if (!$this->composio->isConfigured()) {
            throw new ToolRefusal(
                'Les intégrations ne sont pas activées sur la plateforme.',
                "Dis-le au créateur : l'équipe DemoBox doit d'abord les activer.",
            );
        }
        $workspace = $conversation->getWorkspace();
        $connected = $this->composio->activeToolkits($workspace);
        $toolkit = is_string($input['toolkit'] ?? null) ? strtolower(trim($input['toolkit'])) : '';
        if ($toolkit === '') {
            return [
                'connected' => $connected,
                'next' => $connected === []
                    ? "Aucune application n'est branchée. Propose au créateur d'en brancher une dans Configuration › Intégrations."
                    : 'Appelle find_connected_tools avec un toolkit pour voir ses actions.',
            ];
        }
        if (!in_array($toolkit, $connected, true)) {
            throw new ToolRefusal(
                "L'application « {$toolkit} » n'est pas branchée pour l'entreprise.",
                'Propose au créateur de la brancher dans Configuration › Intégrations, puis réessaie.',
            );
        }
        $search = is_string($input['search'] ?? null) ? $input['search'] : '';

        return [
            'toolkit' => $toolkit,
            'actions' => array_map(static fn(array $a): array => [
                'tool' => $a['slug'],
                'name' => $a['label'],
                'description' => $a['description'],
                'read_only' => $a['read_only'] ?? false,
                'parameters' => $a['input_schema'],
            ], $this->composio->discoverTools($workspace, [$toolkit], $search, everything: true)),
        ];
    }
}
