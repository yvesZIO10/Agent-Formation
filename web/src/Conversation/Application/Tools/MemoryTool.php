<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Infrastructure\MediaStore;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ConversationTool;
use Conversation\Application\ShownByServer;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Persistent cross-session workspace memory implementing Anthropic's native Claude Code
 * `memory_20250818` tool protocol (`/memories/...` directory with `view`, `create`,
 * `str_replace`, `insert`, `delete`, `rename`), backed privately per workspace in S3/R2/SeaweedFS.
 *
 * Lets Claude remember company brand rules, voice preferences, target audience, recurring
 * terminology, and artistic choices across every conversation — strictly isolated per workspace.
 */
final class MemoryTool implements ConversationTool, AgentToolInterface, ConfirmedWhen, ShownByServer
{
    public const MAX_FILES = 40;
    public const MAX_FILE_BYTES = 32 * 1024;
    private const ROOT = '/memories';

    /** The folder of the ways of working of the company: told by their first line, opened when they serve. */
    public const KNOW_HOW = 'savoir-faire/';

    public function __construct(private MediaStore $store)
    {
    }

    public function name(): string
    {
        return 'memory';
    }

    /**
     * Ours, for every model: with the one of the provider comes an order of its own (« record status / progress in your
     * memory, assume interruption ») and the memory of the company filled up with the progress of each work.
     */
    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "La mémoire de l'entreprise, gardée d'une conversation à l'autre dans des fichiers sous `/memories`, que le créateur peut lire et effacer. "
                . "Note ce qui resservira : préférences, charte, ton, voix, public, vocabulaire, règles, décisions durables ; un sujet par fichier, au nom parlant, en complétant celui qui existe. "
                . "Un savoir-faire, la méthode d'un travail qui revient, va dans `/memories/savoir-faire/<nom>.md`, au nom parlant et avec ses accents (`fiche-sécurité.md`) : la première ligne dit quand l'utiliser, c'est la seule que tu verras sans l'ouvrir ; puis les étapes, ce qu'il faut vérifier, et le modèle ou le document à reprendre s'il y en a un. "
                . "N'y mets ni l'avancement d'un travail, ni le contenu d'un document, ni un mot de passe ou une clé. "
                . "`create` écrit un nouveau fichier ; `delete` attend l'accord du créateur, car toute l'entreprise perd ce fichier.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'command' => ['type' => 'string', 'enum' => ['view', 'create', 'str_replace', 'insert', 'delete', 'rename']],
                    'path' => ['type' => 'string', 'description' => 'Chemin sous /memories, ex. /memories ou /memories/charte.md'],
                    'view_range' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 2, 'maxItems' => 2],
                    'file_text' => ['type' => 'string'],
                    'old_str' => ['type' => 'string'],
                    'new_str' => ['type' => 'string'],
                    'insert_line' => ['type' => 'integer'],
                    'insert_text' => ['type' => 'string'],
                    'old_path' => ['type' => 'string'],
                    'new_path' => ['type' => 'string'],
                ],
                'required' => ['command'],
            ],
        ];
    }

    /**
     * Compact listing of existing `/memories` files for the workspace, injected at turn start
     * so Claude immediately knows what persistent knowledge is available without extra round-trips.
     */
    public function promptSummary(WorkspaceEntity $workspace): string
    {
        $files = $this->listing($workspace);

        return $files === [] ? '' : "\n\n" . $this->contents($workspace, $files, 0);
    }

    /** @return list<array{path:string,size:int,modified:?string}> The files of the memory, the latest first. */
    public function listing(WorkspaceEntity $workspace): array
    {
        if (!$this->store->isConfigured()) {
            return [];
        }
        $prefix = $this->prefix($workspace);
        $files = [];
        foreach ($this->store->listKeys($prefix, self::MAX_FILES) as $item) {
            $rel = substr($item['key'], strlen($prefix));
            if ($rel !== '') {
                $files[] = ['path' => $rel, 'size' => $item['size'], 'modified' => $item['modified']];
            }
        }
        usort($files, static fn(array $a, array $b): int => strcmp((string) $b['modified'], (string) $a['modified']) ?: strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * The memory as the agent is told it: the files themselves as long as they fit, then their names.
     *
     * @param list<array{path:string,size:int,modified:?string}> $files
     */
    public function contents(WorkspaceEntity $workspace, array $files, int $bytes): string
    {
        $lines = ["Mémoire de l'entreprise, gardée d'une conversation à l'autre (dossier /memories, outil `memory`) :"];
        foreach ($files as $file) {
            $whole = $file['size'] > 0 && $file['size'] <= $bytes;
            $bytes -= $whole ? $file['size'] : 0;
            $lines[] = $whole
                ? "--- /memories/{$file['path']}\n" . trim($this->store->read($this->prefix($workspace) . $file['path']))
                : "--- /memories/{$file['path']} (" . self::humanSize($file['size']) . ', à lire si utile)';
        }

        return implode("\n", $lines);
    }

    /**
     * The ways of working, each by its first line: the agent opens the one the work asks for.
     *
     * ponytail: one read each, when they changed for a thread. Their first lines in a table if companies keep dozens.
     *
     * @param list<array{path:string,size:int,modified:?string}> $files Those of the folder KNOW_HOW.
     */
    public function knowHow(WorkspaceEntity $workspace, array $files): string
    {
        $lines = ["Savoir-faire de l'entreprise, la façon dont elle mène un travail qui revient. Avant un de ces travaux, ouvre le sien avec `memory` et suis-le :"];
        foreach ($files as $file) {
            $first = explode("\n", trim($this->store->read($this->prefix($workspace) . $file['path'])), 2)[0];
            $lines[] = "- /memories/{$file['path']} : " . mb_strimwidth(ltrim($first, '#* '), 0, 200, '…');
        }

        return implode("\n", $lines);
    }

    /**
     * Lists all memory files for the workspace UI panel (with content preview).
     *
     * @return list<array{path: string, name: string, size: int, updated_at: ?string, preview: string}>
     */
    public function listWorkspaceFiles(WorkspaceEntity $workspace): array
    {
        if (!$this->store->isConfigured()) {
            return [];
        }
        $prefix = $this->prefix($workspace);
        $items = $this->store->listKeys($prefix, self::MAX_FILES);
        $out = [];
        foreach ($items as $item) {
            $rel = substr($item['key'], strlen($prefix));
            if ($rel === '') {
                continue;
            }
            $raw = $this->store->read($item['key']);
            $out[] = [
                'path' => self::ROOT . '/' . $rel,
                'name' => $rel,
                'size' => (int) $item['size'],
                'updated_at' => $item['modified'] ?? null,
                'preview' => mb_substr(trim($raw), 0, 200),
            ];
        }

        return $out;
    }

    public function readWorkspaceFile(WorkspaceEntity $workspace, string $path): ?string
    {
        if (!$this->store->isConfigured()) {
            return null;
        }
        $rel = self::normalizePath($path, allowRoot: false);
        $key = $this->prefix($workspace) . $rel;
        if ($this->store->size($key) === null) {
            return null;
        }

        return $this->store->read($key);
    }

    /** @return array{path: string, name: string, size: int} */
    public function writeWorkspaceFile(WorkspaceEntity $workspace, string $path, string $content): array
    {
        if (!$this->store->isConfigured()) {
            throw new RuntimeException("Le stockage mémoire n'est pas configuré sur cette plateforme.");
        }
        $rel = self::normalizePath($path, allowRoot: false);
        if (strlen($content) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Fichier mémoire trop volumineux (max 32 Ko).');
        }
        $prefix = $this->prefix($workspace);
        $key = $prefix . $rel;
        if ($this->store->size($key) === null && count($this->store->listKeys($prefix, self::MAX_FILES)) >= self::MAX_FILES) {
            throw new RuntimeException('Limite de ' . self::MAX_FILES . ' fichiers mémoire atteinte.');
        }
        $this->store->put($key, $content, 'text/plain; charset=utf-8');

        return ['path' => self::ROOT . '/' . $rel, 'name' => $rel, 'size' => strlen($content)];
    }

    public function deleteWorkspaceFile(WorkspaceEntity $workspace, string $path): bool
    {
        if (!$this->store->isConfigured()) {
            return false;
        }
        $rel = self::normalizePath($path, allowRoot: false);
        $key = $this->prefix($workspace) . $rel;
        if ($this->store->size($key) === null) {
            return false;
        }
        $this->store->delete($key);

        return true;
    }

    /** The whole company loses a file, and nothing brings it back. */
    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        return self::command($input) === 'delete';
    }

    /** What would be lost is read before it is. */
    public function shown(ConversationEntity $conversation, array $input): array
    {
        if (self::command($input) !== 'delete') {
            return $input;
        }
        $path = self::ROOT . '/' . self::normalizePath((string) ($input['path'] ?? ''), allowRoot: false);

        return ['command' => 'delete', 'path' => $path, 'lost' => $this->readWorkspaceFile($conversation->getWorkspace(), $path)
            ?? throw new RuntimeException("{$path} n'est pas un fichier de la mémoire. Un dossier s'efface fichier par fichier.")];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->runInWorkspace($conversation->getWorkspace(), $input);
    }

    public function execute(AgentContext $context, array $input): array
    {
        if (self::command($input) === 'delete') {
            throw new RuntimeException("Ici, rien ne s'efface de la mémoire de l'entreprise : le créateur le fait dans une conversation, ou dans « Mémoire de l'entreprise ».");
        }

        return $this->runInWorkspace($context->workspace, $input);
    }

    /** @param array<string,mixed> $input */
    private static function command(array $input): string
    {
        return is_string($input['command'] ?? null) ? strtolower(trim($input['command'])) : '';
    }

    /** @param array<string,mixed> $input */
    private function runInWorkspace(WorkspaceEntity $workspace, array $input): array
    {
        if (!$this->store->isConfigured()) {
            throw new RuntimeException("Le stockage mémoire n'est pas configuré sur cette plateforme.");
        }
        $cmd = self::command($input);

        $output = match ($cmd) {
            'view' => $this->view($workspace, $input),
            'create' => $this->create($workspace, $input),
            'str_replace' => $this->strReplace($workspace, $input),
            'insert' => $this->insert($workspace, $input),
            'delete' => $this->delete($workspace, $input),
            'rename' => $this->rename($workspace, $input),
            default => throw new RuntimeException("Commande mémoire inconnue : {$cmd}. Utilise view, create, str_replace, insert, delete ou rename."),
        };

        return ['output' => $output];
    }

    /** @param array<string,mixed> $input */
    private function view(WorkspaceEntity $workspace, array $input): string
    {
        $rawPath = is_string($input['path'] ?? null) && trim($input['path']) !== '' ? trim($input['path']) : self::ROOT;
        $rel = $this->normalizePath($rawPath, allowRoot: true);
        $prefix = $this->prefix($workspace);

        // Directory listing for `/memories` or any sub-folder prefix
        if ($rel === '' || str_ends_with($rawPath, '/')) {
            $dirPrefix = $prefix . ($rel === '' ? '' : rtrim($rel, '/') . '/');
            $items = $this->store->listKeys($dirPrefix, self::MAX_FILES);
            if ($items === []) {
                return "Directory /memories" . ($rel === '' ? '' : "/{$rel}") . " is empty.";
            }
            $lines = ["Here are the files in /memories" . ($rel === '' ? '' : "/{$rel}") . ":"];
            foreach ($items as $it) {
                $sub = substr($it['key'], strlen($prefix));
                $lines[] = self::humanSize($it['size']) . "\t/memories/" . $sub;
            }

            return implode("\n", $lines);
        }

        $key = $prefix . $rel;
        if ($this->store->size($key) === null) {
            // Check if it is a virtual directory containing files
            $subItems = $this->store->listKeys($key . '/', self::MAX_FILES);
            if ($subItems !== []) {
                $lines = ["Here are the files in /memories/{$rel}:"];
                foreach ($subItems as $it) {
                    $sub = substr($it['key'], strlen($prefix));
                    $lines[] = self::humanSize($it['size']) . "\t/memories/" . $sub;
                }

                return implode("\n", $lines);
            }

            return "The path /memories/{$rel} does not exist. Please provide a valid path.";
        }

        $content = $this->store->read($key);
        $allLines = explode("\n", str_replace("\r\n", "\n", $content));
        $total = count($allLines);
        $start = 1;
        $end = $total;
        if (is_array($input['view_range'] ?? null) && count($input['view_range']) === 2) {
            $start = max(1, (int) $input['view_range'][0]);
            $rEnd = (int) $input['view_range'][1];
            $end = $rEnd === -1 ? $total : min($total, max($start, $rEnd));
        }

        $out = ["Here's the content of /memories/{$rel} with line numbers:"];
        for ($i = $start; $i <= $end; $i++) {
            $out[] = sprintf("%6d\t%s", $i, $allLines[$i - 1] ?? '');
        }

        return implode("\n", $out);
    }

    /** @param array<string,mixed> $input */
    private function create(WorkspaceEntity $workspace, array $input): string
    {
        $rel = $this->normalizePath((string) ($input['path'] ?? ''), allowRoot: false);
        $text = is_string($input['file_text'] ?? null) ? $input['file_text'] : '';
        if (strlen($text) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Un fichier mémoire ne peut pas dépasser 32 Ko.');
        }
        $prefix = $this->prefix($workspace);
        $key = $prefix . $rel;
        if ($this->store->size($key) !== null) {
            throw new RuntimeException("Le fichier /memories/{$rel} existe déjà : lis-le, puis complète-le ou corrige-le avec insert ou str_replace.");
        }
        if (count($this->store->listKeys($prefix, self::MAX_FILES + 1)) >= self::MAX_FILES) {
            throw new RuntimeException('Limite atteinte (' . self::MAX_FILES . ' fichiers mémoire). Supprime ou fusionne un fichier existant.');
        }
        $this->store->put($key, $text, 'text/plain; charset=utf-8');

        return "File created successfully at: /memories/{$rel}";
    }

    /** @param array<string,mixed> $input */
    private function strReplace(WorkspaceEntity $workspace, array $input): string
    {
        $rel = $this->normalizePath((string) ($input['path'] ?? ''), allowRoot: false);
        $old = is_string($input['old_str'] ?? null) ? $input['old_str'] : '';
        $new = is_string($input['new_str'] ?? null) ? $input['new_str'] : '';
        if ($old === '') {
            throw new RuntimeException('old_str est requis pour str_replace.');
        }
        $key = $this->prefix($workspace) . $rel;
        if ($this->store->size($key) === null) {
            throw new RuntimeException("Le fichier /memories/{$rel} n'existe pas.");
        }
        $content = $this->store->read($key);
        $count = substr_count($content, $old);
        if ($count === 0) {
            throw new RuntimeException("No replacement was performed: old_str did not appear verbatim in /memories/{$rel}.");
        }
        if ($count > 1) {
            throw new RuntimeException("No replacement was performed: multiple occurrences ({$count}) of old_str in /memories/{$rel}. Provide more context.");
        }
        $updated = str_replace($old, $new, $content);
        if (strlen($updated) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Un fichier mémoire ne peut pas dépasser 32 Ko.');
        }
        $this->store->put($key, $updated, 'text/plain; charset=utf-8');

        return "The memory file /memories/{$rel} has been edited.";
    }

    /** @param array<string,mixed> $input */
    private function insert(WorkspaceEntity $workspace, array $input): string
    {
        $rel = $this->normalizePath((string) ($input['path'] ?? ''), allowRoot: false);
        $line = is_int($input['insert_line'] ?? null) ? $input['insert_line'] : 0;
        $text = is_string($input['insert_text'] ?? null) ? $input['insert_text'] : '';
        $key = $this->prefix($workspace) . $rel;
        if ($this->store->size($key) === null) {
            throw new RuntimeException("Le fichier /memories/{$rel} n'existe pas.");
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $this->store->read($key)));
        $pos = max(0, min(count($lines), $line));
        array_splice($lines, $pos, 0, explode("\n", str_replace("\r\n", "\n", rtrim($text, "\n"))));
        $updated = implode("\n", $lines);
        if (strlen($updated) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Un fichier mémoire ne peut pas dépasser 32 Ko.');
        }
        $this->store->put($key, $updated, 'text/plain; charset=utf-8');

        return "The file /memories/{$rel} has been edited.";
    }

    /** @param array<string,mixed> $input */
    private function delete(WorkspaceEntity $workspace, array $input): string
    {
        $path = (string) ($input['path'] ?? '');
        if ($this->readWorkspaceFile($workspace, $path) !== ($input['lost'] ?? null)) {
            throw new RuntimeException("{$path} a changé depuis la demande : relis-le, puis propose de nouveau de l'effacer si c'est toujours utile.");
        }
        $this->deleteWorkspaceFile($workspace, $path);

        return "Successfully deleted {$path}";
    }

    /** @param array<string,mixed> $input */
    private function rename(WorkspaceEntity $workspace, array $input): string
    {
        $oldRel = $this->normalizePath((string) ($input['old_path'] ?? ''), allowRoot: false);
        $newRel = $this->normalizePath((string) ($input['new_path'] ?? ''), allowRoot: false);
        $prefix = $this->prefix($workspace);
        $oldKey = $prefix . $oldRel;
        $newKey = $prefix . $newRel;
        if ($this->store->size($oldKey) === null) {
            throw new RuntimeException("Le fichier /memories/{$oldRel} n'existe pas.");
        }
        if ($this->store->size($newKey) !== null) {
            throw new RuntimeException("La destination /memories/{$newRel} existe déjà.");
        }
        $content = $this->store->read($oldKey);
        $this->store->put($newKey, $content, 'text/plain; charset=utf-8');
        $this->store->delete($oldKey);

        return "Successfully renamed /memories/{$oldRel} to /memories/{$newRel}";
    }

    private function prefix(WorkspaceEntity $workspace): string
    {
        return 'workspaces/' . $workspace->getId() . '/memories/';
    }

    /**
     * Strictly validates that the path resides under `/memories` with zero traversal segments.
     */
    public static function normalizePath(string $raw, bool $allowRoot): string
    {
        $p = str_replace('\\', '/', trim($raw));
        if ($p === '' || $p === self::ROOT || $p === self::ROOT . '/') {
            if ($allowRoot) {
                return '';
            }
            throw new RuntimeException('Indique un chemin de fichier sous /memories (ex. /memories/charte.md).');
        }
        if (!str_starts_with($p, self::ROOT . '/')) {
            throw new RuntimeException('Tous les chemins mémoire doivent commencer par /memories/.');
        }
        $rel = trim(substr($p, strlen(self::ROOT . '/')), '/');
        if ($rel === '') {
            if ($allowRoot) {
                return '';
            }
            throw new RuntimeException('Indique un nom de fichier valide sous /memories/.');
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..' || preg_match('/\A[\p{L}\p{N}._-]{1,64}\z/u', $seg) !== 1) {
                throw new RuntimeException("Chemin mémoire invalide : {$raw}");
            }
        }
        if (strlen($rel) > 160) {
            throw new RuntimeException('Chemin mémoire trop long.');
        }

        return $rel;
    }

    private static function humanSize(int $bytes): string
    {
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' Ko';
        }

        return $bytes . ' o';
    }
}
