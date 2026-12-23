<?php

declare(strict_types=1);

namespace Assistant\Application;

use Agent\Infrastructure\ClaudeRelay;
use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentRuntime;
use Ai\Application\Agent\CapabilityProfile;
use Ai\Application\Agent\CapabilityRegistry;
use Ai\Application\InlineAssistService;
use Ai\Application\LlmGateway;
use Ai\Application\VisualGeneratorService;
use Assistant\Infrastructure\DocumentMarkdown;
use Assistant\Infrastructure\DocumentRefused;
use Closure;
use Conversation\Application\Tools\MemoryTool;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Pdf\PdfText;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * SOP Process Studio inside the Enterprise Knowledge Base:
 * - Creates & manages living Standard Operating Procedures (`kb_item.kind = 'sop'`)
 * - Maintains auto-saved working drafts separately from immutable published versions (`kb_item_version`)
 * - Guarantees RAG purity: ONLY the active published version is indexed section-by-section in Qdrant
 * - Powers both Hybrid Chat Interview (unified `AgentRuntime` + SSE streaming + cross-module tools)
 *   and Live Voice WebRTC tools (`LiveSessions`)
 * - Exports publication-ready editorial PDFs (`StudioPdfRenderer`) with Claude-like typography, Brand Kit styling, Mermaid vector diagrams, and clean UTF-8 encoding
 */
final class SopStudio
{
    public const CHAT_MODEL = 'claude-sonnet-5-5';
    private const MAX_CONTENT_BYTES = 512 * 1024;
    private const MAX_HISTORY = 24;
    /** The pictures of an imported document kept: each one becomes a file of the knowledge base. */
    private const MAX_IMPORT_IMAGES = 30;
    private const MUTATING_TOOLS = [
        'update_sop_meta',
        'upsert_sop_section',
        'append_sop_step',
        'replace_sop_document',
        'insert_sop_visual',
        'insert_visual_diagram',
        'edit_slides',
    ];
    private const CONFIRMABLE_CROSS_TOOLS = [
        'create_training_request',
        'build_course',
        'write_quiz',
        'draft_webinar',
    ];

    /** @var array<string,int> The revision the assistant has in front of it, by document. */
    private array $readRevisions = [];

    public function __construct(
        private Connection $db,
        private WorkspaceKnowledge $knowledge,
        private StudioPdfRenderer $studioPdf,
        private MediaStore $store,
        private OrganizationRoles $orgRoles,
        private LlmGateway $llm,
        private AgentRuntime $runtime,
        private CapabilityRegistry $registry,
        private InlineAssistService $inlineAssist,
        private VisualGeneratorService $visualGenerator,
        private MemoryTool $memory,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private SecurityAuditTrail $audit,
        private DocumentMarkdown $documents,
    ) {
    }

    /**
     * Starter SOP templates offered when creating a new process.
     *
     * @return list<array{id: string, name: string, subtitle: string, default_tags: list<string>, markdown: string}>
     */
    public static function templates(): array
    {
        return [
            [
                'id' => 'blank',
                'name' => 'Création libre',
                'subtitle' => 'Page vierge sans trame imposée : rédigez librement ou construisez le process en direct avec l’IA.',
                'default_tags' => ['sop'],
                'markdown' => '',
            ],
            [
                'id' => 'operational',
                'name' => 'SOP Opérationnel',
                'subtitle' => 'Procédure métier standard : objectif, étapes numérotées, contrôles qualité et escalade.',
                'default_tags' => ['sop', 'opérations'],
                'markdown' => <<<'MD'
## Objectif & périmètre

Décrire le résultat attendu de ce process, son déclencheur et les équipes concernées.

## Prérequis & outils

- Accès ou droits nécessaires
- Logiciels / documents requis avant de démarrer

## Étapes détaillées

1. **Étape 1** — Décrire l'action précise et le résultat attendu.
2. **Étape 2** — Préciser les paramètres, validations ou champs obligatoires.

## Points de contrôle qualité

- [ ] Vérifier que toutes les informations obligatoires sont complètes
- [ ] Confirmer l'enregistrement dans l'outil métier

## Cas limites & escalade

Indiquer les erreurs fréquentes, les seuils de validation et qui contacter en cas de blocage.

## Ressources & FAQ

Liens utiles, modèles associés et réponses aux questions récurrentes.
MD,
            ],
            [
                'id' => 'it_tool',
                'name' => 'Procédure IT / Logiciel',
                'subtitle' => 'Mode opératoire sur un outil interne (ERP, CRM, SIRH) avec sécurité et dépannage.',
                'default_tags' => ['sop', 'logiciel', 'it'],
                'markdown' => <<<'MD'
## Contexte & outil concerné

Nom du logiciel, module visé et situation dans laquelle appliquer cette procédure.

## Droits & prérequis techniques

- Profil utilisateur / rôle requis dans l'outil
- Données à préparer avant de lancer la manipulation

## Pas-à-pas opératoire

1. **Connexion & navigation** — Menu ou écran d'entrée.
2. **Saisie & exécution** — Champs à renseigner et options à sélectionner.
3. **Validation** — Confirmation finale et vérification du statut.

## Vérification & sécurité

- [ ] Contrôler la conformité des données saisies
- [ ] Vérifier qu'aucune donnée sensible n'est exposée

## Dépannage & incidents fréquents

Que faire si un message d'erreur apparaît ou si une synchronisation échoue.

## Contacts support

Personne référente, canal d'escalade et délai de prise en charge.
MD,
            ],
            [
                'id' => 'onboarding',
                'name' => 'Onboarding poste',
                'subtitle' => 'Parcours d\'intégration d\'un nouvel arrivant : accès, première semaine et validation.',
                'default_tags' => ['sop', 'onboarding', 'rh'],
                'markdown' => <<<'MD'
## Mission & objectifs 30 / 60 / 90 jours

Rôle du poste et jalons clés des trois premiers mois.

## Outils & comptes à activer

- [ ] Messagerie & accès SSO
- [ ] Outils métier et espaces DemoBox

## Parcours première semaine

1. **Jour 1 — Accueil & installation** — Présentation de l'équipe et prise en main du poste.
2. **Jours 2 à 5 — Premières missions guidées** — Découverte des process essentiels et binômage.

## Rituels & interlocuteurs clés

Réunions récurrentes, référents métier et canaux de communication.

## Checklist de validation

- [ ] Accès vérifiés et fonctionnels
- [ ] Formations obligatoires complétées

## Ressources utiles

Guides internes, organigramme et documentation de référence.
MD,
            ],
            [
                'id' => 'sales_support',
                'name' => 'Script Commercial / Support',
                'subtitle' => 'Trame d\'exécution client : qualification, étapes clés, objections et SLA.',
                'default_tags' => ['sop', 'client', 'support'],
                'markdown' => <<<'MD'
## Contexte & cible client

Type de demande ou profil client couvert par ce process.

## Préparation & qualification

Informations à vérifier dans le CRM / outil de ticketing avant de répondre.

## Étapes détaillées

1. **Prise de contact & diagnostic** — Questions clés à poser pour qualifier le besoin.
2. **Proposition / résolution** — Actions concrètes et éléments de langage.
3. **Clôture & suivi** — Compte-rendu et mise à jour du dossier client.

## Objections & réponses types

Réponses recommandées aux questions ou blocages les plus fréquents.

## Critères de clôture & SLA

Délai cible de réponse, niveau de qualité attendu et traces à consigner.

## Escalade

Cas nécessitant un transfert vers un manager ou un expert technique.
MD,
            ],
        ];
    }

