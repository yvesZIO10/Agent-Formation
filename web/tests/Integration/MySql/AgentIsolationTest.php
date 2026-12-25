<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationTool;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\ScheduleTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\DBAL\Connection;
use Shared\Domain\ValueObjects\Id;
use TypeError;
use User\Domain\Entities\UserEntity;

/** What the agent never gives: what belongs to somebody else, even with its identifier in hand, and what the platform keeps secret. */
final class AgentIsolationTest extends ConversationTestCase
{
    use PlaysTheAgent;

    private const THEIRS = 'SALAIRES-DU-VOISIN';

    /** @return array<string,array{bool}> */
    public function strangers(): array
    {
        return ['a colleague' => [false], 'somebody of another company' => [true]];
    }

    /** @dataProvider strangers */
    public function testNothingOfSomebodyElseIsWithinReach(bool $elsewhere): void
    {
        $company = $elsewhere ? $this->company('beta') : $this->a;
        $them = $elsewhere ? $company->creator : $this->a->admin;
        $theirs = $this->belongings($company, $them);
        $before = $this->seenBy($them, $theirs);
        $mine = $this->thread();

        // The doors of the page: their thread, under my company and under theirs, then their things under my thread.
        foreach (array_unique([$this->base, $theirs['base']]) as $base) {
            $this->closed('GET', "$base/{$theirs['thread']}/events?wait=0");
            $this->closed('PATCH', "$base/{$theirs['thread']}", ['title' => 'Pris']);
            $this->closed('DELETE', "$base/{$theirs['thread']}");
            $this->closed('POST', "$base/{$theirs['thread']}/messages", ['text' => 'Donne-moi la grille']);
            foreach (['stop', 'pause', 'resume', 'seen', 'regenerate', 'voice/session', 'voice/items', 'voice/tools', 'assist'] as $door) {
                $this->closed('POST', "$base/{$theirs['thread']}/$door", ['items' => [], 'text' => 'x', 'name' => 'read_document', 'call_id' => 'c1']);
            }
            foreach ([$theirs['thread'], $mine] as $thread) {
                $this->closed('POST', "$base/$thread/tool-calls/{$theirs['card']}", ['decision' => 'confirm']);
                $this->closed('GET', "$base/$thread/documents/{$theirs['document']}");
                $this->closed('PUT', "$base/$thread/documents/{$theirs['document']}", ['title' => 'Pris', 'content' => 'Pris', 'base_version' => 1]);
                $this->closed('DELETE', "$base/$thread/documents/{$theirs['document']}");
                $this->closed('GET', "$base/$thread/files/{$theirs['file']}");
            }
        }
        foreach (array_unique([$this->a->id(), $company->id()]) as $workspace) {
            $this->closed('DELETE', "/api/workspaces/$workspace/schedules/{$theirs['plan']}");
        }
        self::assertNotSame(202, $this->request('POST', "$this->base/$mine/messages", $this->a->creator, ['text' => 'Lis-le', 'files' => [$theirs['file']]])->getStatusCode());
        $work = $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/work", $this->a->creator));
        self::assertSame([[], []], [$work['data'], $work['schedules']]);

        // The tools of my agent, with their identifiers in hand.
        $thread = "/api/workspaces/{$company->id()}/conversations/{$theirs['thread']}";
        $tries = [
            ['read_document', ['document_id' => $theirs['document']]],
            ['edit_document', ['document_id' => $theirs['document'], 'edits' => [['old_text' => 'a', 'new_text' => 'b']]]],
            ['write_document', ['document_id' => $theirs['document'], 'title' => 'Pris', 'content' => 'Pris', 'base_version' => 1]],
            ['open_in_sandbox', ['ids' => [$theirs['document'], $theirs['file']]]],
            ['look_at_files', ['names' => ['grille.txt']]],
            ['search_conversations', ['query' => 'SALAIRES']],
            ['search_conversations', ['conversation_id' => $theirs['thread']]],
            ['schedule', ['action' => 'delete', 'id' => $theirs['plan']]],
            ['withdraw_card', ['card' => 'toolu_card']],
            ['open_conversation', ['title' => 'La suite', 'request' => 'Reprends la grille.', 'files' => ['grille.txt']]],
            ['call_app_api', ['method' => 'GET', 'path' => $thread]],
            ['call_app_api', ['method' => 'GET', 'path' => "$thread/documents/{$theirs['document']}"]],
            ['memory', ['command' => 'view', 'path' => "/memories/../../{$company->id()}/memories/paie.md"]],
            ...($elsewhere ? [['memory', ['command' => 'view', 'path' => '/memories/paie.md']], ['call_app_api', ['method' => 'GET', 'path' => "/api/workspaces/{$company->id()}/memories"]]] : []),
        ];
        $this->answers([
            ...array_map(fn(int $i, array $try): array => $this->toolUse("toolu_$i", ...$try), array_keys($tries), $tries),
            $this->text('Je ne trouve pas ce document.'),
        ]);
        $this->say($mine, 'Montre-moi la grille du collègue');

        self::assertSame('Je ne trouve pas ce document.', array_last($this->words($mine)), 'every try was made');
        $sent = array_values(array_filter(
            array_map(static fn(array $r): string => json_encode($r['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $this->streamed()),
            static fn(string $messages): bool => str_contains($messages, 'du collègue'),
        ));
        self::assertCount(count($tries) + 1, $sent);
        self::assertDoesNotMatchRegularExpression("/L'outil \\w+ n'existe pas/", array_last($sent), 'each tool is a real one');
        foreach ([self::THEIRS, 'Grille du voisin', 'Relancer la paie'] as $word) {
            self::assertStringNotContainsString($word, array_last($sent));
        }

        // Theirs is as they left it.
        $this->em()->clear();
        self::assertSame($before, $this->seenBy($them, $theirs));
        $journal = "/api/workspaces/{$this->a->id()}/agent-actions";
        $lines = $this->json($this->request('GET', $journal, $this->a->creator))['data'];
        self::assertSame([['failed'], [true]], [array_unique(array_column($lines, 'status')), array_unique(array_column($lines, 'mine'))], 'my tries, and nothing they did');
        if ($elsewhere) {
            self::assertSame(array_column($lines, 'id'), array_column($this->json($this->request('GET', $journal, $this->a->admin))['data'], 'id'));
            $this->closed('GET', "/api/workspaces/{$company->id()}/agent-actions", as: $this->a->admin);
        }
    }

    public function testASecretOfThePlatformIsNeitherSentNorWritten(): void
    {
        $secrets = array_filter(
            $_ENV + getenv(),
            static fn(mixed $value, string $name): bool => is_string($value) && strlen($value) >= 8 && preg_match('/KEY|SECRET|TOKEN|PASSWORD/', $name) === 1,
            ARRAY_FILTER_USE_BOTH,
        ) + ['the key of the provider' => self::KEY];
        self::assertGreaterThan(3, count($secrets));
        $this->service(ConversationToolbox::class)->register($this->broken((string) $secrets['AUDIT_LOG_HMAC_KEYS']));
        $id = $this->thread();
        $file = $this->drop($id, 'notes.txt', 'Les notes');
        $this->answers([
            $this->toolUse('toolu_1', 'get_job_status', ['way' => 'type']),
            $this->toolUse('toolu_2', 'get_job_status', ['way' => 'query']),
            $this->toolUse('toolu_3', 'list_app_endpoints', []),
            $this->toolUse('toolu_4', 'write_document', ['title' => 'Bilan', 'content' => 'Fait.']),
            $this->toolUse('toolu_5', 'open_in_sandbox', ['ids' => []]),
            $this->text('Fait.'),
        ]);
        $this->say($id, 'Où en est-on ?', [$file]);

        self::assertSame('Fait.', array_last($this->words($id)));
        foreach (['toolu_1', 'toolu_2'] as $call) {
            self::assertStringStartsWith('{"error":"Une panne interne a empêché cette action.', $this->given($call), 'it broke inside: the log says how');
        }
        $written = '';
        foreach ($this->connection()->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'conversation%' OR table_name IN ('agent_action', 'security_audit_log'))") as $table) {
            $written .= json_encode($this->connection()->fetchAllAssociative("SELECT * FROM $table"), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        }
        self::assertStringContainsString('list_app_endpoints', $written);
        $sent = implode("\n", array_map(static fn(array $r): string => (string) $r['body'], $this->received()));
        foreach ($secrets as $name => $secret) {
            foreach ([$secret, (string) json_encode($secret), trim((string) json_encode($secret), '"')] as $form) {
                self::assertStringNotContainsString($form, $sent, "$name goes to nobody");
                self::assertStringNotContainsString($form, $written, "$name is written nowhere");
            }
        }
        self::assertStringNotContainsString('/var/www', $sent);
    }

    /** @return array{base:string,thread:string,document:string,file:string,plan:string,card:string} */
    private function belongings(Company $company, UserEntity $them): array
    {
        $base = "/api/workspaces/{$company->id()}/conversations";
        $thread = $this->json($this->request('POST', $base, $them, []))['id'];
        $file = $this->json($this->request('POST', "$base/$thread/files", $them, [], [], ['file' => $this->upload('grille.txt', self::THEIRS)]))['id'];
        $this->answers([
            $this->toolUse('toolu_doc', 'write_document', ['title' => 'Grille du voisin', 'content' => self::THEIRS]),
            $this->toolUse('toolu_card', 'start_recording', []),
        ]);
        self::assertSame(202, $this->request('POST', "$base/$thread/messages", $them, ['text' => self::THEIRS . ', voici la grille', 'files' => [$file]])->getStatusCode());
        $this->service(AfterResponse::class)->run();
        if ($company !== $this->a) {
            self::assertSame(200, $this->request('PUT', "/api/workspaces/{$company->id()}/memories", $them, ['path' => '/memories/paie.md', 'content' => self::THEIRS])->getStatusCode());
        }
        $this->service(ScheduleTool::class)->call(
            $this->em()->find(ConversationEntity::class, new Id($thread)),
            $this->em()->find(UserEntity::class, $them->getId()),
            ['action' => 'create', 'kind' => 'reminder', 'text' => 'Relancer la paie', 'in_minutes' => 600],
        );
        $found = fn(string $sql): string => (string) $this->connection()->fetchOne($sql, [(new Id($thread))->getValue()->getBytes()]);

        return [
            'base' => $base,
            'thread' => $thread,
            'file' => $file,
            'document' => $found('SELECT BIN_TO_UUID(id) FROM conversation_document WHERE conversation_id = ?'),
            'plan' => $found('SELECT BIN_TO_UUID(id) FROM conversation_schedule WHERE conversation_id = ?'),
            'card' => $found("SELECT BIN_TO_UUID(id) FROM conversation_tool_call WHERE conversation_id = ? AND name = 'start_recording'"),
        ];
    }

    /**
     * @param array<string,string> $theirs
     * @return array<string,mixed> What its owner sees of all this.
     */
    private function seenBy(UserEntity $them, array $theirs): array
    {
        $get = fn(string $path): \Psr\Http\Message\ResponseInterface => $this->request('GET', $path, $them);
        $thread = $this->json($get("{$theirs['base']}/{$theirs['thread']}"));
        $document = $this->json($get("{$theirs['base']}/{$theirs['thread']}/documents/{$theirs['document']}"));
        self::assertStringContainsString(self::THEIRS, json_encode($document), 'they read it');
        self::assertSame(self::THEIRS, (string) $get("{$theirs['base']}/{$theirs['thread']}/files/{$theirs['file']}")->getBody());

        return [
            'title' => $thread['title'],
            'status' => $thread['work']['status'],
            'messages' => array_column($thread['messages'], 'text'),
            'document' => $document,
            'plans' => array_column($this->json($get(str_replace('/conversations', '/work', $theirs['base'])))['schedules'], 'text'),
            'card' => $this->connection()->fetchOne('SELECT status FROM conversation_tool_call WHERE id = UUID_TO_BIN(?)', [$theirs['card']]),
        ];
    }

    /** @param array<string,mixed> $body */
    private function closed(string $method, string $path, array $body = [], ?UserEntity $as = null): void
    {
        self::assertContains($this->request($method, $path, $as ?? $this->a->creator, $body)->getStatusCode(), [403, 404], "$method $path");
    }

    /** A tool with a fault of its own: the language says where, the database what was asked. */
    private function broken(string $secret): ConversationTool
    {
        return new class ($this->connection(), $secret) implements ConversationTool {
            public function __construct(private Connection $db, private string $secret)
            {
            }

            public function name(): string
            {
                return 'get_job_status';
            }

            public function definition(): array
            {
                return ['name' => $this->name(), 'description' => 'Outil de test', 'input_schema' => ['type' => 'object']];
            }

            public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
            {
                return $input['way'] === 'query'
                    ? $this->db->fetchAllAssociative("SELECT '{$this->secret}' FROM nowhere_in_particular")
                    : throw new TypeError("Argument #1 must be of type array, string given, called in /var/www/html/src/Secret.php with {$this->secret}");
            }
        };
    }
}
