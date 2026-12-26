<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Hybrid RAG search over the company's Knowledge Base (documents, PDFs, DOCX, URLs, notes,
 * and visual/media assets) so the Creator AI grounds every course, script, quiz, webinar,
 * and 2D/hybrid video in real company facts and assets.
 */
final class SearchKnowledgeBaseTool implements ConversationTool, AgentToolInterface
{
    public function __construct(private WorkspaceKnowledge $knowledge)
    {
    }

    public function name(): string
    {
        return 'search_knowledge_base';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Cherche dans la base de connaissances de l'entreprise : procédures (SOP), PDF, Word, pages web synchronisées, chartes, notes, logos, captures et photos de produits. "
                . "Appelle-le avant de répondre à une question métier, ou de créer une formation, un quiz, un webinaire, un scénario ou un film, dès que le sujet touche aux produits, à la marque ou aux façons de faire de l'entreprise. "
                . 'Un document trouvé se lit en entier avec use_knowledge_asset.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Question, mots-clés ou nom d\'asset à rechercher (ex. "charte graphique logo", "procédure validation facture", "SOP onboarding client").',
                    ],
                    'kind' => [
                        'type' => 'string',
                        'enum' => ['all', 'knowledge', 'sop', 'assets', 'document', 'text', 'url', 'image', 'audio', 'video'],
                        'description' => 'Filtre optionnel par type (défaut : all ; utilise "sop" pour cibler uniquement les process SOP publiés).',
                    ],
                    'folder_id' => [
                        'type' => 'string',
                        'description' => 'UUID optionnel d\'un dossier de la base de connaissances pour cibler la recherche.',
                    ],
                    'tag' => [
                        'type' => 'string',
                        'description' => 'Tag optionnel (ex. "logo", "produit", "charte").',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 15,
                        'description' => 'Nombre maximal d\'extraits pertinents à retourner (défaut 8).',
                    ],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->searchWorkspace($conversation->getWorkspace(), $user, $input);
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Authentification requise pour chercher dans la base de connaissances.');
        }

        return $this->searchWorkspace($context->workspace, $context->user, $input);
    }

    /** @param array<string,mixed> $input */
    private function searchWorkspace(\Workspace\Domain\Entities\WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        $limit = max(1, min(15, (int) ($input['limit'] ?? 8)));
        $res = $this->knowledge->search($workspace, $query, $user, [
            'kind' => is_string($input['kind'] ?? null) ? $input['kind'] : null,
            'folder_id' => is_string($input['folder_id'] ?? null) ? $input['folder_id'] : null,
            'tag' => is_string($input['tag'] ?? null) ? $input['tag'] : null,
        ], $limit);

        return [
            'query' => $query,
            'mode' => $res['mode'],
            'chunks_count' => count($res['chunks']),
            'assets_count' => count($res['assets']),
            'chunks' => $res['chunks'],
            'assets' => $res['assets'],
            'hint' => count($res['assets']) > 0
                ? 'Des assets de l\'entreprise correspondent : utilise `use_knowledge_asset` avec `action: "import_to_video"` et leurs `id` pour les intégrer directement dans `make_film`.'
                : 'Utilise `use_knowledge_asset` avec `action: "read"` et un `item_id` si tu as besoin du texte complet d\'un document.',
        ];
    }
}
