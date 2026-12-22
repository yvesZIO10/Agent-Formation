<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Safe, read-only in-app navigation tool so the creator can ask the assistant
 * (especially during a live voice call) to open any screen of the application
 * without ever dropping the active conversation or voice session.
 */
final class NavigateAppTool implements ConversationTool
{
    /** @var array<string, array{path:string, label:string, item_prefix?:string}> */
    private const PAGES = [
        'home' => ['path' => '/app', 'label' => 'Accueil'],
        'chat' => ['path' => '/app/chat', 'label' => 'Conversation'],
        'work' => ['path' => '/app/work', 'label' => 'En cours'],
        'inspiration' => ['path' => '/app/inspiration', 'label' => 'Inspiration'],
        'paths' => ['path' => '/app/paths', 'label' => 'Parcours', 'item_prefix' => '/app/paths/'],
        'courses' => ['path' => '/app/courses', 'label' => 'Formations', 'item_prefix' => '/app/courses/'],
        'webinars' => ['path' => '/app/webinars', 'label' => 'Agents de démo', 'item_prefix' => '/app/webinars/'],
        'demos' => ['path' => '/app/webinars', 'label' => 'Agents de démo', 'item_prefix' => '/app/webinars/'],
        'library' => ['path' => '/app/library', 'label' => 'Bibliothèque'],
        'knowledge' => ['path' => '/app/knowledge', 'label' => 'Base de connaissances'],
        'catalogue' => ['path' => '/app/catalogue', 'label' => 'Catalogue'],
        'my-courses' => ['path' => '/app/my-courses', 'label' => 'Mes formations'],
        'workstations' => ['path' => '/app/workstations', 'label' => 'Postes'],
        'assignments' => ['path' => '/app/assignments', 'label' => 'Attributions'],
        'tracking' => ['path' => '/app/tracking', 'label' => 'Suivi & pilotage'],
        'questions' => ['path' => '/app/questions', 'label' => 'Questions'],
        'moderation' => ['path' => '/app/moderation', 'label' => 'À modérer'],
        'certificates' => ['path' => '/app/certificates/company', 'label' => 'Attestations'],
        'members' => ['path' => '/app/members', 'label' => 'Membres & équipes'],
        'invitations' => ['path' => '/app/invitations', 'label' => 'Invitations'],
        'teams' => ['path' => '/app/teams', 'label' => 'Équipes'],
        'company' => ['path' => '/app/company', 'label' => 'Entreprise'],
    ];

    private const INSPIRATION_TABS = ['styles', 'templates', 'made', 'examples', 'asked'];
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function name(): string
    {
        return 'navigate_app';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Propose ou ouvre un écran de l\'application pour le créateur (Parcours, Formations, Webinaires, Base de connaissances, Bibliothèque, Inspiration, Suivi, Postes, Conversation, etc.) sans jamais couper l\'appel vocal en cours. '
                . 'Utilise cet outil dès que le créateur te demande d\'ouvrir, d\'afficher ou d\'aller sur un onglet ou une page de l\'application.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'page' => [
                        'type' => 'string',
                        'enum' => array_keys(self::PAGES),
                        'description' => 'Écran à ouvrir : paths (Parcours), courses (Formations), webinars (Webinaires), knowledge (Base de connaissances), library (Bibliothèque), inspiration (Inspiration), catalogue, my-courses, workstations (Postes), tracking (Suivi & pilotage), assignments (Attributions), questions, moderation (À modérer), certificates (Attestations), members (Membres & équipes), invitations (Invitations), teams (Équipes), company (Entreprise), home (Accueil), chat (retour à la conversation courante).',
                    ],
                    'item_id' => [
                        'type' => 'string',
                        'description' => 'Identifiant UUID optionnel d\'une formation ou d\'un parcours précis à ouvrir (pour page = courses ou paths).',
                    ],
                    'tab' => [
                        'type' => 'string',
                        'enum' => self::INSPIRATION_TABS,
                        'description' => 'Onglet optionnel pour la page Inspiration : styles, templates, made (Vos tutos), examples, asked.',
                    ],
                ],
                'required' => ['page'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $page = is_string($input['page'] ?? null) ? strtolower(trim($input['page'])) : '';
        if (!isset(self::PAGES[$page])) {
            throw new RuntimeException('Page inconnue. Pages disponibles : ' . implode(', ', array_keys(self::PAGES)) . '.');
        }

        $meta = self::PAGES[$page];
        $route = $page === 'chat'
            ? '/app/chat/' . $conversation->getId()
            : $meta['path'];

        $itemId = is_string($input['item_id'] ?? null) ? trim($input['item_id']) : '';
        if ($itemId !== '' && isset($meta['item_prefix'])) {
            if (preg_match(self::UUID, $itemId) !== 1) {
                throw new RuntimeException('Identifiant UUID invalide pour item_id.');
            }
            $route = $meta['item_prefix'] . $itemId;
        }

        $tab = is_string($input['tab'] ?? null) ? strtolower(trim($input['tab'])) : '';
        if ($page === 'inspiration' && $tab !== '' && in_array($tab, self::INSPIRATION_TABS, true)) {
            $route .= '?tab=' . $tab;
        }

        return [
            'navigated' => true,
            'page' => $page,
            'route' => $route,
            'label' => $meta['label'],
            'note' => "À l'oral, l'écran « {$meta['label']} » s'ouvre sans interrompre l'appel. À l'écrit, une carte « {$meta['label']} · Ouvrir » s'affiche sous ta réponse : c'est le créateur qui clique, ne dis pas que la page est ouverte.",
        ];
    }
}
