<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use ReflectionProperty;
use Shared\Domain\ValueObjects\Id;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;

/**
 * End-to-end integration tests for the Enterprise Knowledge Base & Company Assets:
 * folders, authored notes, file uploads (documents + PNG visual assets with dimensions),
 * URL crawling & SHA-256 sync, hybrid/lexical RAG search, Creator Agent tools
 * (`search_knowledge_base`, `use_knowledge_asset`), prompt summary, and tenant isolation.
 */
final class WorkspaceKnowledgeTest extends AssistantTestCase
{
    private string $base;
    private FakeGuardedClient $fakeWeb;
    private mixed $realHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}/knowledge";
        $kb = $this->service(WorkspaceKnowledge::class);
        $this->realHttp = (new ReflectionProperty(WorkspaceKnowledge::class, 'http'))->getValue($kb);
        $this->fakeWeb = new FakeGuardedClient([]);
        (new ReflectionProperty(WorkspaceKnowledge::class, 'http'))->setValue($kb, $this->fakeWeb);
    }

    protected function tearDown(): void
    {
        $kb = $this->service(WorkspaceKnowledge::class);
        (new ReflectionProperty(WorkspaceKnowledge::class, 'http'))->setValue($kb, $this->realHttp);
        parent::tearDown();
    }

    public function testFoldersDocumentsAssetsUrlCrawlRagSearchAndAgentTools(): void
    {
        // 1. Create folder
        $fRes = $this->request('POST', "$this->base/folders", $this->c->creator, [
            'name' => 'Charte & Produits',
            'description' => 'Tous les assets de marque',
        ]);
        self::assertSame(201, $fRes->getStatusCode(), (string) $fRes->getBody());
        $folderId = $this->json($fRes)['data']['id'];

        // 2. Create authored text note (brand charter)
        $tRes = $this->request('POST', "$this->base/text", $this->c->creator, [
            'title' => 'Charte éditoriale NovaPay',
            'content' => "# Charte NovaPay\n\nNotre couleur principale est le vert émeraude #1D4B3E. Toujours tutoyer les opérateurs terrain et citer le taux de disponibilité de 99,98 %.",
            'folder_id' => $folderId,
            'tags' => ['charte', 'marque'],
            'pinned' => true,
        ]);
        self::assertSame(201, $tRes->getStatusCode(), (string) $tRes->getBody());
        $textItem = $this->json($tRes)['data'];
        self::assertSame('text', $textItem['kind']);
        self::assertGreaterThanOrEqual(1, $textItem['chunk_count']);
        self::assertTrue($textItem['pinned']);

        // 3. Upload a real 2x2 PNG visual asset + a Markdown document in one multipart call
        $png = self::pngBytes();
        $md = "# Procédure clôture comptable\nPour clôturer le mois dans NovaERP, ouvrez Comptabilité puis cliquez sur Valider le grand livre.";
        $uRes = $this->request('POST', "$this->base/files", $this->c->creator, [
            'folder_id' => $folderId,
            'description' => 'Logo officiel transparent NovaPay pour les intros vidéo',
            'tags' => '["logo","marque"]',
        ], [], [
            'files' => [
                $this->makeUpload('logo-novapay.png', $png, 'image/png'),
                $this->makeUpload('cloture-comptable.md', $md, 'text/markdown'),
            ],
        ]);
        self::assertSame(201, $uRes->getStatusCode(), (string) $uRes->getBody());
        $uploaded = $this->json($uRes)['data'];
        self::assertCount(2, $uploaded);
        $imgItem = $uploaded[0]['kind'] === 'image' ? $uploaded[0] : $uploaded[1];
        $docItem = $uploaded[0]['kind'] === 'document' ? $uploaded[0] : $uploaded[1];

        self::assertSame(2, $imgItem['width']);
        self::assertSame(2, $imgItem['height']);
        self::assertNotEmpty($imgItem['file_url']);
        self::assertStringContainsString('grand livre', (string) $docItem['extracted_text']);

        // Stream the private visual asset back with strict security headers
        $streamRes = $this->request('GET', "$this->base/items/{$imgItem['id']}/file", $this->c->creator);
        self::assertSame(200, $streamRes->getStatusCode());
        self::assertSame('image/png', $streamRes->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $streamRes->getHeaderLine('X-Content-Type-Options'));
        self::assertSame($png, (string) $streamRes->getBody());

        // 4. Crawl a public URL + verify Sync detects updates
        $this->fakeWeb->answers[] = new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<html><head><title>Guide API NovaPay</title></head><body><main><h1>Authentification</h1><p>Utilisez un jeton Bearer signé pour interroger le endpoint paiements.</p></main></body></html>');
        $urlRes = $this->request('POST', "$this->base/url", $this->c->creator, [
            'url' => 'https://docs.novapay.example/api',
            'folder_id' => $folderId,
            'tags' => ['api'],
        ]);
        self::assertSame(201, $urlRes->getStatusCode(), (string) $urlRes->getBody());
        $urlItem = $this->json($urlRes)['data'];
        self::assertSame('Guide API NovaPay', $urlItem['title']);

        // Sync with updated page body
        $this->fakeWeb->answers[] = new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<html><head><title>Guide API NovaPay</title></head><body><main><h1>Authentification v2</h1><p>La rotation des clés API s effectue toutes les 90 jours via OAuth2.</p></main></body></html>');
        $syncRes = $this->request('POST', "$this->base/sync", $this->c->creator, []);
        self::assertSame(200, $syncRes->getStatusCode(), (string) $syncRes->getBody());
        self::assertSame(1, $this->json($syncRes)['data']['urls_checked']);
        self::assertSame(1, $this->json($syncRes)['data']['urls_updated']);

        // 5. Overview & RAG Search endpoint
        $ovRes = $this->request('GET', $this->base, $this->c->creator);
        self::assertSame(200, $ovRes->getStatusCode());
        $ov = $this->json($ovRes)['data'];
        self::assertSame(4, $ov['stats']['items_count']);
        self::assertSame(1, $ov['stats']['assets_count']);
        self::assertSame(1, $ov['stats']['urls_count']);

        $searchRes = $this->request('POST', "$this->base/search", $this->c->creator, ['q' => 'clôturer grand livre NovaERP']);
        self::assertSame(200, $searchRes->getStatusCode());
        $search = $this->json($searchRes)['data'];
        self::assertNotEmpty($search['chunks']);
        self::assertStringContainsString('grand livre', $search['chunks'][0]['excerpt']);

        // 6. Creator AI tools (`search_knowledge_base`, `use_knowledge_asset`) + promptSummary
        $kb = $this->service(WorkspaceKnowledge::class);
        $summary = $kb->promptSummary($this->c->workspace, $this->c->creator);
        self::assertStringContainsString('Base de connaissances', $summary);
        self::assertStringContainsString($imgItem['id'], $summary);

        $convRes = $this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []);
        self::assertSame(201, $convRes->getStatusCode(), (string) $convRes->getBody());
        $convId = $this->json($convRes)['id'];

        $em = $this->service(EntityManagerInterface::class);
        $conv = $em->find(ConversationEntity::class, new Id($convId));
        $creator = $em->find(UserEntity::class, $this->c->creator->getId());
        self::assertInstanceOf(ConversationEntity::class, $conv);
        self::assertInstanceOf(UserEntity::class, $creator);

        $toolbox = $this->service(ConversationToolbox::class);
        [$toolSearch, $failed1] = $toolbox->call('search_knowledge_base', $conv, $creator, ['query' => 'logo NovaPay 99,98']);
        self::assertFalse($failed1, json_encode($toolSearch));
        self::assertGreaterThanOrEqual(1, $toolSearch['chunks_count']);
        self::assertGreaterThanOrEqual(1, $toolSearch['assets_count']);

        [$toolRead, $failed2] = $toolbox->call('use_knowledge_asset', $conv, $creator, ['action' => 'read', 'item_id' => $textItem['id']]);
        self::assertFalse($failed2, json_encode($toolRead));
        self::assertStringContainsString('#1D4B3E', $toolRead['text']);

        [$toolAssets, $failed3] = $toolbox->call('use_knowledge_asset', $conv, $creator, ['action' => 'list_assets']);
        self::assertFalse($failed3, json_encode($toolAssets));
        self::assertSame(1, $toolAssets['count']);

        [$toolImport, $failed4] = $toolbox->call('use_knowledge_asset', $conv, $creator, [
            'action' => 'import_to_video',
            'item_ids' => [$imgItem['id']],
            'title' => 'Film NovaPay',
        ]);
        self::assertFalse($failed4, json_encode($toolImport));
        self::assertSame(1, $toolImport['imported_count']);
        self::assertStringStartsWith('assets/kb_', $toolImport['assets'][0]['asset_path']);

        // 7. Tenant isolation: another company gets 403/404
        $other = $this->company('beta');
        $crossRes = $this->request('GET', "$this->base/items/{$imgItem['id']}", $other->creator);
        self::assertContains($crossRes->getStatusCode(), [403, 404]);

        // 8. Delete folder preserves items (moves to root), delete item removes cleanly
        self::assertSame(204, $this->request('DELETE', "$this->base/folders/$folderId", $this->c->creator)->getStatusCode());
        self::assertSame(200, $this->request('GET', "$this->base/items/{$textItem['id']}", $this->c->creator)->getStatusCode());
        self::assertSame(204, $this->request('DELETE', "$this->base/items/{$imgItem['id']}", $this->c->creator)->getStatusCode());
    }

    private function makeUpload(string $name, string $bytes, string $mime): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            $name,
            $mime,
        );
    }

    /** Generates a valid 2x2 PNG image in memory. */
    private static function pngBytes(): string
    {
        $im = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }
}
