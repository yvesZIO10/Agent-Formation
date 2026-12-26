<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\OrganizationRoles;
use Assistant\Application\SopStudio;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ConversationContext;
use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * A process kept for some roles is closed to the other creators whatever the way in: its item, its file, the list,
 * the search, the agent. The owner, an administrator, its author and those roles still read it.
 */
final class RestrictedSopTest extends AssistantTestCase
{
    private const SECRET = 'Le plafond confidentiel des indemnités de départ est de 48000 francs.';
    private const COMMON = 'Le plafond ordinaire des indemnités de repas est de 5000 francs.';

    private string $base;
    private UserEntity $stranger;
    private UserEntity $hr;
    private string $secret;
    private string $common;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}/knowledge";
        // The oral roleplays come with the Pro plan.
        $this->connection()->executeStatement('UPDATE plan_snapshot SET tier = ? WHERE id = ?', [PlanEntitlements::TIER_PRO, $this->c->subscription->getPlan()->getId()->getValue()->getBytes()]);
        $this->stranger = $this->creator('stranger@agent.test');
        $this->hr = $this->creator('hr@agent.test');
        $role = $this->service(OrganizationRoles::class)->create($this->c->workspace, ['name' => 'RH', 'member_ids' => [(string) $this->hr->getId()]]);

        $this->common = $this->process('Notes de repas', self::COMMON);
        $this->secret = $this->process('Départs négociés', self::SECRET, ['paie-secrete']);
        $ruled = $this->request('PUT', "$this->base/sop/$this->secret/access", $this->c->creator, ['rules' => [
            ['grantee_type' => 'role', 'grantee_id' => $role['id'], 'level' => 'read'],
        ]]);
        self::assertSame(200, $ruled->getStatusCode(), (string) $ruled->getBody());
    }

    public function testTheRoutesOfTheBaseRefuseIt(): void
    {
        foreach ($this->readers() as $who => $reader) {
            $item = $this->request('GET', "$this->base/items/$this->secret", $reader);
            self::assertSame(200, $item->getStatusCode(), $who);
            self::assertStringContainsString('48000', $this->json($item)['data']['extracted_text'], $who);
            self::assertStringContainsString('48000', (string) $this->request('GET', "$this->base/items/$this->secret/file", $reader)->getBody(), $who);
            self::assertEqualsCanonicalizing([$this->secret, $this->common], $this->listed($reader), $who);
            self::assertContains($this->secret, $this->found($reader), $who);
        }

        $item = $this->request('GET', "$this->base/items/$this->secret", $this->stranger);
        self::assertSame(403, $item->getStatusCode());
        self::assertStringNotContainsString('48000', (string) $item->getBody());
        self::assertSame(404, $this->request('GET', "$this->base/items/$this->secret/file", $this->stranger)->getStatusCode());
        self::assertSame([$this->common], $this->listed($this->stranger));
        self::assertStringNotContainsString('paie-secrete', (string) $this->request('GET', $this->base, $this->stranger)->getBody(), 'nor by its tags');
        self::assertSame([$this->common], $this->found($this->stranger));

        // Without rules, a process stays open to every creator.
        self::assertSame(200, $this->request('GET', "$this->base/items/$this->common", $this->stranger)->getStatusCode());
        self::assertSame(200, $this->request('GET', "$this->base/items/$this->common/file", $this->stranger)->getStatusCode());
    }

    public function testNobodyOpensItToThemselves(): void
    {
        $shared = $this->request('PATCH', "$this->base/items/$this->secret", $this->stranger, ['learner_visible' => true]);
        self::assertSame(422, $shared->getStatusCode());
        self::assertSame(422, $this->request('DELETE', "$this->base/items/$this->secret", $this->stranger)->getStatusCode());
        self::assertSame(403, $this->request('GET', "$this->base/items/$this->secret", $this->stranger)->getStatusCode());
        self::assertSame(200, $this->request('PATCH', "$this->base/items/$this->common", $this->stranger, ['pinned' => true])->getStatusCode());
        self::assertSame(200, $this->request('PATCH', "$this->base/items/$this->secret", $this->c->creator, ['pinned' => true])->getStatusCode());
    }

    public function testTheAgentDoesNotReadItForThem(): void
    {
        foreach ($this->readers() as $who => $reader) {
            [$read, $failed] = $this->tool($reader, 'use_knowledge_asset', ['action' => 'read', 'item_id' => $this->secret]);
            self::assertFalse($failed, $who);
            self::assertStringContainsString('48000', $read['text'], $who);
            self::assertStringContainsString('48000', $this->all($this->tool($reader, 'search_knowledge_base', ['query' => 'plafond indemnités'])), $who);
            self::assertStringContainsString('$INPUT_DIR', $this->all($this->tool($reader, 'open_in_sandbox', ['ids' => [$this->secret]])), $who);
            self::assertStringContainsString('48000', $this->all($this->tool($reader, 'draft_roleplay_from_sop', ['sop_id' => $this->secret])), $who);
            self::assertStringContainsString('Départs négociés', $this->told($reader), $who);
        }

        self::assertTrue($this->tool($this->stranger, 'use_knowledge_asset', ['action' => 'read', 'item_id' => $this->secret])[1]);
        self::assertTrue($this->tool($this->stranger, 'open_in_sandbox', ['ids' => [$this->secret]])[1]);
        self::assertTrue($this->tool($this->stranger, 'draft_roleplay_from_sop', ['sop_id' => $this->secret])[1]);
        self::assertTrue($this->tool($this->stranger, 'draft_roleplay_from_sop', ['sop_id' => 'Départs négociés'])[1], 'nor by its title');
        $search = $this->tool($this->stranger, 'search_knowledge_base', ['query' => 'plafond indemnités']);
        self::assertStringNotContainsString('48000', $this->all($search));
        self::assertStringContainsString('5000 francs', $this->all($search));
        $told = $this->told($this->stranger);
        self::assertStringNotContainsString('Départs négociés', $told);
        self::assertStringContainsString('Notes de repas', $told);
        self::assertStringContainsString('5000 francs', $this->tool($this->stranger, 'use_knowledge_asset', ['action' => 'read', 'item_id' => $this->common])[0]['text']);
    }

    public function testThePicturesOfItsDocumentFollowIt(): void
    {
        $kept = $this->picture($this->secret, 'Barème secret');
        $open = $this->picture($this->common, 'Barème repas');
        foreach ($this->readers() as $who => $reader) {
            self::assertSame([200, 200], $this->opened($reader, $kept), $who);
            self::assertEqualsCanonicalizing([$this->secret, $this->common, $kept, $open], $this->listed($reader), $who);
            self::assertStringContainsString($kept, $this->all($this->tool($reader, 'use_knowledge_asset', ['action' => 'list_assets'])), $who);
            self::assertStringContainsString($kept, $this->all($this->tool($reader, 'search_knowledge_base', ['query' => 'barème'])), $who);
        }

        self::assertSame([403, 404], $this->opened($this->stranger, $kept));
        self::assertSame([200, 200], $this->opened($this->stranger, $open));
        self::assertEqualsCanonicalizing([$this->common, $open], $this->listed($this->stranger));
        foreach ([['use_knowledge_asset', ['action' => 'list_assets']], ['search_knowledge_base', ['query' => 'barème']]] as [$name, $input]) {
            $answer = $this->all($this->tool($this->stranger, $name, $input));
            self::assertStringNotContainsString('Barème secret', $answer, $name);
            self::assertStringContainsString($open, $answer, $name);
        }
        self::assertStringNotContainsString('Barème secret', $this->told($this->stranger));

        // Placed by one of its readers in a process open to all, it is read there.
        $draft = fn(string $text): int => $this->request('PATCH', "$this->base/sop/$this->common", $this->c->creator, ['draft_markdown' => $text])->getStatusCode();
        self::assertSame(200, $draft("## Règle\n\n![Barème]($this->base/items/$kept/file)"));
        self::assertSame([200, 200], $this->opened($this->stranger, $kept));
        self::assertSame(200, $draft("## Règle\n\nSans image."));
        self::assertSame([403, 404], $this->opened($this->stranger, $kept));

        // Its process gone, it does not open; that of a process without rules stays.
        foreach ([$this->secret, $this->common] as $process) {
            self::assertSame(204, $this->request('DELETE', "$this->base/items/$process", $this->c->creator)->getStatusCode());
        }
        self::assertSame([403, 404], $this->opened($this->stranger, $kept));
        self::assertSame([200, 200], $this->opened($this->c->creator, $kept));
        self::assertSame([200, 200], $this->opened($this->stranger, $open));
    }

    public function testWhoOnlyReadsItChangesNothing(): void
    {
        $picture = $this->picture($this->secret, 'Barème secret');
        foreach ([$this->secret, $picture] as $item) {
            self::assertSame(422, $this->request('PATCH', "$this->base/items/$item", $this->hr, ['title' => 'Autre'])->getStatusCode());
            self::assertSame(422, $this->request('DELETE', "$this->base/items/$item", $this->hr)->getStatusCode());
        }
        $rename = fn(): array => $this->service(SopStudio::class)->executeTool($this->c->workspace, $this->hr, $this->secret, 'update_sop_meta', ['title' => 'Autre']);
        try {
            $rename();
            self::fail('nor through the agent');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('lecture seule', $e->getMessage());
        }
        $items = $this->json($this->request('GET', $this->base, $this->hr))['data']['items'];
        self::assertEquals([$this->secret => true, $picture => true, $this->common => false], array_column($items, 'read_only', 'id'));
        self::assertContains('Départs négociés', array_column($items, 'title'));

        // Those invited to write do.
        $this->connection()->executeStatement("UPDATE kb_sop_access SET level = 'edit'");
        self::assertSame(200, $this->request('PATCH', "$this->base/items/$picture", $this->hr, ['title' => 'Barème'])->getStatusCode());
        self::assertTrue($rename()['ok']);
        self::assertNotContains(true, array_column($this->json($this->request('GET', $this->base, $this->hr))['data']['items'], 'read_only'));
    }

    /** The picture of a Word file imported in this process. */
    private function picture(string $process, string $document): string
    {
        $bytes = SopImportTest::docx();
        $file = new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, "$document.docx");
        $read = $this->request('POST', "$this->base/sop/$process/import", $this->c->creator, [], [], ['file' => $file]);
        self::assertSame(200, $read->getStatusCode(), (string) $read->getBody());
        self::assertSame(1, preg_match('~/items/([0-9a-f-]{36})/file~', $this->json($read)['data']['markdown'], $found));

        return $found[1];
    }

    /** @return list<int> What the item then its file answer. */
    private function opened(UserEntity $who, string $item): array
    {
        return array_map(fn(string $path): int => $this->request('GET', "$this->base/items/$item$path", $who)->getStatusCode(), ['', '/file']);
    }

    /** @return array<string,UserEntity> */
    private function readers(): array
    {
        return ['owner' => $this->c->owner, 'admin' => $this->c->admin, 'author' => $this->c->creator, 'role' => $this->hr];
    }

    private function creator(string $email): UserEntity
    {
        $user = $this->user($email);
        $workspace = $this->em()->find(WorkspaceEntity::class, $this->c->workspace->getId());
        $workspace->addUser($user, WorkspaceMembershipRole::CREATOR);
        $user->setCurrentWorkspace($workspace);
        $this->em()->flush();

        return $user;
    }

    /**
     * Written and published by the creator of the company, with a file behind it.
     *
     * @param list<string> $tags
     */
    private function process(string $title, string $text, array $tags = []): string
    {
        $file = new UploadedFile((new StreamFactory())->createStream($text), strlen($text), UPLOAD_ERR_OK, 'source.md', 'text/markdown');
        $source = $this->json($this->request('POST', "$this->base/files", $this->c->creator, [], [], ['files' => [$file]]))['data'][0]['id'];
        $id = $this->json($this->request('POST', "$this->base/sop", $this->c->creator, ['title' => $title, 'tags' => $tags]))['data']['id'];
        self::assertSame(200, $this->request('PATCH', "$this->base/sop/$id", $this->c->creator, ['draft_markdown' => "## Règle\n\n$text"])->getStatusCode());
        $published = $this->request('POST', "$this->base/sop/$id/publish", $this->c->creator, []);
        self::assertSame(200, $published->getStatusCode(), (string) $published->getBody());
        // A process has no file of its own today: it takes the one of the document, which leaves the base.
        $bytes = static fn(string $uuid): string => Uuid::fromString($uuid)->getBytes();
        $key = $this->connection()->fetchOne('SELECT storage_key FROM kb_item WHERE id = ?', [$bytes($source)]);
        $this->connection()->executeStatement('DELETE FROM kb_chunk WHERE item_id = ?', [$bytes($source)]);
        $this->connection()->executeStatement('DELETE FROM kb_item WHERE id = ?', [$bytes($source)]);
        $this->connection()->executeStatement('UPDATE kb_item SET storage_key = ? WHERE id = ?', [$key, $bytes($id)]);

        return $id;
    }

    /** @return list<string> */
    private function listed(UserEntity $who): array
    {
        return array_column($this->json($this->request('GET', $this->base, $who))['data']['items'], 'id');
    }

    /** @return list<string> */
    private function found(UserEntity $who): array
    {
        $found = $this->json($this->request('POST', "$this->base/search", $who, ['q' => 'plafond indemnités']))['data']['chunks'];

        return array_values(array_unique(array_column($found, 'item_id')));
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0:mixed,1:bool}
     */
    private function tool(UserEntity $who, string $name, array $input): array
    {
        [$thread, $user] = $this->thread($who);

        return $this->service(ConversationToolbox::class)->call($name, $thread, $user, $input);
    }

    /** What the agent is told of the company before it answers. */
    private function told(UserEntity $who): string
    {
        return $this->service(ConversationContext::class)->whole(...$this->thread($who));
    }

    /** @return array{0:ConversationEntity,1:UserEntity} */
    private function thread(UserEntity $who): array
    {
        $id = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $who, []))['id'];

        return [$this->em()->find(ConversationEntity::class, new Id($id)), $this->em()->find(UserEntity::class, $who->getId())];
    }

    private function all(mixed $answer): string
    {
        return json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
