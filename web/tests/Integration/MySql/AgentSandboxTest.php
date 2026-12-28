<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Infrastructure\AfterResponse;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

/** The sandbox of the agent: the files of the thread go in, those it makes come back, and nothing stays behind. */
final class AgentSandboxTest extends ConversationTestCase
{
    /** One pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function testAJoinedFileIsGivenToTheSandboxOnce(): void
    {
        $id = $this->thread();
        $first = $this->drop($id, 'Ventes : été.csv', "mois;total\njuin;10\n");
        $second = $this->drop($id, 'Ventes : été.csv', "mois;total\njuin;11\n");
        $this->answers([$this->text('Lu.') + ['container' => 'container_1'], $this->text('Encore lu.')]);
        $this->say($id, 'Compare-les', [$first, $second]);
        $this->say($id, 'Et maintenant ?');

        self::assertSame(['Ventes été.csv', 'Ventes été (2).csv'], array_column($this->held(), 'name'), 'one name each, without what the provider refuses');
        self::assertSame([30 * 86400, 30 * 86400], array_column($this->held(), 'seconds'));
        [$one, $two] = array_map(static fn(array $r): array => json_decode($r['body'], true), $this->streamed());
        self::assertSame(['skills' => ['docx', 'pdf', 'pptx', 'xlsx']], ['skills' => array_column($one['container']['skills'], 'skill_id')]);
        self::assertArrayNotHasKey('id', $one['container']);
        self::assertSame('container_1', $two['container']['id'], 'the same computer from one message to the next, whatever its date');
        $given = array_keys($this->held());
        self::assertSame($given, array_column(self::blocks($one, 'container_upload'), 'file_id'));
        self::assertSame($given, array_column(self::blocks($two, 'container_upload'), 'file_id'), 'given once, named again');
        self::assertStringContainsString('$INPUT_DIR/Ventes été (2).csv', json_encode($one, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function testAFileMadeInTheSandboxComesBackAndLeavesTheProvider(): void
    {
        $id = $this->thread();
        $this->world(['files' => [
            'file_madeone0001' => ['name' => 'Bilan.xlsx', 'contents' => base64_encode('version 1')],
            'file_madetwo0002' => ['name' => 'Bilan.xlsx', 'contents' => base64_encode('version 2')],
        ]]);
        $this->answers([$this->made('file_madeone0001', 'file_madetwo0002', 'file_lostlost0003')]);
        $this->say($id, 'Fais-moi un Excel');

        self::assertSame([], $this->held(), 'the provider keeps none of them');
        $shown = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'][1];
        self::assertSame([], $shown['files']);
        self::assertSame(['Bilan.xlsx', ''], array_column($shown['generated_files'], 'filename'), 'the last of the two, then the one that could not be brought back');
        self::assertStringEndsWith('/generated-files/file_lostlost0003', $shown['generated_files'][1]['url']);
        $events = array_values(array_filter($this->events($id), static fn(array $e): bool => isset($e['data']['generated_files'])));
        self::assertEquals($shown['generated_files'], $events[0]['data']['generated_files'], 'the same, live');

        $file = $this->request('GET', $shown['generated_files'][0]['download_url'], $this->a->creator);
        self::assertSame('version 2', (string) $file->getBody());
        self::assertStringContainsString('attachment; filename="Bilan.xlsx"', $file->getHeaderLine('Content-Disposition'));
        self::assertSame(404, $this->request('GET', $shown['generated_files'][0]['url'], $this->a->admin)->getStatusCode(), 'nobody else reads it');

        // It made it: it is not told to read it as if the creator had joined it.
        $this->say($id, 'Merci');
        self::assertStringNotContainsString('attachment_id=', $this->streamed()[1]['body']);
    }

    public function testTheFilesOfAWorkAreTogetherUnderItsLastWords(): void
    {
        $id = $this->thread();
        $this->world(['files' => [
            'file_madeone0001' => ['name' => 'Bilan.pptx', 'contents' => base64_encode('un titre déborde')],
            'file_madetwo0002' => ['name' => 'Bilan.docx', 'contents' => base64_encode('un Word')],
            'file_madetwo0003' => ['name' => 'Bilan.pptx', 'contents' => base64_encode('corrigé')],
        ]]);
        $goesOn = static fn(string $tool, array $answer): array => ['stop_reason' => 'tool_use', 'content' => [...$answer['content'], ['type' => 'tool_use', 'id' => $tool, 'name' => 'find_tutorials', 'input' => []]]] + $answer;
        $this->answers([
            $goesOn('toolu_1', $this->made('file_madeone0001', 'file_madetwo0002')),
            $goesOn('toolu_2', $this->made('file_madetwo0003')),
            $this->text('Le Word et le PowerPoint sont prêts.'),
        ]);
        $this->say($id, 'Fais-moi le bilan en Word et en PowerPoint');

        $messages = $this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'];
        self::assertSame([[], [], [], ['Bilan.docx', 'Bilan.pptx']], array_map(static fn(array $m): array => array_column($m['generated_files'], 'filename'), $messages));
        self::assertSame('corrigé', (string) $this->request('GET', $messages[3]['generated_files'][1]['download_url'], $this->a->creator)->getBody());
        $live = [];
        foreach ($this->events($id) as $event) {
            if (isset($event['data']['generated_files'])) {
                $live[$event['data']['message_id']] = $event['data']['generated_files'];
            }
        }
        self::assertEquals(array_combine(array_column(array_slice($messages, 1), 'id'), array_column(array_slice($messages, 1), 'generated_files')), $live, 'the page open meanwhile shows the same');

        // Asked again: the answers go, and their files with them.
        $stored = fn(): int => (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM file f JOIN workspace w ON w.id = f.workspace_id WHERE f.object_key LIKE 'conversations/%'");
        self::assertSame(3, $stored());
        self::assertSame(202, $this->request('POST', "$this->base/$id/regenerate", $this->a->creator)->getStatusCode());
        self::assertSame(0, $stored());
        $this->service(AfterResponse::class)->run();
    }

    public function testADocumentAndAnEarlierFileAreOpenedInTheSandbox(): void
    {
        $id = $this->thread();
        $this->world(['files' => ['file_madeone0001' => ['name' => 'Bilan.xlsx', 'contents' => base64_encode('un classeur')]]]);
        $this->answers([
            $this->toolUse('toolu_1', 'write_document', ['title' => 'Note de cadrage', 'content' => "# Note\n\nLe texte."]),
            $this->made('file_madeone0001'),
            $this->toolUse('toolu_2', 'open_in_sandbox', []),
            $this->text('Voilà.'),
        ]);
        $this->say($id, 'Écris la note et le bilan');
        $this->say($id, 'Qu\'y a-t-il dans ce fil ?');
        $listed = json_decode($this->results('toolu_2'), true);
        self::assertSame(['Bilan.xlsx', 'toi'], [$listed['files'][0]['name'], $listed['files'][0]['made_by']]);
        self::assertSame('Note de cadrage', $listed['documents'][0]['title']);

        $ids = [$listed['documents'][0]['id'], $listed['files'][0]['id'], $listed['documents'][0]['id'], 'inconnu'];
        $this->answers([$this->toolUse('toolu_3', 'open_in_sandbox', ['ids' => $ids]), $this->text('Fait.')]);
        $this->say($id, 'Mets-les en Word');
        $opened = json_decode($this->results('toolu_3'), true);
        self::assertSame('$INPUT_DIR/Note de cadrage.md', $opened['files'][0]['path']);
        self::assertMatchesRegularExpression('~^\$INPUT_DIR/Bilan-[0-9a-f]{4}\.xlsx$~', $opened['files'][1]['path']);
        self::assertStringContainsString('inconnu', $opened['problems'][0]);
        self::assertSame(['Note de cadrage.md', basename($opened['files'][1]['path'])], array_column($this->held(), 'name'), 'the same document is given once');
        self::assertSame("# Note\n\nLe texte.", base64_decode(array_values($this->held())[0]['contents']));

        $asked = json_decode(array_last($this->streamed())['body'], true);
        $last = array_last($asked['messages'])['content'];
        self::assertSame(['tool_result', 'container_upload', 'container_upload', 'container_upload'], array_column($last, 'type'));
        self::assertSame(array_keys($this->held())[0], $last[1]['file_id']);
        // The creator has the document itself: its copy is not one more file.
        self::assertSame([[], []], [$this->message($id, 0)['files'], $this->message($id, 0)['generated_files']]);

        $this->answers([$this->toolUse('toolu_4', 'open_in_sandbox', ['ids' => [$listed['documents'][0]['id']]]), $this->text('Non.')]);
        $elsewhere = "/api/workspaces/{$this->a->id()}/conversations";
        $theirs = $this->json($this->request('POST', $elsewhere, $this->a->admin, []))['id'];
        $this->request('POST', "$elsewhere/$theirs/messages", $this->a->admin, ['text' => 'Ouvre-le']);
        $this->service(AfterResponse::class)->run();
        self::assertStringContainsString('introuvable', $this->results('toolu_4'), 'not the document of somebody else');
    }

    public function testItSeesItsPagesAndTheCreatorIsNotGivenThem(): void
    {
        $id = $this->thread();
        $pages = static fn(int $n): string => base64_encode("%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count {$n}/Kids[" . str_repeat('3 0 R ', $n)
            . "]>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 99 99]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        $this->world(['files' => [
            'file_madepng0001' => ['name' => 'controle-page.png', 'contents' => self::PNG],
            'file_madepdf0002' => ['name' => 'controle-note.pdf', 'contents' => $pages(2)],
            'file_madelong003' => ['name' => 'controle-long.pdf', 'contents' => $pages(21)],
            'file_madeword004' => ['name' => 'Note.docx', 'contents' => base64_encode('un Word')],
        ]]);
        $asks = $this->made('file_madepng0001', 'file_madepdf0002', 'file_madelong003', 'file_madeword004');
        $look = ['controle-page.png', 'controle-note.pdf', 'controle-long.pdf', 'Note.docx', 'absent.png'];
        $asks['content'][2] = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'look_at_files', 'input' => ['names' => $look]];
        $this->answers([['stop_reason' => 'tool_use'] + $asks, $this->text('La mise en page est bonne.')]);
        $this->say($id, 'Fais-moi la note en Word');

        $said = json_decode($this->results('toolu_1'), true);
        self::assertSame(['controle-page.png', 'controle-note.pdf'], array_column($said['files'], 'name'));
        self::assertStringContainsString('21 pages', $said['problems'][0]);
        self::assertStringContainsString('convertis-le', $said['problems'][1]);
        self::assertStringContainsString('pas encore là', $said['problems'][2]);
        $read = array_last(json_decode($this->streamed()[1]['body'], true)['messages'])['content'];
        self::assertSame(['tool_result'], array_column($read, 'type'), 'nothing beside the result: a command may still be waiting');
        self::assertSame(['text', 'image', 'document'], array_column($read[0]['content'], 'type'));
        self::assertSame(
            [['type' => 'file', 'file_id' => array_keys($this->held())[0]], ['type' => 'file', 'file_id' => array_keys($this->held())[1]]],
            array_column($read[0]['content'], 'source'),
        );
        self::assertSame(['Note.docx'], array_column($this->message($id, 2)['generated_files'], 'filename'), 'the creator gets the file, not the pages looked at');
    }

    public function testACommandAskedWithAFileThatIsNotThereYetIsAskedAgain(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('toolu_1', 'write_document', ['title' => 'Note', 'content' => 'Le texte.']), $this->text('Écrit.')]);
        $this->say($id, 'Écris la note');
        $note = $this->em()->getConnection()->fetchOne('SELECT BIN_TO_UUID(id) FROM conversation_document');
        $both = static fn(string $command, array $call): array => [
            ['type' => 'thinking', 'thinking' => 'Voyons.', 'signature' => 'sig'],
            ['type' => 'tool_use'] + $call,
            ['type' => 'server_tool_use', 'id' => $command, 'name' => 'bash_code_execution', 'input' => ['command' => 'cat /skills/docx/SKILL.md']],
        ];

        // Another tool: the command waits for its result, and runs then.
        $this->answers([
            $this->answer($both('srvtoolu_9', ['id' => 'toolu_2', 'name' => 'get_job_status', 'input' => []]), 'tool_use'),
            // The provider refuses anything else beside the result.
            $this->answer([['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_9', 'content' => ['type' => 'bash_code_execution_result', 'stdout' => 'lu', 'stderr' => '', 'return_code' => 0, 'content' => []]], ['type' => 'text', 'text' => 'Lu.']], 'end_turn'),
        ]);
        $this->say($id, 'Où en est-on ?');
        $sent = json_decode(array_last($this->streamed())['body'], true)['messages'];
        self::assertSame(['thinking', 'tool_use', 'server_tool_use'], array_column($sent[count($sent) - 2]['content'], 'type'));
        self::assertSame(['tool_result'], array_column(array_last($sent)['content'], 'type'));

        // A file for the sandbox goes beside the result: the command can no longer run.
        $this->answers([
            $this->answer($both('srvtoolu_10', ['id' => 'toolu_3', 'name' => 'open_in_sandbox', 'input' => ['ids' => [$note]]]), 'tool_use'),
            $this->text('La voilà.'),
        ]);
        $this->say($id, 'En Word');
        $sent = json_decode(array_last($this->streamed())['body'], true)['messages'];
        self::assertSame(['thinking', 'tool_use'], array_column($sent[count($sent) - 2]['content'], 'type'));
        self::assertSame(['tool_result', 'container_upload'], array_column(array_last($sent)['content'], 'type'));
        $gone = array_column(array_filter($this->events($id), static fn(array $e): bool => $e['type'] === 'message-gone'), 'data');
        self::assertSame(['srvtoolu_10'], array_column($gone, 'tool_use_id'), 'nor does the page say it ran');
        $shown = array_merge(...array_column($this->json($this->request('GET', "$this->base/$id", $this->a->creator))['messages'], 'tool_calls'));
        self::assertSame(['write_document', 'get_job_status', 'bash_code_execution', 'open_in_sandbox'], array_column($shown, 'name'));
    }

    public function testOnlyAModelWithASandboxIsOfferedIt(): void
    {
        $offered = static fn(array $body): array => array_column($body['tools'], 'name');
        $id = $this->thread();
        $this->say($id, 'Bonjour');
        self::assertContains('open_in_sandbox', $offered(json_decode($this->streamed()[0]['body'], true)));

        $this->openRouterModel();
        $this->creatorChat('openai/gpt-test');
        $png = (string) base64_decode(self::PNG);
        $files = [$this->drop($id, 'ecran.png', $png), $this->drop($id, 'archive.bin', str_repeat("\x00\xFF\x10\x9C", 16))];
        $this->request('POST', "$this->base/$id/messages", $this->a->creator, ['text' => 'Et lui ?', 'files' => $files]);
        $this->service(AfterResponse::class)->run();
        $body = json_decode($this->streamed()[1]['body'], true);
        self::assertSame('openai/gpt-test', $body['model']);
        self::assertSame([], array_intersect(['open_in_sandbox', 'look_at_files'], $offered($body)));
        self::assertArrayNotHasKey('container', $body);
        self::assertSame([], self::blocks($body, 'container_upload'));
        self::assertSame(base64_encode($png), self::blocks($body, 'image')[0]['source']['data']);
        self::assertStringContainsString('ne peut pas être lu', json_encode($body, JSON_UNESCAPED_UNICODE));
        self::assertSame([], $this->held());
        self::assertNotContains('open_in_sandbox', array_column($this->service(ConversationToolbox::class)->definitions(), 'name'), 'nor the voice');
    }

    public function testWhatTheProviderLostIsGivenAgain(): void
    {
        $id = $this->thread();
        $file = $this->drop($id, 'notes.txt', 'Mes notes');
        $this->answers([$this->text('Lu.') + ['container' => 'container_1']]);
        $this->say($id, 'Lis', [$file]);
        $old = array_key_first($this->held());

        $gone = static fn(int $status, string $why): array => ['broken' => ['status' => $status, 'error' => ['type' => 'not_found_error', 'message' => $why]]];
        $this->answers([
            $gone(404, "messages.0.content.2.container_upload: File `{$old}` not found."),
            $gone(400, 'container: the container container_1 has expired.'),
            $this->text('Relu.'),
        ]);
        $this->say($id, 'Relis');

        self::assertSame('Relu.', $this->message($id, 3)['text']);
        $last = json_decode(array_last($this->streamed())['body'], true);
        self::assertArrayNotHasKey('id', $last['container']);
        $new = array_column(self::blocks($last, 'container_upload'), 'file_id');
        self::assertCount(1, $new);
        self::assertNotSame($old, $new[0]);
        self::assertArrayHasKey($new[0], $this->held());
    }

    public function testADeletedThreadLeavesNoFileBehind(): void
    {
        $id = $this->thread();
        $file = $this->drop($id, 'notes.txt', 'Mes notes');
        $this->say($id, 'Lis', [$file]);
        self::assertCount(1, $this->held());
        $kept = $this->scope()->global(fn() => $this->em()->find(ConversationAttachmentEntity::class, new Id($file)))->getFile();
        $key = $kept->getObjectKey()->value;
        self::assertTrue($this->service(PrivateStorageInterface::class)->fileExists($key));

        self::assertSame(204, $this->request('DELETE', "$this->base/$id", $this->a->creator)->getStatusCode());
        $this->service(AfterResponse::class)->run();

        self::assertSame([], $this->held());
        self::assertFalse($this->service(PrivateStorageInterface::class)->fileExists($key));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM file WHERE object_key = ?', [$key]));
    }

    /**
     * An answer whose code made these files.
     *
     * @return array<string,mixed>
     */
    private function made(string ...$files): array
    {
        return $this->answer([
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'bash_code_execution', 'input' => ['command' => 'cp *.xlsx $OUTPUT_DIR/']],
            ['type' => 'bash_code_execution_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
                'type' => 'bash_code_execution_result', 'return_code' => 0, 'stdout' => '', 'stderr' => '',
                'content' => array_map(static fn(string $file): array => ['type' => 'bash_code_execution_output', 'file_id' => $file], $files),
            ]],
            ['type' => 'text', 'text' => 'Voici le fichier.'],
        ], 'end_turn');
    }

    /** What the model read as the result of a call. */
    private function results(string $toolUseId): string
    {
        foreach (array_reverse($this->streamed()) as $request) {
            foreach (self::blocks(json_decode($request['body'], true), 'tool_result') as $block) {
                if ($block['tool_use_id'] === $toolUseId) {
                    return is_array($block['content']) ? $block['content'][0]['text'] : $block['content'];
                }
            }
        }
        self::fail("No result for {$toolUseId}");
    }

    /**
     * @param array<string,mixed> $body
     * @return list<array<string,mixed>>
     */
    private static function blocks(array $body, string $type): array
    {
        return array_values(array_filter(
            array_merge(...array_map(static fn(array $m): array => $m['content'], $body['messages'])),
            static fn(array $b): bool => $b['type'] === $type,
        ));
    }

    /** @return array<string,mixed> */
    private function message(string $thread, int $at): array
    {
        return $this->json($this->request('GET', "$this->base/$thread", $this->a->creator))['messages'][$at];
    }
}
