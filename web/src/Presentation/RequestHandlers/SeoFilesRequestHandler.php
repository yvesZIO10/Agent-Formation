<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\Content\SiteResources;
use Presentation\Response\Response;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * robots.txt and sitemap.xml. Search engines may read the public pages only once the administration allows it
 * (site.search_engines), as product.twig does with its robots meta; until then robots.txt closes the whole site.
 */
#[Route(path: '/robots.txt', method: RequestMethod::GET)]
#[Route(path: '/sitemap.xml', method: RequestMethod::GET)]
#[Route(path: '/guides/rss.xml', method: RequestMethod::GET)]
#[Route(path: '/nouveautes/rss.xml', method: RequestMethod::GET)]
#[Route(path: '/rss.xml', method: RequestMethod::GET)]
#[Route(path: '/feed.xml', method: RequestMethod::GET)]
class SeoFilesRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    /** The pages that answer with page.indexable: keep in step with their request handlers. */
    private const PAGES = [
        '/',
        '/produit/agents-live',
        '/produit/sop-studio',
        '/produit/capsules',
        '/produit/formations',
        '/produit/apprenants',
        '/contact',
        '/tarifs',
        '/securite',
        '/solutions/integration',
        '/solutions/rh-qualite',
        '/solutions/erp-comptabilite',
        '/solutions/ventes',
        '/aide',
        '/guides',
        '/nouveautes',
        '/webinaires',
    ];

    public function __construct(
        private CanonicalPublicUrl $urls,
        private SiteResources $resources,
        #[Inject('option.site.search_engines')]
        private mixed $searchEngines = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if ($path === '/guides/rss.xml' || $path === '/rss.xml' || $path === '/feed.xml') {
            return $this->rssFeed('guides', 'DemoBox — Guides & Ressources', 'Méthodes terrain, onboarding logiciel, ERP, SOP et agents IA pour former vos équipes efficacement.', '/guides/rss.xml');
        }

        if ($path === '/nouveautes/rss.xml') {
            return $this->rssFeed('nouveautes', 'DemoBox — Nouveautés produit', 'Toutes les nouveautés, améliorations et sorties de DemoBox, version après version.', '/nouveautes/rss.xml');
        }

        if ($path === '/sitemap.xml') {
            $entries = [];
            foreach (self::PAGES as $p) {
                $priority = $p === '/' ? '1.0' : ($p === '/guides' ? '0.9' : '0.7');
                $entries[] = '  <url><loc>' . htmlspecialchars($this->urls->forPath($p), ENT_XML1) . "</loc><changefreq>weekly</changefreq><priority>{$priority}</priority></url>";
            }
            foreach ($this->articleEntries() as $art) {
                $loc = htmlspecialchars($this->urls->forPath($art['path']), ENT_XML1);
                $lastmod = $art['lastmod'] !== '' ? '<lastmod>' . htmlspecialchars($art['lastmod'], ENT_XML1) . '</lastmod>' : '';
                $entries[] = "  <url><loc>{$loc}</loc>{$lastmod}<changefreq>monthly</changefreq><priority>0.8</priority></url>";
            }

            return $this->text(
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
                    . implode("\n", $entries) . "\n</urlset>\n",
                'application/xml',
            );
        }

        return $this->text(
            $this->searchEngines
                ? "User-agent: *\nDisallow: /app\nDisallow: /admin\nDisallow: /api/\n\nSitemap: " . $this->urls->forPath('/sitemap.xml') . "\n"
                : "User-agent: *\nDisallow: /\n",
            'text/plain',
        );
    }

    /** Valid RSS 2.0 feed for DemoBox Guides (`/guides/rss.xml`) or What's New (`/nouveautes/rss.xml`). */
    private function rssFeed(string $section, string $channelTitle, string $channelDesc, string $selfPath): ResponseInterface
    {
        $siteUrl = $this->urls->forPath('/' . $section);
        $selfUrl = $this->urls->forPath($selfPath);
        $items = $this->resources->all($section);
        $lastBuild = gmdate(DATE_RSS);
        $itemsXml = [];

        foreach ($items as $g) {
            $link = $section === 'nouveautes'
                ? $this->urls->forPath('/nouveautes') . '#' . $g['slug']
                : $this->urls->forPath('/' . $section . '/' . $g['slug']);
            $pubRaw = (string) ($g['date'] ?? '');
            $pubTs = $pubRaw !== '' ? strtotime($pubRaw . ' 09:00:00 UTC') : false;
            $pubDate = gmdate(DATE_RSS, $pubTs ?: time());
            $category = trim((string) ($g['category'] ?? ''));
            $cover = trim((string) ($g['cover_image'] ?? ''));
            $desc = (string) ($g['description'] ?: mb_substr(strip_tags((string) ($g['content'] ?? '')), 0, 280));

            $xml = "    <item>\n"
                . '      <title>' . htmlspecialchars((string) $g['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</title>\n"
                . '      <link>' . htmlspecialchars($link, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</link>\n"
                . '      <guid isPermaLink="true">' . htmlspecialchars($link, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</guid>\n"
                . '      <pubDate>' . $pubDate . "</pubDate>\n"
                . '      <description>' . htmlspecialchars($desc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</description>\n";
            if ($category !== '') {
                $xml .= '      <category>' . htmlspecialchars($category, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</category>\n";
            }
            if ($cover !== '') {
                $coverAbs = str_starts_with($cover, '/') ? $this->urls->forPath($cover) : $cover;
                $xml .= '      <enclosure url="' . htmlspecialchars($coverAbs, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "\" type=\"image/jpeg\" length=\"0\" />\n";
            }
            $xml .= "    </item>";
            $itemsXml[] = $xml;
        }

        $body = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\">\n"
            . "  <channel>\n"
            . '    <title>' . htmlspecialchars($channelTitle, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</title>\n"
            . '    <link>' . htmlspecialchars($siteUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</link>\n"
            . '    <atom:link href="' . htmlspecialchars($selfUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "\" rel=\"self\" type=\"application/rss+xml\" />\n"
            . '    <description>' . htmlspecialchars($channelDesc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</description>\n"
            . "    <language>fr-fr</language>\n"
            . "    <lastBuildDate>{$lastBuild}</lastBuildDate>\n"
            . implode("\n", $itemsXml) . "\n"
            . "  </channel>\n"
            . "</rss>\n";

        return $this->text($body, 'application/rss+xml');
    }

    /**
     * The help articles and the guides, each with its canonical path and last modification date.
     *
     * @return list<array{path:string,lastmod:string}>
     */
    private function articleEntries(): array
    {
        $entries = [];
        foreach (['aide', 'guides'] as $section) {
            foreach ($this->resources->all($section) as $item) {
                $updated = substr((string) ($item['updated_at'] ?? ''), 0, 10);
                $date = (string) ($item['date'] ?? '');
                $entries[] = [
                    'path' => '/' . $section . '/' . $item['slug'],
                    'lastmod' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $updated) === 1 ? $updated : $date,
                ];
            }
        }

        return $entries;
    }

    private function text(string $body, string $type): ResponseInterface
    {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($body);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => $type . '; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
