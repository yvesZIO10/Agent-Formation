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
        if ($request->getUri()->getPath() === '/sitemap.xml') {
            $urls = array_map(
                fn (string $path): string => '  <url><loc>' . htmlspecialchars($this->urls->forPath($path), ENT_XML1) . '</loc></url>',
                [...self::PAGES, ...$this->articles()],
            );

            return $this->text(
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
                    . implode("\n", $urls) . "\n</urlset>\n",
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

    /**
     * The help articles and the guides, each at its own address.
     *
     * @return list<string>
     */
    private function articles(): array
    {
        $paths = [];
        foreach (['aide', 'guides'] as $section) {
            foreach ($this->resources->all($section) as $item) {
                $paths[] = '/' . $section . '/' . $item['slug'];
            }
        }

        return $paths;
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