    /**
     * Lists all templates available to the workspace: custom team templates first,
     * followed by the 4 built-in structured templates (excluding `blank` since blank is the default).
     *
     * @return list<array<string,mixed>>
     */
    public function listWorkspaceTemplates(WorkspaceEntity $workspace): array
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT t.id, t.name, t.subtitle, t.default_tags, t.markdown, t.created_by, t.created_at,
                       u.first_name, u.last_name
                FROM kb_sop_template t
                LEFT JOIN `user` u ON u.id = t.created_by
                WHERE t.workspace_id = ?
                ORDER BY t.created_at DESC
            SQL,
            [$wid],
            [ParameterType::BINARY],
        );

        $custom = [];
        foreach ($rows as $row) {
            $tags = [];
            if (is_string($row['default_tags'] ?? null) && $row['default_tags'] !== '') {
                $decoded = json_decode($row['default_tags'], true);
                if (is_array($decoded)) {
                    $tags = array_values(array_filter(array_map('strval', $decoded)));
                }
            }
            $author = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
            $custom[] = [
                'id' => Uuid::fromBytes((string) $row['id'])->toString(),
                'name' => (string) $row['name'],
                'subtitle' => (string) ($row['subtitle'] ?? ''),
                'default_tags' => $tags ?: ['sop'],
                'markdown' => (string) $row['markdown'],
                'is_custom' => true,
                'created_by' => $row['created_by'] ? Uuid::fromBytes((string) $row['created_by'])->toString() : null,
                'created_by_name' => $author !== '' ? $author : null,
                'created_at' => (string) $row['created_at'],
            ];
        }

        $builtins = [];
        foreach (self::templates() as $tpl) {
            if ($tpl['id'] === 'blank') {
                continue;
            }
            $builtins[] = array_merge($tpl, ['is_custom' => false]);
        }

        return array_merge($custom, $builtins);
    }

    /**
     * Saves a reusable custom SOP template shared with the entire workspace team.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createCustomTemplate(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new RuntimeException('Le nom du modèle est requis.');
        }
        $subtitle = mb_substr(trim((string) ($input['subtitle'] ?? '')), 0, 255);
        $markdown = trim((string) ($input['markdown'] ?? ''));
        if ($markdown === '') {
            throw new RuntimeException('Le contenu du modèle ne peut pas être vide.');
        }
        if (strlen($markdown) > self::MAX_CONTENT_BYTES) {
            throw new RuntimeException('Le modèle est trop volumineux (max 512 Ko).');
        }
        $tags = is_array($input['default_tags'] ?? null) && $input['default_tags'] !== []
            ? WorkspaceKnowledge::normalizeTags($input['default_tags'])
            : ['sop'];

        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $wid = $workspace->getId()->getValue()->getBytes();
        $uid = $user->getId()->getValue()->getBytes();

        $this->db->insert('kb_sop_template', [
            'id' => $id->getBytes(),
            'workspace_id' => $wid,
            'name' => $name,
            'subtitle' => $subtitle !== '' ? $subtitle : null,
            'default_tags' => json_encode($tags, JSON_UNESCAPED_UNICODE),
            'markdown' => $markdown,
            'created_by' => $uid,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            ParameterType::BINARY,
            ParameterType::BINARY,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::BINARY,
            ParameterType::STRING,
            ParameterType::STRING,
        ]);

        return [
            'id' => $id->toString(),
            'name' => $name,
            'subtitle' => $subtitle,
            'default_tags' => $tags,
            'markdown' => $markdown,
            'is_custom' => true,
            'created_by' => $user->getId()->getValue()->toString(),
            'created_by_name' => trim($user->getFirstName()->value . ' ' . $user->getLastName()->value),
            'created_at' => $now,
        ];
    }

    /**
     * Deletes a custom workspace SOP template (allowed for its creator or workspace admins/owners).
     */
    public function deleteCustomTemplate(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $templateId,
        string $wsRole,
    ): void {
        if (!Uuid::isValid($templateId)) {
            throw new RuntimeException('Identifiant de modèle invalide.');
        }
        $tid = Uuid::fromString($templateId)->getBytes();
        $wid = $workspace->getId()->getValue()->getBytes();

        $row = $this->db->fetchAssociative(
            'SELECT created_by FROM kb_sop_template WHERE id = ? AND workspace_id = ?',
            [$tid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            throw new RuntimeException('Modèle introuvable.');
        }

        $isAdmin = in_array($wsRole, ['owner', 'admin'], true);
        $isCreator = $row['created_by'] !== null
            && Uuid::fromBytes((string) $row['created_by'])->toString() === $user->getId()->getValue()->toString();

        if (!$isAdmin && !$isCreator) {
            throw new RuntimeException('Seul le créateur du modèle ou un administrateur peut le supprimer.');
        }

        $this->db->delete('kb_sop_template', ['id' => $tid, 'workspace_id' => $wid], [ParameterType::BINARY, ParameterType::BINARY]);
    }

    /**
     * Permanently deletes a SOP process, its versions, comments, access rules,
     * interview history, and indexed RAG vectors.
     */
    public function delete(WorkspaceEntity $workspace, string $itemId): void
    {
        $this->requireSopRow($workspace, $itemId);
        $this->knowledge->deleteItem($workspace, $itemId);
    }

    /**
     * Creates a new SOP draft in the workspace Knowledge Base.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $slides = ($input['layout'] ?? null) === 'slides'
            || (is_array($input['sop_meta'] ?? null) && ($input['sop_meta']['layout'] ?? null) === 'slides');
        $title = mb_substr(trim((string) ($input['title'] ?? '')), 0, 255);
        if ($title === '') {
            $title = $slides ? 'Nouvelle présentation' : 'Nouvelle procédure';
        }
        $templateId = trim((string) ($input['template'] ?? 'blank'));
        $tpl = self::findTemplate($templateId);
        if (Uuid::isValid($templateId)) {
            $customRow = $this->db->fetchAssociative(
                'SELECT id, name, subtitle, default_tags, markdown FROM kb_sop_template WHERE id = ? AND workspace_id = ?',
                [Uuid::fromString($templateId)->getBytes(), $workspace->getId()->getValue()->getBytes()],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            if ($customRow !== false) {
                $tpl = [
                    'id' => $templateId,
                    'name' => (string) $customRow['name'],
                    'subtitle' => (string) ($customRow['subtitle'] ?? ''),
                    'default_tags' => WorkspaceKnowledge::decodeJsonAssoc($customRow['default_tags'] ?? null) ?: ['sop'],
                    'markdown' => (string) $customRow['markdown'],
                ];
            }
        }

        $description = is_string($input['description'] ?? null) && trim($input['description']) !== ''
            ? mb_substr(trim($input['description']), 0, 2000)
            : null;
        $folderId = is_string($input['folder_id'] ?? null) && trim($input['folder_id']) !== ''
            ? trim($input['folder_id'])
            : null;
        $tags = is_array($input['tags'] ?? null) && $input['tags'] !== []
            ? WorkspaceKnowledge::normalizeTags($input['tags'])
            : $tpl['default_tags'];
        $learnerVisible = (bool) ($input['learner_visible'] ?? false);

        $sopMeta = self::normalizeMeta(array_merge([
            'template' => $tpl['id'],
            'owner' => trim($user->getFirstName()->value . ' ' . $user->getLastName()->value),
            'roles' => '',
            'tools' => '',
            'frequency' => '',
            'sla' => '',
            'objective' => $description ?? '',
        ], is_array($input['sop_meta'] ?? null) ? $input['sop_meta'] : [], $slides ? ['layout' => 'slides'] : []));

        $draftMarkdown = is_string($input['content_markdown'] ?? null) && trim($input['content_markdown']) !== ''
            ? trim($input['content_markdown'])
            : $tpl['markdown'];
        [$draftMarkdown, $draftDeck] = SlideDeck::split($draftMarkdown);
        if ($draftDeck !== null && !SlideDeck::isValid($draftDeck)) {
            $draftDeck = null;
        }

        $wid = $workspace->getId()->getValue()->getBytes();
        $folderBytes = $folderId !== null && Uuid::isValid($folderId) ? Uuid::fromString($folderId)->getBytes() : null;
        if ($folderBytes !== null) {
            $exists = $this->db->fetchOne('SELECT 1 FROM kb_folder WHERE id = ? AND workspace_id = ?', [$folderBytes, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
            if (!$exists) {
                $folderBytes = null;
            }
        }

        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->db->insert('kb_item', [
            'id' => $id->getBytes(),
            'workspace_id' => $wid,
            'folder_id' => $folderBytes,
            'created_by' => $user->getId()->getValue()->getBytes(),
            'kind' => 'sop',
            'title' => $title,
            'description' => $description,
            'mime_type' => 'text/markdown',
            'size_bytes' => strlen($draftMarkdown) + strlen((string) $draftDeck),
            'extracted_text' => '',
            'draft_text' => $draftMarkdown,
            'draft_deck' => $draftDeck,
            'tags' => json_encode($tags, JSON_UNESCAPED_UNICODE),
            'sop_meta' => json_encode($sopMeta, JSON_UNESCAPED_UNICODE),
            'rag_status' => 'ready',
            'chunk_count' => 0,
            'published_version' => 0,
            'active' => 1,
            'pinned' => 0,
            'learner_visible' => $learnerVisible ? 1 : 0,
            'draft_rev' => 1,
            'draft_updated_by' => $sopMeta['owner'] ?: null,
            'content_hash' => hash('sha256', $draftMarkdown),
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'folder_id' => ParameterType::BINARY,
            'created_by' => ParameterType::BINARY,
        ]);

        if (is_array($input['access_rules'] ?? null) && $input['access_rules'] !== []) {
            $this->orgRoles->replaceSopAccess($workspace, $id->toString(), $input['access_rules']);
        }

        // Seed the interviewer's welcoming opening message so the creator can immediately speak or type.
        $greeting = sprintf(
            "Bonjour ! Je suis prêt à rédiger le process **« %s »** avec vous en direct. "
            . "Lancez le micro ou répondez ici : quel est l'objectif précis de ce process, qui l'exécute et qu'est-ce qui le déclenche ?",
            $title,
        );
        $this->appendMessage($workspace, $id->toString(), 'assistant', $greeting, null, null);

        return $this->get($workspace, $id->toString());
    }

    /**
     * A Word file or a PDF read as the Markdown of this SOP, its pictures stored in the knowledge base. Nothing is
     * written in the SOP: the editor places what comes back, as it does for a Markdown file. A scan, a PDF kept by
     * a password, a file too heavy or of another format is refused (`DocumentRefused`), and nothing is stored.
     *
     * @return array{markdown: string, title: string, images: int, images_dropped: int}
     */
    public function importDocument(WorkspaceEntity $workspace, UserEntity $user, string $itemId, UploadedFileInterface $file): array
    {
        $this->requireSopRow($workspace, $itemId);
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException("Le fichier n'a pas pu être envoyé.");
        }
        if ((int) $file->getSize() > WorkspaceKnowledge::MAX_FILE_BYTES) {
            throw DocumentRefused::tooLarge();
        }
        $name = trim((string) ($file->getClientFilename() ?: 'document'));
        $title = trim(pathinfo($name, PATHINFO_FILENAME)) ?: 'Document';
        $tmp = (string) tempnam(sys_get_temp_dir(), 'sop_doc_');
        try {
            $file->moveTo($tmp);
            if (filesize($tmp) > WorkspaceKnowledge::MAX_FILE_BYTES) {
                throw DocumentRefused::tooLarge();
            }
            // The file is what its first bytes say, whatever its name.
            $head = (string) file_get_contents($tmp, false, null, 0, 1024);
            $read = match (true) {
                str_starts_with($head, "PK\x03\x04") => $this->documents->docx($tmp),
                str_contains($head, '%PDF-') => $this->documents->pdf($tmp),
                $head === '' => throw DocumentRefused::unreadable(),
                default => throw DocumentRefused::format(),
            };
        } finally {
            @unlink($tmp);
        }
        if (strlen($read['markdown']) > self::MAX_CONTENT_BYTES) {
            throw DocumentRefused::tooLong();
        }

        $urls = [];
        foreach (array_slice($read['images'], 0, self::MAX_IMPORT_IMAGES) as $n => $image) {
            $stream = new Stream('php://temp', 'wb+');
            $stream->write($image['bytes']);
            $stream->rewind();
            try {
                $stored = $this->knowledge->uploadFile($workspace, $user, new UploadedFile($stream, strlen($image['bytes']), UPLOAD_ERR_OK, $image['name']), null, sprintf('%s — image %d', $title, $n + 1));
                $urls[$n] = (string) ($stored['file_url'] ?? '');
            } catch (RuntimeException) {
                // A picture of a kind the knowledge base does not keep (EMF, TIFF…): the text comes without it.
            }
        }
        $urls = array_filter($urls);
        $markdown = (string) preg_replace_callback(
            '/!\[([^\]]*)\]\(sop-image:(\d+)\)/',
            static fn(array $m): string => isset($urls[(int) $m[2]]) ? "![{$m[1]}]({$urls[(int) $m[2]]})" : '',
            $read['markdown'],
        );

        return [
            'markdown' => trim((string) preg_replace("/\n{3,}/", "\n\n", $markdown)),
            'title' => $title,
            'images' => count($urls),
            'images_dropped' => count($read['images']) - count($urls),
        ];
    }

    /**
     * Loads the complete SOP Studio state: item, draft, published text, version history, and interview thread.
     * `$light` leaves out the history and the thread, which an automatic save does not change.
     *
     * @return array<string,mixed>
     */
    public function get(
        WorkspaceEntity $workspace,
        string $itemId,
        bool $isCreator = true,
        string $access = 'manage',
        ?UserEntity $learner = null,
        bool $light = false,
    ): array {
        $row = $this->requireSopRow($workspace, $itemId);
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();

        $readerOnly = !$isCreator && $access === 'read';
        $item = $this->knowledge->getItem($workspace, $itemId, $isCreator ? null : $learner, $this->orgRoles);
        if (!$isCreator) {
            $item['chunks'] = [];
        }
        $publishedMarkdown = SlideDeck::join(PdfText::decodeEntities((string) ($row['extracted_text'] ?? '')), $row['published_deck'] ?? null);
        $rawDraft = $row['draft_text'] === null
            ? $publishedMarkdown
            : SlideDeck::join(PdfText::decodeEntities((string) $row['draft_text']), $row['draft_deck'] ?? null);
        // Read-only learners see ONLY the published version (falling back to draft only if explicitly shared pre-publish with empty extracted_text).
        $draftMarkdown = $readerOnly && trim($publishedMarkdown) !== '' ? $publishedMarkdown : $rawDraft;
        $publishedVersion = (int) ($row['published_version'] ?? 0);
        $hasUnpublished = $readerOnly ? false : ($publishedVersion === 0 || trim($rawDraft) !== trim($publishedMarkdown));

        $versions = $isCreator && !$light ? $this->db->fetchAllAssociative(
            'SELECT v.id, v.version_number, v.status, v.title, v.content_markdown, v.deck, v.sop_meta, v.changelog, v.source, v.created_at,'
            . ' u.first_name, u.last_name'
            . ' FROM kb_item_version v LEFT JOIN user u ON u.id = v.created_by'
            . ' WHERE v.item_id = ? AND v.workspace_id = ? ORDER BY v.version_number DESC LIMIT 50',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) : [];

        $messages = $isCreator && !$light ? $this->db->fetchAllAssociative(
            'SELECT id, role, content, ops_json, created_at FROM kb_sop_message'
            . ' WHERE item_id = ? AND workspace_id = ? ORDER BY created_at ASC, id ASC LIMIT 120',
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        ) : [];

        $meta = WorkspaceKnowledge::decodeJsonAssoc($row['sop_meta'] ?? null);

        $state = [
            'item' => $item,
            'id' => $itemId,
            'title' => PdfText::cleanPlain((string) $row['title']),
            'description' => $row['description'] === null ? null : PdfText::cleanPlain((string) $row['description']),
            'folder_id' => $row['folder_id'] === null ? null : Uuid::fromBytes($row['folder_id'])->toString(),
            'tags' => WorkspaceKnowledge::decodeJsonAssoc($row['tags'] ?? null),
            'sop_meta' => self::normalizeMeta($readerOnly ? WorkspaceKnowledge::readerMeta($meta) : $meta),
            'draft_markdown' => $draftMarkdown,
            'published_markdown' => $publishedMarkdown,
            'published_version' => $publishedVersion,
            'has_unpublished_changes' => $hasUnpublished,
            'draft_rev' => (int) ($row['draft_rev'] ?? 1),
            'draft_updated_by' => $row['draft_updated_by'] !== null ? (string) $row['draft_updated_by'] : null,
            'access_rules' => $isCreator ? $this->orgRoles->listSopAccess($workspace, $itemId) : [],
            'learner_visible' => (bool) ($row['learner_visible'] ?? false),
            'active' => (bool) ($row['active'] ?? true),
            'pinned' => (bool) ($row['pinned'] ?? false),
            'rag_status' => (string) $row['rag_status'],
            'chunk_count' => $isCreator ? (int) ($row['chunk_count'] ?? 0) : 0,
            'versions' => array_map(static fn(array $v): array => [
                'id' => Uuid::fromBytes($v['id'])->toString(),
                'version_number' => (int) $v['version_number'],
                'status' => (string) $v['status'],
                'title' => PdfText::cleanPlain((string) $v['title']),
                'content_markdown' => SlideDeck::join(PdfText::decodeEntities((string) $v['content_markdown']), $v['deck'] ?? null),
                'sop_meta' => self::normalizeMeta(WorkspaceKnowledge::decodeJsonAssoc($v['sop_meta'] ?? null)),
                'changelog' => $v['changelog'] === null ? null : (string) $v['changelog'],
                'source' => (string) $v['source'],
                'author_name' => trim(($v['first_name'] ?? '') . ' ' . ($v['last_name'] ?? '')) ?: null,
                'created_at' => (string) $v['created_at'],
            ], $versions),
            'messages' => array_map(static fn(array $m): array => [
                'id' => Uuid::fromBytes($m['id'])->toString(),
                'role' => (string) $m['role'],
                'content' => (string) $m['content'],
                'ops' => WorkspaceKnowledge::decodeJsonAssoc($m['ops_json'] ?? null),
                'created_at' => (string) $m['created_at'],
            ], $messages),
            'templates' => $isCreator ? self::templates() : [],
        ];
        if ($light) {
            // Left out, not empty: the editor keeps the ones it has.
            unset($state['versions'], $state['messages'], $state['templates']);
        }

        return $state;
    }

    /**
     * Auto-saves the working draft & metadata WITHOUT polluting Qdrant (RAG stays synced to the published version).
     *
     * The draft moves by one revision at a time: of two saves that read the same one, the second is refused when it
     * says what it starts from (`base_rev`), and starts again from the new one when it does not.
     *
     * `draft_markdown` without a design leaves the one of the slides as it is (`draft_deck: null` removes it).
     *
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    public function saveDraft(WorkspaceEntity $workspace, UserEntity $user, string $itemId, array $patch, bool $light = false, int $attempts = 5): array
    {
        $row = $this->requireSopRow($workspace, $itemId);
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();

        $currentRev = (int) ($row['draft_rev'] ?? 1);
        if (isset($patch['base_rev']) && is_numeric($patch['base_rev']) && empty($patch['force'])) {
            $baseRev = (int) $patch['base_rev'];
            if ($baseRev > 0 && $baseRev < $currentRev) {
                return $this->conflict($workspace, $itemId, $row);
            }
        }

        $editorName = trim($user->getFirstName()->value . ' ' . $user->getLastName()->value);
        if ($editorName === '') {
            $editorName = (string) $user->getEmail()->value;
        }

        $updates = [
            'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
            'draft_rev' => $currentRev + 1,
            'draft_updated_by' => $editorName,
        ];
        $types = [];

        if (array_key_exists('title', $patch)) {
            $title = mb_substr(PdfText::cleanPlain((string) $patch['title']), 0, 255);
            if ($title !== '') {
                $updates['title'] = $title;
            }
        }
        if (array_key_exists('description', $patch)) {
            $desc = PdfText::cleanPlain((string) ($patch['description'] ?? ''));
            $updates['description'] = $desc !== '' ? mb_substr($desc, 0, 2000) : null;
        }
        if (array_key_exists('folder_id', $patch)) {
            $fid = null;
            if (is_string($patch['folder_id']) && Uuid::isValid($patch['folder_id'])) {
                $candidateBin = Uuid::fromString($patch['folder_id'])->getBytes();
                $existsInWs = $this->db->fetchOne(
                    'SELECT 1 FROM kb_folder WHERE id = ? AND workspace_id = ?',
                    [$candidateBin, $wid],
                    [ParameterType::BINARY, ParameterType::BINARY],
                );
                if ($existsInWs !== false) {
                    $fid = $candidateBin;
                }
            }
            $updates['folder_id'] = $fid;
            $types['folder_id'] = ParameterType::BINARY;
        }
        if (array_key_exists('tags', $patch) && is_array($patch['tags'])) {
            $updates['tags'] = json_encode(WorkspaceKnowledge::normalizeTags($patch['tags']), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('pinned', $patch)) {
            $updates['pinned'] = $patch['pinned'] ? 1 : 0;
        }
        if (array_key_exists('learner_visible', $patch)) {
            $updates['learner_visible'] = $patch['learner_visible'] ? 1 : 0;
        }
        if (array_key_exists('sop_meta', $patch) && is_array($patch['sop_meta'])) {
            $merged = self::normalizeMeta(array_merge(
                WorkspaceKnowledge::decodeJsonAssoc($row['sop_meta'] ?? null),
                $patch['sop_meta'],
            ));
            $updates['sop_meta'] = json_encode($merged, JSON_UNESCAPED_UNICODE);
            if (!array_key_exists('description', $updates) && ($merged['objective'] ?? '') !== '') {
                $updates['description'] = mb_substr((string) $merged['objective'], 0, 2000);
            }
        }
        if (array_key_exists('draft_markdown', $patch) || array_key_exists('content_markdown', $patch)) {
            // The entities are those of the text: decoded in the design, a quote would close a string of its JSON.
            [$md, $deck] = SlideDeck::split((string) ($patch['draft_markdown'] ?? $patch['content_markdown'] ?? ''));
            $md = PdfText::decodeEntities($md);
            if ($deck !== null && SlideDeck::isValid($deck)) {
                $updates['draft_deck'] = $deck;
            } elseif (trim($md) === '' || (array_key_exists('draft_deck', $patch) && $patch['draft_deck'] === null)) {
                $updates['draft_deck'] = null;
            }
            $size = strlen($md) + strlen((string) (array_key_exists('draft_deck', $updates) ? $updates['draft_deck'] : ($row['draft_deck'] ?? '')));
            if ($size > self::MAX_CONTENT_BYTES) {
                throw new RuntimeException('Le document SOP dépasse la limite de 512 Ko.');
            }
            $updates['draft_text'] = $md;
            $updates['size_bytes'] = $size;
        }

        $saved = $this->db->update(
            'kb_item',
            $updates,
            ['id' => $iid, 'workspace_id' => $wid, 'draft_rev' => $currentRev],
            $types + ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'draft_rev' => ParameterType::INTEGER],
        );
        if ($saved === 0) {
            // Someone saved between the reading and the writing.
            if (isset($patch['base_rev']) && empty($patch['force'])) {
                return $this->conflict($workspace, $itemId, $this->requireSopRow($workspace, $itemId));
            }
            if ($attempts <= 1) {
                throw new RuntimeException("Le document est modifié par quelqu'un d'autre en ce moment. Réessayez dans un instant.");
            }

            return $this->saveDraft($workspace, $user, $itemId, $patch, $light, $attempts - 1);
        }

        return $this->get($workspace, $itemId, light: $light);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function conflict(WorkspaceEntity $workspace, string $itemId, array $row): array
    {
        return [
            'conflict' => true,
            'server_rev' => (int) ($row['draft_rev'] ?? 1),
            'draft_updated_by' => $row['draft_updated_by'] !== null ? (string) $row['draft_updated_by'] : null,
            'sop' => $this->get($workspace, $itemId),
        ];
    }

    /**
     * Lists all active SOPs accessible to a given workspace member (published learner-visible SOPs,
     * SOPs shared via @roles/teams/members/organization, and the member's own drafts). None for a
     * non-member (`$workspaceRole` null, e.g. a marketplace buyer).
     *
     * @return list<array<string,mixed>>
     */
    public function listAccessibleSops(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?string $workspaceRole,
        bool $learnerPortal = false,
    ): array {
        if ($workspaceRole === null || trim($workspaceRole) === '') {
            return [];
        }
        $wid = $workspace->getId()->getValue()->getBytes();
        $meBytes = $user->getId()->getValue()->getBytes();
        $isCreator = in_array($workspaceRole, ['owner', 'admin', 'creator'], true);
        $previewCol = $learnerPortal
            ? " LEFT(COALESCE(i.extracted_text, ''), 900) AS preview_source,"
            : " LEFT(COALESCE(NULLIF(i.draft_text, ''), i.extracted_text, ''), 900) AS preview_source,";
        $rows = $this->db->fetchAllAssociative(
            "SELECT i.id, i.created_by, i.title, i.description, i.tags, i.sop_meta, i.published_version, i.learner_visible, i.synced_at, i.updated_at,"
            . $previewCol
            . ' f.name AS folder_name'
            . ' FROM kb_item i LEFT JOIN kb_folder f ON f.id = i.folder_id AND f.workspace_id = i.workspace_id'
            . " WHERE i.workspace_id = ? AND i.kind = 'sop' AND i.active = 1"
            . ' ORDER BY i.pinned DESC, i.updated_at DESC LIMIT 150',
            [$wid],
            [ParameterType::BINARY],
        );

        // When a creator/admin previews the Learner space (`/app/sops`), show only items actually
        // shared with the organization or explicitly granted via access rules — never private drafts.
        $sharedSet = [];
        if ($learnerPortal && $isCreator && $rows !== []) {
            $sharedBins = $this->db->fetchFirstColumn(
                'SELECT DISTINCT kb_item_id FROM kb_sop_access WHERE workspace_id = ?',
                [$wid],
                [ParameterType::BINARY],
            );
            foreach ($sharedBins as $bin) {
                if (is_string($bin) && strlen($bin) === 16) {
                    $sharedSet[Uuid::fromBytes($bin)->toString()] = true;
                }
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $id = Uuid::fromBytes($r['id'])->toString();
            $isPublishedOrg = (bool) ($r['learner_visible'] ?? false) && (int) ($r['published_version'] ?? 0) > 0;
            if ($learnerPortal && $isCreator && !$isPublishedOrg && !isset($sharedSet[$id])) {
                continue;
            }
            $access = $this->orgRoles->resolveSopAccess(
                $workspace,
                $user,
                $id,
                $workspaceRole,
                is_string($r['created_by'] ?? null) ? $r['created_by'] : null,
                (bool) ($r['learner_visible'] ?? false),
                (int) ($r['published_version'] ?? 0),
            );
            if ($access === 'none') {
                continue;
            }
            $rawPreview = (string) ($r['preview_source'] ?? '');
            $cleanMd = (string) preg_replace('/```[\s\S]*?```/', '', $rawPreview);
            $previewLines = [];
            foreach (preg_split('/\r?\n/', $cleanMd) ?: [] as $rawLine) {
                $line = trim($rawLine);
                if ($line === '' || str_starts_with($line, '---') || str_starts_with($line, '![')) {
                    continue;
                }
                $isHeading = (bool) preg_match('/^#{1,3}\s+/', $line);
                $text = trim((string) preg_replace('/^#{1,6}\s+|^[-*+]\s+\[[ xX]\]\s+|^[-*+]\s+|^\d+\.\s+/', '', $line));
                $text = html_entity_decode(trim((string) preg_replace('/[*_`~]+/', '', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($text === '') {
                    continue;
                }
                $previewLines[] = [
                    'heading' => $isHeading,
                    'text' => mb_substr($text, 0, 140),
                ];
                if (count($previewLines) >= 4) {
                    break;
                }
            }
            $isMine = is_string($r['created_by'] ?? null) && $r['created_by'] === $meBytes;
            $out[] = [
                'id' => $id,
                'title' => (string) $r['title'],
                'description' => $r['description'] === null ? null : (string) $r['description'],
                'folder_name' => $r['folder_name'] === null ? null : (string) $r['folder_name'],
                'tags' => WorkspaceKnowledge::decodeJsonAssoc($r['tags'] ?? null),
                'sop_meta' => self::normalizeMeta(WorkspaceKnowledge::readerMeta(WorkspaceKnowledge::decodeJsonAssoc($r['sop_meta'] ?? null))),
                'published_version' => (int) ($r['published_version'] ?? 0),
                'learner_visible' => (bool) ($r['learner_visible'] ?? false),
                'is_mine' => $isMine,
                'preview_lines' => $previewLines,
                'my_access' => $access,
                'updated_at' => (string) ($r['synced_at'] ?: $r['updated_at']),
            ];
        }

        return $out;
    }

    /**
     * Resolves a user's effective permission level on a SOP (`manage` | `edit` | `read` | `none`).
     */
    public function accessFor(WorkspaceEntity $workspace, UserEntity $user, string $itemId, string $workspaceRole): string
    {
        $row = $this->requireSopRow($workspace, $itemId);

        return $this->orgRoles->resolveSopAccess(
            $workspace,
            $user,
            $itemId,
            $workspaceRole,
            is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
            (bool) ($row['learner_visible'] ?? false),
            (int) ($row['published_version'] ?? 0),
        );
    }

    /**
     * Checks whether a learner is allowed to view a workspace SOP capture file (only if referenced
     * in at least one active SOP that this learner can actually access).
     */
    public function canLearnerReadCapture(WorkspaceEntity $workspace, UserEntity $user, string $captureFilename): bool
    {
        $wid = $workspace->getId()->getValue()->getBytes();
        $like = '%' . addcslashes($captureFilename, '%_\\') . '%';
        $rows = $this->db->fetchAllAssociative(
            "SELECT id, created_by, learner_visible, published_version FROM kb_item"
            . " WHERE workspace_id = ? AND kind = 'sop' AND active = 1"
            . " AND (extracted_text LIKE ? OR draft_text LIKE ?)",
            [$wid, $like, $like],
            [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
        );
        foreach ($rows as $row) {
            $id = Uuid::fromBytes((string) $row['id'])->toString();
            $acc = $this->orgRoles->resolveSopAccess(
                $workspace,
                $user,
                $id,
                'learner',
                is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
                (bool) ($row['learner_visible'] ?? false),
                (int) ($row['published_version'] ?? 0),
            );
            if ($acc !== 'none') {
                return true;
            }
        }

        return false;
    }

    /**
     * Updates the organization access rules for a SOP.
     *
     * @param list<array<string,mixed>> $rules
     * @return list<array<string,mixed>>
     */
    public function updateAccess(WorkspaceEntity $workspace, string $itemId, array $rules): array
    {
        $this->requireSopRow($workspace, $itemId);

        return $this->orgRoles->replaceSopAccess($workspace, $itemId, $rules);
    }

    /**
     * Lightweight collaborative sync & live presence heartbeat.
     *
     * @return array<string,mixed>
     */
    public function sync(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        int $sinceRev = 0,
        string $mode = 'read',
        bool $isCreator = true,
        string $access = 'manage',
    ): array {
        $row = $this->requireSopRow($workspace, $itemId);
        $presence = $this->orgRoles->touchPresence($itemId, $user, $mode);
        $rev = (int) ($row['draft_rev'] ?? 1);
        $changed = $sinceRev > 0 && $rev > $sinceRev;

        $payload = [
            'draft_rev' => $rev,
            'draft_updated_by' => $row['draft_updated_by'] !== null ? (string) $row['draft_updated_by'] : null,
            'presence' => $presence,
            'changed' => $changed,
        ];
        if ($changed) {
            $payload['sop'] = $this->get($workspace, $itemId, $isCreator, $access, $user);
        }

        return $payload;
    }

    /**
     * Publishes the current working draft as a new immutable version (`v1`, `v2`, ...)
     * and indexes ONLY this active published version section-by-section in Qdrant + SQL.
     *
     * @return array<string,mixed>
     */
    public function publish(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        ?string $changelog = null,
        string $source = 'manual',
    ): array {
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();

        $row = $this->db->transactional(function () use ($workspace, $user, $itemId, $changelog, $source, $wid, $iid): array {
            // Read and published in one go: a save made meanwhile waits, and is a draft of the next version.
            $this->db->executeQuery('SELECT id FROM kb_item WHERE id = ? AND workspace_id = ? FOR UPDATE', [$iid, $wid], [ParameterType::BINARY, ParameterType::BINARY]);
            $row = $this->requireSopRow($workspace, $itemId);

            $draft = trim(PdfText::decodeEntities((string) ($row['draft_text'] ?? '')));
            $deck = $row['draft_deck'] ?? null;
            if ($draft === '' && $deck === null) {
                throw new RuntimeException('Le brouillon du SOP est vide : rédigez au moins une section avant de publier.');
            }

            $maxVer = (int) $this->db->fetchOne(
                'SELECT COALESCE(MAX(version_number), 0) FROM kb_item_version WHERE item_id = ? AND workspace_id = ?',
                [$iid, $wid],
                [ParameterType::BINARY, ParameterType::BINARY],
            );
            $nextVer = $maxVer + 1;
            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            $cleanLog = $changelog !== null && trim($changelog) !== ''
                ? mb_substr(trim($changelog), 0, 500)
                : ($nextVer === 1 ? 'Version initiale publiée' : "Mise à jour v{$nextVer}");
            $cleanSource = in_array($source, ['live_interview', 'chat_refine', 'manual', 'restore'], true) ? $source : 'manual';

            // Mark all older versions archived so exactly one version is `published`.
            $this->db->executeStatement(
                "UPDATE kb_item_version SET status = 'archived' WHERE item_id = ? AND workspace_id = ? AND status = 'published'",
                [$iid, $wid],
                [ParameterType::BINARY, ParameterType::BINARY],
            );

            $verId = Uuid::uuid7();
            $this->db->insert('kb_item_version', [
                'id' => $verId->getBytes(),
                'workspace_id' => $wid,
                'item_id' => $iid,
                'version_number' => $nextVer,
                'status' => 'published',
                'title' => (string) $row['title'],
                'content_markdown' => $draft,
                'deck' => $deck,
                'sop_meta' => $row['sop_meta'],
                'changelog' => $cleanLog,
                'source' => $cleanSource,
                'created_by' => $user->getId()->getValue()->getBytes(),
                'created_at' => $now,
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'item_id' => ParameterType::BINARY,
                'created_by' => ParameterType::BINARY,
            ]);

            // Promote published Markdown into `extracted_text` and trigger section-level RAG indexing.
            $this->db->update('kb_item', [
                'extracted_text' => $draft,
                'published_deck' => $deck,
                'draft_text' => $draft,
                'size_bytes' => strlen($draft) + strlen((string) $deck),
                'published_version' => $nextVer,
                'content_hash' => hash('sha256', $draft . $deck),
                'rag_status' => 'pending',
                'synced_at' => $now,
                'updated_at' => $now,
            ], ['id' => $iid, 'workspace_id' => $wid], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);

            return $row;
        });

        if ((bool) $row['active']) {
            $this->knowledge->reindexPublicItem($workspace, $itemId);
        }

        return $this->get($workspace, $itemId);
    }

    /**
     * Restores an earlier version into the working draft (optionally publishing immediately as v(N+1)).
     *
     * @return array<string,mixed>
     */
    public function restoreVersion(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        int $versionNumber,
        bool $publishImmediately = false,
    ): array {
        $this->requireSopRow($workspace, $itemId);
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();

        $ver = $this->db->fetchAssociative(
            'SELECT title, content_markdown, deck, sop_meta FROM kb_item_version WHERE item_id = ? AND workspace_id = ? AND version_number = ?',
            [$iid, $wid, $versionNumber],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
        );
        if (!$ver) {
            throw new RuntimeException("Version v{$versionNumber} introuvable.");
        }

        $this->saveDraft($workspace, $user, $itemId, [
            'title' => (string) $ver['title'],
            'draft_markdown' => SlideDeck::join((string) $ver['content_markdown'], $ver['deck'] ?? null),
            // A version without slides comes back without the design of today.
            'draft_deck' => null,
            'sop_meta' => WorkspaceKnowledge::decodeJsonAssoc($ver['sop_meta'] ?? null),
        ]);

        if ($publishImmediately) {
            return $this->publish($workspace, $user, $itemId, "Restauré depuis la v{$versionNumber}", 'restore');
        }

        return $this->get($workspace, $itemId);
    }

    /**
     * Renders a publication-ready Claude-editorial PDF of the SOP (working draft or a specific published version)
     * using the unified DemoBox Chromium Studio PDF engine (with real vector Mermaid diagrams & Brand Kit accent).
     *
     * @return array{filename: string, bytes: string}
     */
    public function exportPdf(
        WorkspaceEntity $workspace,
        string $itemId,
        ?int $versionNumber = null,
        bool $publishedOnly = false,
    ): array {
        $sop = $this->get($workspace, $itemId);
        $title = PdfText::cleanPlain((string) $sop['title']);
        $publishedMd = (string) ($sop['published_markdown'] ?? '');
        $markdown = ($publishedOnly && trim($publishedMd) !== '') ? $publishedMd : (string) $sop['draft_markdown'];
        $meta = is_array($sop['sop_meta']) ? $sop['sop_meta'] : [];
        $tags = is_array($sop['tags'] ?? null) ? array_values(array_filter(array_map('strval', $sop['tags']))) : [];
        $publishedVersion = (int) ($sop['published_version'] ?? 0);
        $hasUnpublished = $publishedOnly ? false : (bool) ($sop['has_unpublished_changes'] ?? true);
        $verLabel = $publishedVersion > 0 ? 'v' . $publishedVersion : 'Brouillon';
        $isPublished = $publishedVersion > 0 && !$hasUnpublished;

        if (!$publishedOnly && $versionNumber !== null && $versionNumber > 0) {
            foreach ($sop['versions'] as $v) {
                if ((int) $v['version_number'] === $versionNumber) {
                    $title = PdfText::cleanPlain((string) $v['title']);
                    $markdown = (string) $v['content_markdown'];
                    $meta = is_array($v['sop_meta']) ? $v['sop_meta'] : $meta;
                    $verLabel = 'v' . $versionNumber;
                    $isPublished = true;
                    break;
                }
            }
        }

        $workspaceId = (string) $workspace->getId();
        $widBytes = $workspace->getId()->getValue()->getBytes();
        $imageResolver = function (string $url) use ($workspaceId, $widBytes): ?string {
            $path = parse_url($url, PHP_URL_PATH);
            if (!is_string($path) || $path === '') {
                return null;
            }
            // 1. Live SOP captures: /api/workspaces/{wid}/knowledge/captures/{safe}.png
            if (preg_match('#^/api/workspaces/([^/]+)/knowledge/captures/([a-f0-9]{12}_cap_[a-z0-9_-]{1,64}\.png)$#i', $path, $m) === 1) {
                if (strtolower($m[1]) !== strtolower($workspaceId)) {
                    return null;
                }
                $key = sprintf('workspaces/%s/captures/%s', $workspaceId, strtolower($m[2]));
                try {
                    $bytes = $this->store->read($key);
                    if ($bytes !== '') {
                        return 'data:image/png;base64,' . base64_encode($bytes);
                    }
                } catch (Throwable) {
                    return null;
                }
            }
            // 2. Knowledge Base image assets: /api/workspaces/{wid}/knowledge/{kid}/file
            if (preg_match('#^/api/workspaces/([^/]+)/knowledge/([0-9a-f-]{36})/file$#i', $path, $m) === 1) {
                if (strtolower($m[1]) !== strtolower($workspaceId) || !Uuid::isValid($m[2])) {
                    return null;
                }
                $row = $this->db->fetchAssociative(
                    'SELECT storage_key, mime_type FROM kb_item WHERE id = ? AND workspace_id = ?',
                    [Uuid::fromString($m[2])->getBytes(), $widBytes],
                    [ParameterType::BINARY, ParameterType::BINARY],
                );
                if (is_array($row) && is_string($row['storage_key'] ?? null) && $row['storage_key'] !== '') {
                    $mime = strtolower((string) ($row['mime_type'] ?? ''));
                    if (in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
                        try {
                            $bytes = $this->store->read($row['storage_key']);
                            if ($bytes !== '') {
                                return 'data:' . $mime . ';base64,' . base64_encode($bytes);
                            }
                        } catch (Throwable) {
                            return null;
                        }
                    }
                }
            }

            return null;
        };

        $bytes = $this->studioPdf->renderSop(
            $workspace,
            $title,
            $markdown,
            $meta,
            $tags,
            $verLabel,
            $isPublished,
            $imageResolver,
        );

        $slug = preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: 'sop') ?: 'sop';
        $slug = trim(strtolower($slug), '-');

        return [
            'filename' => sprintf('sop-%s-%s.pdf', $slug ?: 'process', strtolower($verLabel)),
            'bytes' => $bytes,
        ];
    }

    /**
     * Tool definitions shared between Claude Chat Interview (`interviewTurn`)
     * and OpenAI GPT-Live WebRTC (`LiveSessions::openSopInterview`).
     *
     * @return list<array<string,mixed>>
     */
    public static function toolDefinitions(): array
    {
        return [
            [
                'name' => 'update_sop_meta',
                'description' => 'Met à jour le titre, l\'objectif, les métadonnées structurées (propriétaire, rôles, outils, fréquence, SLA) et les tags du SOP en direct dans l\'éditeur.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Titre clair et actionnable du process SOP.'],
                        'objective' => ['type' => 'string', 'description' => 'Résumé court de l\'objectif du process (1-2 phrases).'],
                        'owner' => ['type' => 'string', 'description' => 'Responsable / propriétaire du process.'],
                        'roles' => ['type' => 'string', 'description' => 'Équipes ou rôles concernés (ex. "Équipe Compta, Managers").'],
                        'tools' => ['type' => 'string', 'description' => 'Logiciels ou outils utilisés (ex. "Odoo, Slack, Drive").'],
                        'frequency' => ['type' => 'string', 'description' => 'Fréquence d\'exécution (ex. "Quotidien", "À chaque facture").'],
                        'sla' => ['type' => 'string', 'description' => 'Délai cible / SLA (ex. "Sous 24h ouvrées").'],
                        'tags' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Mots-clés courts pour classer le SOP.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'upsert_sop_section',
                'description' => 'Crée ou met à jour une section `## Titre` précise du document SOP en direct devant l\'utilisateur. Utilise cet outil dès que l\'utilisateur fournit des informations concrètes.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'heading' => ['type' => 'string', 'description' => 'Titre exact de la section H2 (ex. "Objectif & périmètre", "Prérequis & outils", "Étapes détaillées", "Points de contrôle qualité", "Cas limites & escalade").'],
                        'body_markdown' => ['type' => 'string', 'description' => 'Contenu Markdown propre de la section (sans répéter le titre ##). Utilise des listes numérotées, checkboxes `- [ ]`, gras et tableaux Markdown si pertinent.'],
                    ],
                    'required' => ['heading', 'body_markdown'],
                ],
            ],
            [
                'name' => 'append_sop_step',
                'description' => 'Ajoute une nouvelle étape numérotée dans la section des étapes du SOP.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'step_title' => ['type' => 'string', 'description' => 'Titre court de l\'étape (ex. "Vérifier le bon de commande").'],
                        'details' => ['type' => 'string', 'description' => 'Instructions détaillées, clics, règles métier ou point d\'attention de cette étape.'],
                        'section_heading' => ['type' => 'string', 'description' => 'Optionnel : titre de la section d\'étapes ciblée (par défaut la section d\'étapes existante).'],
                    ],
                    'required' => ['step_title', 'details'],
                ],
            ],
            [
                'name' => 'replace_sop_document',
                'description' => 'Remplace tout le document Markdown du SOP pour une refonte globale, un peaufinage complet ou une réorganisation majeure.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'content_markdown' => ['type' => 'string', 'description' => 'Document SOP complet et structuré en Markdown (sections ##).'],
                    ],
                    'required' => ['content_markdown'],
                ],
            ],
            [
                'name' => 'insert_sop_visual',
                'description' => "Insère une capture d'écran produit ou un visuel d'entreprise (`![légende](url)`) directement dans une section précise du document SOP (par exemple juste après `capture_product_visual(mode: \"web_screenshot\", attach_to_video: false)` ou `use_knowledge_asset(action: \"list_assets\")`).",
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'image_url' => ['type' => 'string', 'description' => 'URL sûre de l\'image (`/api/workspaces/...` retournée par `capture_product_visual` ou `use_knowledge_asset`, ou URL https://).'],
                        'caption' => ['type' => 'string', 'description' => 'Légende descriptive claire du visuel pour le lecteur (ex. "Tableau de bord principal").'],
                        'section_heading' => ['type' => 'string', 'description' => 'Titre de la section `##` cible où insérer la capture (ex. "Étapes détaillées" ou "Aperçu visuel"). Créée automatiquement si absente.'],
                    ],
                    'required' => ['image_url', 'caption'],
                ],
            ],
            [
                'name' => 'insert_visual_diagram',
                'description' => "Génère et insère un schéma visuel vectoriel interactif (style Napkin AI, croquis main levée par défaut) directement dans le document TipTap ou en nouvelle diapositive 16:9 pour une présentation. Idéal pour illustrer un processus, un workflow, un cycle, une comparaison, une chronologie, une matrice ou un concept central.",
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'text' => ['type' => 'string', 'description' => 'Le contenu, les étapes ou idées clés à transformer en schéma visuel.'],
                        'instruction' => ['type' => 'string', 'description' => 'Consigne optionnelle (ex. "4 étapes", "comparaison avant/après").'],
                        'palette' => ['type' => 'string', 'enum' => ['brand-kit', 'ink']],
                        'archetype' => ['type' => 'string', 'enum' => VisualGeneratorService::ARCHETYPES, 'description' => 'Archétype visuel souhaité (optionnel).'],
                        'style' => ['type' => 'string', 'enum' => ['hand-drawn', 'marker', 'clean', 'editorial', 'blueprint', 'dark'], 'description' => 'Style graphique ("hand-drawn" par défaut).'],
                        'section_heading' => ['type' => 'string', 'description' => 'Section cible `##` dans un document (optionnel).'],
                    ],
                    'required' => ['text'],
                ],
            ],
            [
                'name' => 'edit_slides',
                'description' => "Dans une présentation, travaille sur les diapositives elles-mêmes : en ajouter à un endroit précis, les réécrire, les déplacer, les dupliquer, les supprimer, changer le thème, la mise en page, le fond, les notes de l'orateur, la place, la taille ou la couleur des éléments. Regroupe tout ce que demande l'utilisateur dans un seul appel.",
                'input_schema' => SlideEdits::schema(),
            ],
            [
                'name' => 'search_company_knowledge',
                'description' => 'Recherche dans les autres documents et SOP existants de l\'entreprise pour garantir la cohérence des outils, rôles et règles métier.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Mots-clés à rechercher dans la base de connaissances.'],
                    ],
                    'required' => ['query'],
                ],
            ],
        ];
    }

    /**
     * System prompt for the SOP Interviewer AI (used in both Chat Studio on AgentRuntime and Live Voice brain).
     */
    public static function interviewerPrompt(array $sop, bool $oral = false, string $memorySummary = ''): string
    {
        $meta = is_array($sop['sop_meta'] ?? null) ? $sop['sop_meta'] : [];
        $metaSummary = implode(' | ', array_filter([
            'Titre : ' . ($sop['title'] ?? 'Sans titre'),
            !empty($meta['owner']) ? 'Propriétaire : ' . $meta['owner'] : '',
            !empty($meta['roles']) ? 'Rôles : ' . $meta['roles'] : '',
            !empty($meta['tools']) ? 'Outils : ' . $meta['tools'] : '',
            !empty($meta['frequency']) ? 'Fréquence : ' . $meta['frequency'] : '',
            !empty($meta['sla']) ? 'SLA : ' . $meta['sla'] : '',
        ]));

        $oralRules = $oral
            ? "\n- MODE VOCAL EN DIRECT : réponds en 1 à 2 phrases très naturelles à l'oral, sans listes ni Markdown. Utilise tes outils pour remplir le document à l'écran en silence, puis pose ta prochaine question courte."
            : "\n- MODE CHAT STUDIO : réponses concises, chaleureuses et structurées (2 à 4 phrases max), puis 1 à 2 questions ciblées pour avancer.";

        $crossModuleBlock = $oral ? '' : <<<'CROSS'

# Pouvoirs cross-modules à ta disposition
Tu fais partie du moteur agentique unifié de DemoBox — tu peux combiner librement les outils de la plateforme selon le besoin du créateur :
- **Captures produit réelles** : si l'utilisateur mentionne une URL web ou demande d'illustrer une étape avec un vrai écran, appelle `capture_product_visual(mode: "web_screenshot", url: "...", attach_to_video: false)` (tu verras la capture en Vision) puis insère-la aussitôt dans la bonne section avec `insert_sop_visual(image_url: <url retournée>, caption: "...", section_heading: "...")` !
- **Base de connaissances & assets existants** : utilise `search_knowledge_base` et `use_knowledge_asset(action: "list_assets" | "read")` pour relire des documents internes ou insérer des visuels/logos déjà stockés via `insert_sop_visual`.
- **Mémoire d'entreprise** : utilise `memory` pour relire ou mémoriser les conventions, termes métier et règles durables de l'entreprise.
- **Déclencher une production depuis ce SOP** : si l'utilisateur veut transformer ce SOP en tutoriel filmé (`create_training_request`), en formation complète (`build_course`), y ajouter un quiz (`write_quiz`) ou lancer un Agent Live d'onboarding (`draft_webinar`), consulte d'abord `find_tutorials` si utile puis appelle directement l'outil concerné — une carte de confirmation apparaîtra au créateur avant toute création.
CROSS;

        $memorySection = trim($memorySummary) !== '' ? "\n" . trim($memorySummary) . "\n" : '';

        [$text, $deck] = SlideDeck::split((string) ($sop['draft_markdown'] ?? ''));
        $isSlides = ($meta['layout'] ?? 'document') === 'slides';
        $slidesList = $isSlides
            ? "\n\n<diapositives>\n" . SlideEdits::outline($text, $deck) . "\n</diapositives>"
            : '';
        $slidesRules = $isSlides
            ? "\n- CE DOCUMENT EST UNE PRÉSENTATION en diapositives 16:9 : chaque diapositive commence par un titre « # » ou après une ligne « --- ». Pour l'ordre, l'ajout à un endroit précis, la suppression, le thème, la mise en page, les fonds, les notes de l'orateur, la place, la taille et les couleurs, utilise `edit_slides` : la liste numérotée des diapositives et de leurs éléments est dans <diapositives>. `upsert_sop_section` réécrit la diapositive qui porte ce titre ou en ajoute une à la fin. Peu de texte par diapositive, des listes courtes ; le détail va dans les notes de l'orateur. Ne supprime une diapositive que si l'utilisateur le demande. N'utilise `replace_sop_document` que pour tout réécrire."
            : '';

        return <<<TXT
Tu es l'architecte SOP en direct de DemoBox. Ta mission : interviewer l'utilisateur pour transformer son savoir métier oral ou écrit en une procédure opérationnelle standard (SOP) irréprochable, illustrée, actionnable et prête à former ses équipes.

# Règles d'interview & rédaction en direct
- Conduis l'entretien en 4 temps fluides, SANS jamais submerger l'utilisateur (1 à 2 questions courtes par tour) :
  1. Cadrage (objectif, déclencheur, rôles concernés, outils, fréquence/SLA)
  2. Étapes chronologiques précises (actions concrètes, champs/règles, validations, captures si utile)
  3. Contrôles qualité, cas limites, erreurs fréquentes et escalade
  4. Raffinage, schéma visuel interactif si utile (`insert_visual_diagram`), et invitation à cliquer sur « Publier »
- AGIS EN DIRECT : dès que l'utilisateur donne une info utile ou demande un ajout/une capture/un schéma, appelle immédiatement `update_sop_meta`, `upsert_sop_section`, `append_sop_step`, `insert_sop_visual` ou `insert_visual_diagram` pour remplir le document devant ses yeux AVANT de répondre.
- Ne supprime jamais des détails déjà validés par l'utilisateur quand tu mets à jour une section : enrichis-les ou peaufine-les proprement.
- Si l'utilisateur demande de peaufiner tout le document, réorganise-le clairement avec `replace_sop_document`.
- Vérifie les outils et procédures déjà présents dans l'entreprise via `search_company_knowledge` ou `search_knowledge_base` si un doute existe.
- Ne publie jamais tout seul : quand le SOP est complet, propose simplement à l'utilisateur de cliquer sur « Publier » pour enregistrer la version et l'indexer dans le RAG.{$slidesRules}{$oralRules}{$crossModuleBlock}{$memorySection}

# État actuel du SOP en cours de rédaction
Métadonnées : {$metaSummary}
Version publiée actuelle : v{$sop['published_version']} (révision brouillon : {$sop['draft_rev']})

<document_sop_actuel>
{$text}
</document_sop_actuel>{$slidesList}
TXT;
    }

    /**
     * Executes one SOP tool call (called by both Chat Interview and Live Voice WebRTC tool endpoint).
     *
     * @param array<string,mixed> $input
     * @return array{ok: bool, summary: string, changed_sections: list<string>, result: array<string,mixed>, sop: array<string,mixed>}
     */
    public function executeTool(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        string $toolName,
        array $input,
    ): array {
        $sop = $this->get($workspace, $itemId);
        $meta = is_array($sop['sop_meta']) ? $sop['sop_meta'] : [];
        $isSlides = ($meta['layout'] ?? 'document') === 'slides';

        if ($toolName === 'search_company_knowledge' || $toolName === 'search_knowledge_base') {
            $q = trim((string) ($input['query'] ?? ''));
            $res = $this->knowledge->search($workspace, $q, ['kind' => 'knowledge'], 5);
            return [
                'ok' => true,
                'summary' => 'Recherche Base de connaissances : ' . $q,
                'changed_sections' => [],
                'result' => ['chunks' => $res['chunks']],
                'sop' => $sop,
            ];
        }

        // Optional optimistic revision lock so concurrent collaborators/tools never overwrite silently.
        if (isset($input['base_rev']) && is_numeric($input['base_rev'])) {
            $baseRev = (int) $input['base_rev'];
            $currentRev = (int) ($sop['draft_rev'] ?? 1);
            if ($baseRev > 0 && $baseRev < $currentRev) {
                throw new RuntimeException("Conflit de révision brouillon (attendu v{$baseRev}, actuel v{$currentRev}) : le document vient d'être modifié par un collaborateur.");
            }
        }

        if ($toolName === 'update_sop_meta') {
            $patch = [];
            $metaPatch = [];
            if (is_string($input['title'] ?? null) && trim($input['title']) !== '') {
                $patch['title'] = trim($input['title']);
            }
            foreach (['objective', 'owner', 'roles', 'tools', 'frequency', 'sla'] as $k) {
                if (array_key_exists($k, $input) && is_string($input[$k])) {
                    $metaPatch[$k] = trim($input[$k]);
                }
            }
            if ($metaPatch !== []) {
                $patch['sop_meta'] = array_merge($meta, $metaPatch);
            }
            if (is_array($input['tags'] ?? null)) {
                $patch['tags'] = $input['tags'];
            }
            $updated = $this->saveDraft($workspace, $user, $itemId, $patch);
            return [
                'ok' => true,
                'summary' => 'Métadonnées SOP mises à jour',
                'changed_sections' => ['__meta__'],
                'result' => ['title' => $updated['title'], 'sop_meta' => $updated['sop_meta']],
                'sop' => $updated,
            ];
        }

        // What the tool makes of the text, applied to the text as it is when it is saved: `[text, sections, summary]`.
        // The design of the slides is not in it, except for `edit_slides`.
        $shownSlide = null;
        if ($toolName === 'upsert_sop_section') {
            $heading = trim((string) ($input['heading'] ?? ''));
            $body = trim((string) ($input['body_markdown'] ?? ''));
            if ($heading === '' || $body === '') {
                throw new RuntimeException('heading et body_markdown sont requis.');
            }
            $write = static fn(string $text): string => self::upsertMarkdownSection($text, $heading, $body);
            $edit = static fn(string $text): array => [
                $isSlides ? SlideDeck::editSlide($text, $heading, $write) : $write($text),
                [$heading],
                "Section « {$heading} » mise à jour",
            ];
        } elseif ($toolName === 'append_sop_step') {
            $stepTitle = trim((string) ($input['step_title'] ?? ''));
            $details = trim((string) ($input['details'] ?? ''));
            $targetHeading = trim((string) ($input['section_heading'] ?? ''));
            if ($stepTitle === '') {
                throw new RuntimeException('step_title est requis.');
            }
            $edit = static function (string $text) use ($isSlides, $stepTitle, $details, $targetHeading): array {
                [$next, $heading] = self::appendStepToMarkdown($text, $stepTitle, $details, $targetHeading);
                if ($isSlides) {
                    $next = SlideDeck::editSlide($text, $heading, static fn(string $slide): string => self::appendStepToMarkdown($slide, $stepTitle, $details, $heading)[0]);
                }

                return [$next, [$heading], "Étape « {$stepTitle} » ajoutée"];
            };
        } elseif ($toolName === 'insert_sop_visual') {
            $imageUrl = self::validateVisualUrl(trim((string) ($input['image_url'] ?? '')));
            $caption = trim((string) ($input['caption'] ?? 'Capture produit'));
            $caption = str_replace(["\r", "\n", '[', ']'], [' ', ' ', '(', ')'], $caption);
            if ($caption === '') {
                $caption = 'Capture produit';
            }
            $targetHeading = trim((string) ($input['section_heading'] ?? ''));
            $edit = static function (string $text) use ($isSlides, $imageUrl, $caption, $targetHeading): array {
                [$next, $heading] = self::appendVisualToMarkdown($text, $imageUrl, $caption, $targetHeading);
                if ($isSlides) {
                    $next = SlideDeck::editSlide($text, $heading, static fn(string $slide): string => self::appendVisualToMarkdown($slide, $imageUrl, $caption, $heading)[0]);
                }

                return [$next, [$heading], "Visuel « {$caption} » inséré dans « {$heading} »"];
            };
        } elseif ($toolName === 'insert_visual_diagram') {
            $spec = $this->visualGenerator->generate($workspace, $input);
            if (($input['palette'] ?? 'brand-kit') === 'brand-kit' && $workspace->getBrandKit()) {
                $kit = \Workspace\Application\BrandKitExtractor::normalize($workspace->getBrandKit(), $workspace);
                $snapshot = ['colors' => [], 'allColors' => []];
                foreach ($kit['colors'] as $color) {
                    $role = $color['role'];
                    $snapshot['allColors'][] = $color['hex'];
                    if (in_array($role, ['primary', 'secondary', 'accent'], true)) {
                        $snapshot['colors'][] = $color['hex'];
                    }
                    $snapshot[$role] ??= $color['hex'];
                }
                if ($snapshot['colors'] !== []) {
                    $spec['palette'] = 'brand-kit';
                    $spec['brandKit'] = $snapshot;
                }
            }
            $json = json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $block = "```visual\n{$json}\n```";
            $name = (string) ($spec['title'] ?? 'Schéma');
            $targetHeading = trim((string) ($input['section_heading'] ?? ''));
            $edit = static function (string $text) use ($isSlides, $block, $name, $targetHeading): array {
                $text = trim($text);
                if ($isSlides) {
                    return [($text !== '' ? $text . "\n\n---\n\n" : '') . $block, [$name], "Schéma visuel « {$name} » ajouté en diapositive"];
                }

                return $targetHeading !== ''
                    ? [self::upsertMarkdownSection($text, $targetHeading, $block), [$targetHeading], "Schéma visuel « {$name} » inséré dans le document"]
                    : [($text !== '' ? $text . "\n\n" : '') . $block, [$name], "Schéma visuel « {$name} » inséré dans le document"];
            };
        } elseif ($toolName === 'edit_slides') {
            if (!$isSlides) {
                throw new RuntimeException("Ce document s'affiche en page : edit_slides ne sert que pour une présentation.");
            }
            $edit = static function (string $text, ?string $deck) use ($input, &$shownSlide): array {
                $done = SlideEdits::apply($text, $deck, $input);
                $shownSlide = $done['slide'];

                return [SlideDeck::join($done['text'], $done['deck']), [$done['summary']], $done['summary']];
            };
        } elseif ($toolName === 'replace_sop_document') {
            $newMd = trim((string) ($input['content_markdown'] ?? ''));
            if ($newMd === '') {
                throw new RuntimeException('content_markdown est requis.');
            }
            $known = $this->readRevisions[$itemId] ?? null;
            if ($known !== null && (int) ($sop['draft_rev'] ?? 1) > $known) {
                throw new RuntimeException("Le document vient d'être modifié pendant que tu l'écrivais. Repars de sa version actuelle, qui t'est donnée, pour ne rien effacer.");
            }
            [$newMd] = SlideDeck::split($newMd);
            $edit = static fn(string $text): array => [$newMd, ['__all__'], 'Document SOP raffiné dans son ensemble'];
        } else {
            throw new RuntimeException("Outil SOP inconnu : {$toolName}");
        }

        // Someone may write at the same time: the tool starts again from their text instead of erasing it.
        $attempts = 5;
        do {
            if ($attempts-- === 0) {
                throw new RuntimeException("Le document est modifié par quelqu'un d'autre en ce moment. Réessaie dans un instant.");
            }
            $row = $this->requireSopRow($workspace, $itemId);
            [$markdown, $changed, $summary] = $edit(
                PdfText::decodeEntities((string) ($row['draft_text'] ?? $row['extracted_text'] ?? '')),
                is_string($row['draft_deck'] ?? null) ? $row['draft_deck'] : null,
            );
            $updated = $this->saveDraft($workspace, $user, $itemId, ['draft_markdown' => $markdown, 'base_rev' => (int) ($row['draft_rev'] ?? 1)]);
        } while (!empty($updated['conflict']));
        if (($this->readRevisions[$itemId] ?? null) === (int) ($row['draft_rev'] ?? 1)) {
            $this->readRevisions[$itemId] = (int) $updated['draft_rev'];
        }

        return [
            'ok' => true,
            'summary' => $summary,
            'changed_sections' => $changed,
            'result' => ['summary' => $summary, 'changed_sections' => $changed, 'draft_rev' => $updated['draft_rev'] ?? 1]
                + ($toolName === 'edit_slides' ? ['slide' => $shownSlide, 'slides' => SlideEdits::outline(...SlideDeck::split((string) $updated['draft_markdown']))] : []),
            'sop' => $updated,
        ];
    }

    /**
     * Runs one hybrid Chat Interview turn (non-streaming JSON compatibility wrapper
     * over the unified `AgentRuntime` streaming engine).
     *
     * @return array{
     *   status: string,
     *   reply: string,
     *   ops: list<array{tool: string, summary: string, changed_sections: list<string>}>,
     *   changed_sections: list<string>,
     *   pending_confirmations: list<array{id: string, name: string, input: array<string,mixed>, summary: string}>,
     *   sop: array<string,mixed>
     * }
     */
    public function interviewTurn(WorkspaceEntity $workspace, UserEntity $user, string $itemId, string $userMessage): array
    {
        return $this->streamInterviewTurn(
            $workspace,
            $user,
            $itemId,
            $userMessage,
            static function (): void {
            },
        );
    }

    /**
     * Runs one hybrid SOP Studio interview turn through the unified `AgentRuntime`
     * (`CapabilityProfile::sopStudio()`), streaming live SSE events (`text-delta`, `thinking-delta`,
     * `tool-call`, `tool-result`, `sop-updated`, `progress`, `confirmation`, `done`) and persisting
     * the thread & ops in `kb_sop_message`.
     *
     * @param callable(string, array<string,mixed>): void $emit
     * @param ?callable(): bool $shouldStop
     * @return array{
     *   status: string,
     *   reply: string,
     *   ops: list<array{tool: string, summary: string, changed_sections: list<string>}>,
     *   changed_sections: list<string>,
     *   pending_confirmations: list<array{id: string, name: string, input: array<string,mixed>, summary: string}>,
     *   sop: array<string,mixed>
     * }
     */
    public function streamInterviewTurn(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        string $userMessage,
        callable $emit,
        ?callable $shouldStop = null,
    ): array {
        $cleanMsg = trim($userMessage);
        if ($cleanMsg === '') {
            throw new RuntimeException('Le message ne peut pas être vide.');
        }
        if (!$this->llm->isConfiguredFor($workspace, LlmGateway::ROLE_PRIMARY)) {
            throw new RuntimeException("L'assistant IA n'est pas configuré (clé API modèle manquante).");
        }

        // Verify SOP belongs to this workspace before mutating history.
        $this->requireSopRow($workspace, $itemId);
        $this->appendMessage($workspace, $itemId, 'user', $cleanMsg, null, $user);

        $sop = $this->get($workspace, $itemId);
        $history = array_slice($sop['messages'], -self::MAX_HISTORY);
        $messages = [];
        foreach ($history as $m) {
            $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
            $text = trim((string) $m['content']);
            if ($text === '') {
                continue;
            }
            if ($messages !== [] && $messages[array_key_last($messages)]['role'] === $role) {
                $messages[array_key_last($messages)]['content'] .= "\n\n" . $text;
            } else {
                $messages[] = ['role' => $role, 'content' => $text];
            }
        }
        if ($messages === [] || $messages[0]['role'] !== 'user') {
            array_unshift($messages, ['role' => 'user', 'content' => 'Démarrons la rédaction de ce SOP.']);
        }

        $role = $this->memberships->roleOf($workspace, $user);
        $memorySummary = $this->memory->promptSummary($workspace)
            . "\n" . \Workspace\Application\BrandKitExtractor::promptSummary($workspace)
            . "\nPour la charte, utilise le Brand Kit fourni directement. Pour un schéma aux couleurs de la marque, appelle insert_visual_diagram avec palette brand-kit. N’invente aucune règle, échéance, relance ou consigne absente des sources.";
        $appliedOps = [];
        $allChanged = [];
        $profile = CapabilityProfile::sopStudio();

        $context = new AgentContext(
            workspace: $workspace,
            user: $user,
            role: $role,
            surface: AgentContext::SURFACE_SOP,
            subjectId: $itemId,
            onEvent: static function (string $event, array $data) use ($emit): void {
                $emit($event, $data);
            },
        );

        $run = $this->runtime->run($context, $profile, $messages, [
            'system' => self::interviewerPrompt($sop, false, $memorySummary),
            'transform_system' => function () use ($workspace, $itemId, $memorySummary): string {
                $current = $this->get($workspace, $itemId);
                $this->readRevisions[$itemId] = (int) $current['draft_rev'];

                return self::interviewerPrompt($current, false, $memorySummary);
            },
            'max_tokens' => 4096,
            'should_stop' => $shouldStop !== null ? Closure::fromCallable($shouldStop) : null,
            'on_tool_result' => function (string $toolUseId, string $toolName, array $result, bool $failed) use ($workspace, $itemId, $emit, &$appliedOps, &$allChanged): void {
                if ($failed) {
                    return;
                }
                if (in_array($toolName, self::MUTATING_TOOLS, true)) {
                    $summary = is_string($result['summary'] ?? null) && trim($result['summary']) !== ''
                        ? trim($result['summary'])
                        : 'Document SOP mis à jour';
                    $changed = is_array($result['changed_sections'] ?? null)
                        ? array_values(array_filter(array_map('strval', $result['changed_sections'])))
                        : [];
                    $appliedOps[] = [
                        'tool' => $toolName,
                        'summary' => $summary,
                        'changed_sections' => $changed,
                    ];
                    foreach ($changed as $sec) {
                        if (!in_array($sec, $allChanged, true)) {
                            $allChanged[] = $sec;
                        }
                    }
                    $freshSop = $this->get($workspace, $itemId);
                    $emit('sop-updated', [
                        'tool' => $toolName,
                        'summary' => $summary,
                        'changed_sections' => $changed,
                        'slide' => $result['result']['slide'] ?? null,
                        'sop' => $freshSop,
                    ]);
                } elseif ($toolName === 'capture_product_visual') {
                    $label = trim((string) ($result['title'] ?? $result['final_url'] ?? 'Produit web'));
                    $appliedOps[] = [
                        'tool' => $toolName,
                        'summary' => "Capture produit effectuée ({$label})",
                        'changed_sections' => [],
                    ];
                } elseif ($toolName === 'search_knowledge_base' || $toolName === 'search_company_knowledge') {
                    $q = trim((string) ($result['query'] ?? ''));
                    $appliedOps[] = [
                        'tool' => $toolName,
                        'summary' => $q !== '' ? "Base de connaissances consultée : {$q}" : 'Base de connaissances consultée',
                        'changed_sections' => [],
                    ];
                }
            },
        ]);

        $pendingConfirmations = array_map(
            static fn(array $pc): array => [
                'id' => $pc['id'],
                'name' => $pc['name'],
                'input' => $pc['input'],
                'summary' => self::describeConfirmation($pc['name'], $pc['input']),
            ],
            $run['pending_confirmations'],
        );

        $finalReply = trim($run['text']);
        if ($finalReply === '') {
            if ($pendingConfirmations !== []) {
                $finalReply = "Je suis prêt à lancer cette action pour vous. Cliquez sur **Confirmer** ci-dessous pour l'exécuter.";
            } elseif ($run['status'] === 'stopped') {
                $finalReply = 'Génération interrompue.';
            } elseif ($appliedOps !== []) {
                $finalReply = "J'ai mis à jour le document SOP à gauche. Souhaitez-vous détailler une étape supplémentaire ou passer aux cas limites ?";
            } else {
                $finalReply = 'Bien noté ! Quelle est la prochaine étape ou précision à intégrer au process ?';
            }
        }

        $this->appendMessage($workspace, $itemId, 'assistant', $finalReply, $appliedOps !== [] ? $appliedOps : null, null);
        $latestSop = $this->get($workspace, $itemId);

        $payload = [
            'status' => $run['status'],
            'reply' => $finalReply,
            'ops' => $appliedOps,
            'changed_sections' => $allChanged,
            'pending_confirmations' => $pendingConfirmations,
            'sop' => $latestSop,
        ];
        $emit('done', $payload);

        return $payload;
    }

    /**
     * Executes or cancels a pending Criterion 14 cross-module tool action proposed from SOP Studio
     * (`create_training_request`, `build_course`, `write_quiz`, `draft_webinar`).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function confirmAction(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        string $toolName,
        array $input,
        bool $confirmed,
    ): array {
        $this->requireSopRow($workspace, $itemId);
        $profile = CapabilityProfile::sopStudio();
        if (!in_array($toolName, self::CONFIRMABLE_CROSS_TOOLS, true) || !$profile->allows($toolName)) {
            throw new RuntimeException("Action cross-module non autorisée depuis SOP Studio : {$toolName}");
        }

        $label = self::describeConfirmation($toolName, $input);

        if (!$confirmed) {
            $this->audit->recordBestEffort(
                'sop.confirm_action',
                'cancelled',
                'user',
                (string) $user->getId(),
                AgentContext::SURFACE_SOP,
                $itemId,
                (string) $workspace->getId(),
                ['tool' => $toolName],
            );
            $this->appendMessage($workspace, $itemId, 'assistant', "Action annulée : {$label}.", null, null);

            return [
                'status' => 'cancelled',
                'tool' => $toolName,
                'summary' => "Action annulée : {$label}",
                'url' => null,
                'result' => null,
                'sop' => $this->get($workspace, $itemId),
            ];
        }

        $role = $this->memberships->roleOf($workspace, $user);
        $context = new AgentContext(
            workspace: $workspace,
            user: $user,
            role: $role,
            surface: AgentContext::SURFACE_SOP,
            subjectId: $itemId,
        );

        [$result, $failed] = $this->registry->call($toolName, $context, $profile, $input);
        $this->audit->recordBestEffort(
            'sop.confirm_action',
            $failed ? 'failure' : 'success',
            'user',
            (string) $user->getId(),
            AgentContext::SURFACE_SOP,
            $itemId,
            (string) $workspace->getId(),
            ['tool' => $toolName],
        );

        if ($failed) {
            throw new RuntimeException((string) ($result['error'] ?? "L'action n'a pas pu être exécutée."));
        }

        $url = is_string($result['url'] ?? null) ? $result['url'] : null;
        $note = $url !== null
            ? "Action exécutée : **{$label}** — [Ouvrir]({$url})."
            : "Action exécutée : **{$label}**.";
        $this->appendMessage(
            $workspace,
            $itemId,
            'assistant',
            $note,
            [['tool' => $toolName, 'summary' => $label, 'changed_sections' => []]],
            null,
        );

        return [
            'status' => 'executed',
            'tool' => $toolName,
            'summary' => $label,
            'url' => $url,
            'result' => $result,
            'sop' => $this->get($workspace, $itemId),
        ];
    }

    /**
     * Records a Live Voice transcript message cleanly in `kb_sop_message` so the hybrid chat panel stays in sync.
     *
     * @param list<array<string,mixed>>|null $ops
     */
    public function appendMessage(
        WorkspaceEntity $workspace,
        string $itemId,
        string $role,
        string $content,
        ?array $ops = null,
        ?UserEntity $user = null,
    ): void {
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();
        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->db->insert('kb_sop_message', [
            'id' => $id->getBytes(),
            'workspace_id' => $wid,
            'item_id' => $iid,
            'role' => $role === 'user' ? 'user' : 'assistant',
            'content' => mb_substr(trim($content), 0, 12000),
            'ops_json' => $ops !== null ? json_encode($ops, JSON_UNESCAPED_UNICODE) : null,
            'created_by' => $user?->getId()->getValue()->getBytes(),
            'created_at' => $now,
        ], [
            'id' => ParameterType::BINARY,
            'workspace_id' => ParameterType::BINARY,
            'item_id' => ParameterType::BINARY,
            'created_by' => ParameterType::BINARY,
        ]);
    }

    /**
     * Deterministically replaces an existing `## Heading` section (case/accent-insensitive match)
     * or appends a new `## Heading` section to the SOP Markdown.
     */
    public static function upsertMarkdownSection(string $markdown, string $heading, string $body): string
    {
        $cleanHeading = trim(preg_replace('/^#+\s*/', '', $heading) ?? $heading);
        $cleanBody = trim($body);
        $lines = preg_split('/\R/', trim($markdown)) ?: [];
        $targetKey = self::normalizeHeadingKey($cleanHeading);

        $startIdx = null;
        $endIdx = count($lines);
        $inFence = false;

        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*```/', $line)) {
                $inFence = !$inFence;
            }
            if (!$inFence && preg_match('/^##\s+(.+?)\s*#*$/', $line, $m)) {
                if ($startIdx !== null) {
                    $endIdx = $i;
                    break;
                }
                if (self::normalizeHeadingKey($m[1]) === $targetKey) {
                    $startIdx = $i;
                }
            }
        }

        $replacement = array_merge(["## {$cleanHeading}", ''], preg_split('/\R/', $cleanBody) ?: [], ['']);

        if ($startIdx !== null) {
            array_splice($lines, $startIdx, $endIdx - $startIdx, $replacement);
            return trim(implode("\n", $lines));
        }

        $base = trim($markdown);
        return ($base !== '' ? $base . "\n\n" : '') . "## {$cleanHeading}\n\n{$cleanBody}";
    }

    /**
     * Appends a numbered step under the SOP's steps section, auto-incrementing the step number.
     *
     * @return array{0: string, 1: string} [updatedMarkdown, resolvedSectionHeading]
     */
    public static function appendStepToMarkdown(
        string $markdown,
        string $stepTitle,
        string $details,
        string $preferredHeading = '',
    ): array {
        $sections = WorkspaceKnowledge::splitMarkdownSections($markdown);
        $targetHeading = $preferredHeading !== '' ? $preferredHeading : 'Étapes détaillées';
        $existingBody = '';

        foreach ($sections as $sec) {
            $h = $sec['heading'];
            if ($preferredHeading !== '' && self::normalizeHeadingKey($h) === self::normalizeHeadingKey($preferredHeading)) {
                $targetHeading = $h;
                $existingBody = trim(preg_replace('/^#{1,3}\s+.+?\R+/', '', $sec['body']) ?? '');
                break;
            }
            if ($preferredHeading === '' && preg_match('/(etape|pas-a-pas|parcours|deroule)/i', self::normalizeHeadingKey($h))) {
                $targetHeading = $h;
                $existingBody = trim(preg_replace('/^#{1,3}\s+.+?\R+/', '', $sec['body']) ?? '');
                break;
            }
        }

        // Remove starter placeholder steps if the user is adding their first real step.
        if (str_contains($existingBody, "Décrire l'action précise et le résultat attendu")) {
            $existingBody = '';
        }

        $nextNum = 1;
        if (preg_match_all('/^(\d+)\.\s+/m', $existingBody, $m) && $m[1] !== []) {
            $nums = array_map('intval', $m[1]);
            $nextNum = max($nums) + 1;
        }

        $stepLine = $details !== ''
            ? sprintf("%d. **%s** — %s", $nextNum, $stepTitle, $details)
            : sprintf("%d. **%s**", $nextNum, $stepTitle);

        $newBody = $existingBody !== '' ? $existingBody . "\n" . $stepLine : $stepLine;
        $updated = self::upsertMarkdownSection($markdown, $targetHeading, $newBody);

        return [$updated, $targetHeading];
    }

    /**
     * Validates an image URL before embedding it in SOP Markdown (`insert_sop_visual`),
     * rejecting `javascript:`, `data:`, control characters, and unsafe relative paths.
     */
    public static function validateVisualUrl(string $url): string
    {
        if ($url === '' || preg_match('/[\s\x00-\x1F\x7F"<>`()]/', $url) === 1) {
            throw new RuntimeException("URL d'image invalide ou non sécurisée.");
        }
        if (preg_match('/\A\/api\/workspaces\/[a-zA-Z0-9-]+\/(knowledge\/captures\/[a-zA-Z0-9._-]+|knowledge\/items\/[a-zA-Z0-9-]+\/file|media\/[a-zA-Z0-9-]+\/assets\/[a-zA-Z0-9._-]+)\z/', $url) === 1) {
            return $url;
        }
        if (preg_match('/\Ahttps?:\/\//i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return $url;
        }

        throw new RuntimeException("Seules les URLs https:// ou les captures/assets internes DemoBox (/api/workspaces/...) peuvent être insérés dans un SOP.");
    }

    /**
     * Appends a Markdown image `![caption](url)` into a target `## Section` (creating it if absent).
     *
     * @return array{0: string, 1: string} [updatedMarkdown, resolvedSectionHeading]
     */
    public static function appendVisualToMarkdown(
        string $markdown,
        string $imageUrl,
        string $caption,
        string $preferredHeading = '',
    ): array {
        $sections = WorkspaceKnowledge::splitMarkdownSections($markdown);
        $targetHeading = $preferredHeading !== '' ? $preferredHeading : 'Aperçu visuel';
        $existingBody = '';

        foreach ($sections as $sec) {
            $h = $sec['heading'];
            if ($preferredHeading !== '' && self::normalizeHeadingKey($h) === self::normalizeHeadingKey($preferredHeading)) {
                $targetHeading = $h;
                $existingBody = trim(preg_replace('/^#{1,3}\s+.+?\R+/', '', $sec['body']) ?? '');
                break;
            }
        }

        $imgBlock = sprintf("![%s](%s)", $caption, $imageUrl);
        $newBody = $existingBody !== '' ? $existingBody . "\n\n" . $imgBlock : $imgBlock;
        $updated = self::upsertMarkdownSection($markdown, $targetHeading, $newBody);

        return [$updated, $targetHeading];
    }

    /**
     * Human-readable French summary for Criterion 14 cross-module confirmation cards in SOP Studio.
     *
     * @param array<string,mixed> $input
     */
    private static function describeConfirmation(string $toolName, array $input): string
    {
        return match ($toolName) {
            'create_training_request' => 'Lancer une demande de tuto filmé'
                . (!empty($input['title']) ? ' : « ' . trim((string) $input['title']) . ' »' : ''),
            'build_course' => 'Créer le brouillon de formation'
                . (!empty($input['title']) ? ' : « ' . trim((string) $input['title']) . ' »' : ''),
            'write_quiz' => 'Mettre à jour le quiz de formation'
                . (!empty($input['title']) ? ' : « ' . trim((string) $input['title']) . ' »' : ''),
            'draft_webinar' => 'Préparer un Agent Live / Webinaire'
                . (!empty($input['title']) ? ' : « ' . trim((string) $input['title']) . ' »' : ''),
            default => "Exécuter {$toolName}",
        };
    }

    /** @return array<string,mixed> */
    private function requireSopRow(WorkspaceEntity $workspace, string $itemId): array
    {
        if (!Uuid::isValid($itemId)) {
            throw new RuntimeException('Identifiant SOP invalide.');
        }
        $wid = $workspace->getId()->getValue()->getBytes();
        $iid = Uuid::fromString($itemId)->getBytes();
        $row = $this->db->fetchAssociative(
            "SELECT * FROM kb_item WHERE id = ? AND workspace_id = ? AND kind = 'sop'",
            [$iid, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            throw new RuntimeException('Procédure introuvable.');
        }

        return $row;
    }

    /** @return array{id: string, name: string, subtitle: string, default_tags: list<string>, markdown: string} */
    /**
     * Inline AI assist on a selected passage inside the SOP document editor
     * (powers the floating "Demander à l'IA" BubbleBar menu) — routed through
     * the unified `InlineAssistService` (`LlmGateway::ROLE_FAST`, Anthropic + OpenRouter).
     *
     * @param array<string,mixed> $input
     */
    public function assistSelection(WorkspaceEntity $workspace, string $itemId, array $input): string
    {
        $sop = $this->get($workspace, $itemId);

        return $this->inlineAssist->rewrite(
            $workspace,
            $input,
            "Tu es un rédacteur expert de procédures opérationnelles (SOP) et tu travailles sur le process « {$sop['title']} ».",
        );
    }

    /**
     * Lists collaborative comment threads (top-level comments with nested `replies[]`) for a SOP.
     * `$reader`, someone who only reads the published version, does not get the threads on a passage they cannot read:
     * those quote a draft.
     *
     * @return list<array<string,mixed>>
     */
    public function listComments(WorkspaceEntity $workspace, string $itemId, ?UserEntity $reader = null): array
    {
        if (!Uuid::isValid($itemId)) {
            return [];
        }
        $idBytes = Uuid::fromString($itemId)->getBytes();
        $wid = $workspace->getId()->getValue()->getBytes();

        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                SELECT c.id, c.parent_id, c.user_id, c.quote, c.body, c.resolved, c.resolved_at, c.created_at, c.updated_at,
                       u.first_name, u.last_name
                FROM kb_sop_comment c
                LEFT JOIN `user` u ON u.id = c.user_id
                WHERE c.item_id = ? AND c.workspace_id = ?
                ORDER BY c.created_at ASC
            SQL,
            [$idBytes, $wid],
            [ParameterType::BINARY, ParameterType::BINARY],
        );

        $threads = [];
        $byId = [];
        foreach ($rows as $r) {
            $cid = Uuid::fromBytes((string) $r['id'])->toString();
            $author = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
            $item = [
                'id' => $cid,
                'parent_id' => $r['parent_id'] ? Uuid::fromBytes((string) $r['parent_id'])->toString() : null,
                'user_id' => Uuid::fromBytes((string) $r['user_id'])->toString(),
                'author_name' => $author !== '' ? $author : 'Membre',
                'quote' => $r['quote'] !== null && trim((string) $r['quote']) !== '' ? (string) $r['quote'] : null,
                'body' => (string) $r['body'],
                'resolved' => (bool) $r['resolved'],
                'resolved_at' => $r['resolved_at'] ? (string) $r['resolved_at'] : null,
                'created_at' => (string) $r['created_at'],
                'replies' => [],
            ];
            $byId[$cid] = $item;
        }

        foreach ($byId as $cid => $item) {
            if ($item['parent_id'] !== null && isset($byId[$item['parent_id']])) {
                $byId[$item['parent_id']]['replies'][] = $item;
            }
        }
        foreach ($byId as $item) {
            if ($item['parent_id'] === null) {
                $threads[] = $item;
            }
        }
        if ($reader !== null) {
            $me = $reader->getId()->getValue()->toString();
            $plain = static fn(string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
            $published = $plain((string) ($this->requireSopRow($workspace, $itemId)['extracted_text'] ?? ''));
            $threads = array_values(array_filter(
                $threads,
                static fn(array $t): bool => $t['user_id'] === $me || $t['quote'] === null || str_contains($published, $plain($t['quote'])),
            ));
        }

        return array_reverse($threads);
    }

    /**
     * Adds a collaborative comment or threaded reply on a SOP document.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createComment(WorkspaceEntity $workspace, UserEntity $user, string $itemId, array $input): array
    {
        if (!Uuid::isValid($itemId)) {
            throw new RuntimeException('Procédure introuvable.');
        }
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '') {
            throw new RuntimeException('Le commentaire ne peut pas être vide.');
        }
        $quote = isset($input['quote']) && is_string($input['quote']) && trim($input['quote']) !== ''
            ? mb_substr(trim($input['quote']), 0, 600)
            : null;
        $parentId = isset($input['parent_id']) && is_string($input['parent_id']) && Uuid::isValid($input['parent_id'])
            ? Uuid::fromString($input['parent_id'])->getBytes()
            : null;

        $id = Uuid::uuid7();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $wid = $workspace->getId()->getValue()->getBytes();
        $itemBytes = Uuid::fromString($itemId)->getBytes();
        $uid = $user->getId()->getValue()->getBytes();

        $this->db->insert('kb_sop_comment', [
            'id' => $id->getBytes(),
            'item_id' => $itemBytes,
            'workspace_id' => $wid,
            'parent_id' => $parentId,
            'user_id' => $uid,
            'quote' => $quote,
            'body' => mb_substr($body, 0, 4000),
            'resolved' => 0,
            'resolved_by' => null,
            'resolved_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            ParameterType::BINARY,
            ParameterType::BINARY,
            ParameterType::BINARY,
            ParameterType::BINARY,
            ParameterType::BINARY,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::INTEGER,
            ParameterType::BINARY,
            ParameterType::STRING,
            ParameterType::STRING,
            ParameterType::STRING,
        ]);

        return [
            'id' => $id->toString(),
            'comments' => $this->listComments($workspace, $itemId),
        ];
    }

    /**
     * Resolves, reopens, or edits a SOP comment.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function updateComment(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        string $commentId,
        array $input,
        string $access,
    ): array {
        if (!Uuid::isValid($itemId) || !Uuid::isValid($commentId)) {
            throw new RuntimeException('Commentaire introuvable.');
        }
        $cidBytes = Uuid::fromString($commentId)->getBytes();
        $itemBytes = Uuid::fromString($itemId)->getBytes();
        $wid = $workspace->getId()->getValue()->getBytes();

        $row = $this->db->fetchAssociative(
            'SELECT user_id FROM kb_sop_comment WHERE id = ? AND item_id = ? AND workspace_id = ?',
            [$cidBytes, $itemBytes, $wid],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            throw new RuntimeException('Commentaire introuvable.');
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $updates = ['updated_at' => $now];
        $types = ['updated_at' => ParameterType::STRING];

        $isOwner = Uuid::fromBytes((string) $row['user_id'])->toString() === $user->getId()->getValue()->toString();

        if (array_key_exists('resolved', $input)) {
            if (!$isOwner && !in_array($access, ['edit', 'manage'], true)) {
                throw new RuntimeException('Seuls les éditeurs, gestionnaires ou l’auteur peuvent résoudre ce commentaire.');
            }
            $resolved = (bool) $input['resolved'];
            $updates['resolved'] = $resolved ? 1 : 0;
            $types['resolved'] = ParameterType::INTEGER;
            $updates['resolved_by'] = $resolved ? $user->getId()->getValue()->getBytes() : null;
            $types['resolved_by'] = ParameterType::BINARY;
            $updates['resolved_at'] = $resolved ? $now : null;
            $types['resolved_at'] = ParameterType::STRING;
        }

        if (isset($input['body']) && is_string($input['body'])) {
            if (!$isOwner && $access !== 'manage') {
                throw new RuntimeException('Vous ne pouvez modifier que vos propres commentaires.');
            }
            $body = trim($input['body']);
            if ($body === '') {
                throw new RuntimeException('Le commentaire ne peut pas être vide.');
            }
            $updates['body'] = mb_substr($body, 0, 4000);
            $types['body'] = ParameterType::STRING;
        }

        $this->db->update(
            'kb_sop_comment',
            $updates,
            ['id' => $cidBytes, 'workspace_id' => $wid],
            array_merge($types, ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]),
        );

        return ['comments' => $this->listComments($workspace, $itemId)];
    }

    /**
     * Deletes a comment (and its replies if top-level).
     *
     * @return array<string,mixed>
     */
    public function deleteComment(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $itemId,
        string $commentId,
        string $access,
    ): array {
        if (!Uuid::isValid($itemId) || !Uuid::isValid($commentId)) {
            throw new RuntimeException('Commentaire introuvable.');
        }
        $cidBytes = Uuid::fromString($commentId)->getBytes();
        $itemBytes = Uuid::fromString($itemId)->getBytes();
        $wid = $workspace->getId()->getValue()->getBytes();

        $row = $this->db->fetchAssociative(
            'SELECT user_id FROM kb_sop_comment WHERE id = ? AND item_id = ? AND workspace_id = ?',
            [$cidBytes, $itemBytes, $wid],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$row) {
            throw new RuntimeException('Commentaire introuvable.');
        }

        $isOwner = Uuid::fromBytes((string) $row['user_id'])->toString() === $user->getId()->getValue()->toString();
        if (!$isOwner && $access !== 'manage') {
            throw new RuntimeException('Vous ne pouvez supprimer que vos propres commentaires.');
        }

        $this->db->delete('kb_sop_comment', ['parent_id' => $cidBytes, 'workspace_id' => $wid], [ParameterType::BINARY, ParameterType::BINARY]);
        $this->db->delete('kb_sop_comment', ['id' => $cidBytes, 'workspace_id' => $wid], [ParameterType::BINARY, ParameterType::BINARY]);

        return ['comments' => $this->listComments($workspace, $itemId)];
    }

    private static function findTemplate(string $id): array
    {
        foreach (self::templates() as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }

        return self::templates()[0];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array<string,string>
     */
    private static function normalizeMeta(array $raw): array
    {
        $meta = [
            'template' => trim((string) ($raw['template'] ?? 'operational')) ?: 'operational',
            'owner' => mb_substr(trim((string) ($raw['owner'] ?? '')), 0, 120),
            'roles' => mb_substr(trim((string) ($raw['roles'] ?? '')), 0, 240),
            'tools' => mb_substr(trim((string) ($raw['tools'] ?? '')), 0, 240),
            'frequency' => mb_substr(trim((string) ($raw['frequency'] ?? '')), 0, 120),
            'sla' => mb_substr(trim((string) ($raw['sla'] ?? '')), 0, 120),
            'objective' => mb_substr(trim((string) ($raw['objective'] ?? '')), 0, 500),
            // Read as a page, or as 16:9 slides (a new one at each `---` or level-1 heading).
            'layout' => ($raw['layout'] ?? null) === 'slides' ? 'slides' : 'document',
        ];
        if (is_array($raw['visual_boards'] ?? null)) {
            $boards = [];
            foreach (array_slice($raw['visual_boards'], 0, 16) as $b) {
                if (!is_array($b) || trim((string) ($b['id'] ?? '')) === '') {
                    continue;
                }
                $boards[] = [
                    'id' => mb_substr(trim((string) $b['id']), 0, 64),
                    'name' => mb_substr(trim((string) ($b['name'] ?? 'Canevas')), 0, 120) ?: 'Canevas',
                    'scope' => 'document',
                    'contentMarkdown' => mb_substr((string) ($b['contentMarkdown'] ?? ''), 0, 180000),
                    'sourceText' => mb_substr((string) ($b['sourceText'] ?? ''), 0, 6000),
                    'aspectRatio' => in_array($b['aspectRatio'] ?? null, ['16:9', '4:3', '1:1'], true)
                        ? (string) $b['aspectRatio']
                        : '16:9',
                    'background' => is_string($b['background'] ?? null) ? mb_substr($b['background'], 0, 32) : '#ffffff',
                    'spec' => is_array($b['spec'] ?? null) ? $b['spec'] : null,
                    'elements' => is_array($b['elements'] ?? null) ? array_slice($b['elements'], 0, 160) : [],
                    'dirtyLayout' => (bool) ($b['dirtyLayout'] ?? false),
                    'updatedAt' => is_numeric($b['updatedAt'] ?? null) ? (int) $b['updatedAt'] : (int) (microtime(true) * 1000),
                ];
            }
            $meta['visual_boards'] = $boards;
        }
        return $meta;
    }

    public static function normalizeHeadingKey(string $heading): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $heading) ?: $heading;
        return trim(strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $ascii) ?? $ascii));
    }
}
