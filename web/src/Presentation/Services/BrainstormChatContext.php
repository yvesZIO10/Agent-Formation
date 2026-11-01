<?php

declare(strict_types=1);

namespace Presentation\Services;

use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * View data for the floating brainstorm panel.
 *
 * Every host module needs the same four things — the module key, a heading, the
 * chat model catalogue and the accepted upload types — and the same two gates.
 * Kept in one place so a fourth host is a one-line change rather than another
 * copy of the rules.
 */
final readonly class BrainstormChatContext
{
    /** Upload types the Chat composer accepts when document search is sold. */
    private const EMBEDDING_FILE_TYPES = [
        '.pdf', '.json', 'text/*', '.doc', '.docx',
        '.odt', '.xml', '.yml', '.yaml', '.csv',
    ];

    public function __construct(
        private ChatModelDirectory $models,
        private BrainstormFeatureGate $feature,
    ) {
    }

    /**
     * Returns an empty array when the panel must not be offered, so a caller
     * can spread it unconditionally and the layout's `is defined` check does
     * the rest.
     *
     * @return array<string,mixed>
     */
    public function forModule(
        string $module,
        string $title,
        ?WorkspaceEntity $workspace,
    ): array {
        if (!$this->feature->isEnabledFor($workspace)) {
            return [];
        }

        return [
            'brainstorm_module' => $module,
            'brainstorm_title' => $title,
            'chat_services' => $this->models->services($workspace),
            'chat_file_types' => $this->fileTypes($workspace),
        ];
    }

    /** @return list<string> */
    public function fileTypes(?WorkspaceEntity $workspace): array
    {
        return $this->embeddingEnabled($workspace) ? self::EMBEDDING_FILE_TYPES : [];
    }

    private function embeddingEnabled(?WorkspaceEntity $workspace): bool
    {
        return (bool) ($workspace
            ?->getSubscription()
            ?->getPlan()
            ?->getConfig()
            ?->tools['embedding_search'] ?? false);
    }
}
