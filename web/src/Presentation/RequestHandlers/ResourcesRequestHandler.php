<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Learning\Application\Webinars;
use Presentation\Content\SiteResources;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The resources of the public site: the help centre (/aide), the guides (/guides) and what's new (/nouveautes), read
 * from the Markdown files of SiteResources, and the webinars (/webinaires) the super-admin listed, drawn by React
 * (pages/resources.jsx). A help article or a guide has its own address; what's new and the webinars are one page each.
 * An unknown article answers 404.
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/[aide|guides|nouveautes|webinaires:section]', method: RequestMethod::GET)]
#[Route(path: '/[locale:locale]?/[aide|guides:section]/[:slug]', method: RequestMethod::GET)]
class ResourcesRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private SiteResources $resources,
        private Webinars $webinars,
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $section = (string) $request->getAttribute('section');
        $slug = $request->getAttribute('slug');
        $sections = [
            'aide' => [__('Help centre'), __('Install the agent, pair a workstation, film a first tutorial, publish a course and invite your teams: the help of DemoBox, step by step.')],
            'guides' => [__('Guides'), __('How companies train their teams on their software: methods and examples.')],
            'nouveautes' => [__('What\'s new'), __('What has changed in DemoBox, version after version.')],
            'webinaires' => [__('Webinars'), __('The next live sessions of DemoBox, hosted by an AI agent: sign up and ask your questions out loud.')],
        ];
        [$title, $description] = $sections[$section];
        $items = $section === 'webinaires' ? $this->webinars->listedPublic() : array_map(
            fn (array $i): array => array_diff_key($i, $section === 'nouveautes' ? [] : ['content' => true]),
            $this->resources->all($section),
        );
        $article = null;
        $path = '/' . $section;
        $ogType = 'website';
        $image = $this->urls->forPath('/images/og/landing.jpg');
        $pageMeta = [];
        $jsonLd = null;

        if ($slug !== null) {
            $article = $this->resources->one($section, (string) $slug);
            if ($article === null) {
                return new ViewResponse('/templates/product.twig', ['resource_page' => ['section' => $section, 'items' => [], 'article' => null, 'missing' => true]], StatusCode::NOT_FOUND);
            }
            $title = trim((string) ($article['seo_title'] ?? '')) ?: (string) $article['title'];
            $description = (string) ($article['description'] ?: $description);
            $path .= '/' . $article['slug'];
            $ogType = 'article';
            $cover = trim((string) ($article['cover_image'] ?? ''));
            if ($cover !== '') {
                $image = str_starts_with($cover, '/') ? $this->urls->forPath($cover) : $cover;
            }
            $canonical = $this->urls->forPath($path);
            $publishedIso = !empty($article['date']) ? $article['date'] . 'T09:00:00+00:00' : '';
            $modifiedRaw = (string) ($article['updated_at'] ?? '');
            $modifiedIso = $modifiedRaw !== '' ? str_replace(' ', 'T', $modifiedRaw) . '+00:00' : $publishedIso;
            $authorName = trim((string) ($article['author_name'] ?? '')) ?: 'Équipe DemoBox';
            $category = trim((string) ($article['category'] ?? '')) ?: $sections[$section][0];
            $tags = is_array($article['tags'] ?? null) ? $article['tags'] : [];
            $keywords = trim((string) ($article['seo_keywords'] ?? '')) ?: implode(', ', $tags);

            $pageMeta = [
                'published_time' => $publishedIso,
                'modified_time' => $modifiedIso,
                'author' => $authorName,
                'section' => $category,
                'tags' => $tags,
                'keywords' => $keywords,
            ];

            $jsonLd = [
                '@context' => 'https://schema.org',
                '@graph' => [
                    [
                        '@type' => $section === 'guides' ? 'BlogPosting' : 'TechArticle',
                        'headline' => (string) $article['title'],
                        'description' => $description,
                        'image' => [$image],
                        'datePublished' => $publishedIso ?: null,
                        'dateModified' => $modifiedIso ?: null,
                        'inLanguage' => 'fr-FR',
                        'articleSection' => $category,
                        'keywords' => $keywords ?: null,
                        'wordCount' => (int) ($article['word_count'] ?? 0) ?: null,
                        'author' => [
                            '@type' => 'Person',
                            'name' => $authorName,
                        ],
                        'publisher' => [
                            '@type' => 'Organization',
                            'name' => 'DemoBox',
                            'logo' => [
                                '@type' => 'ImageObject',
                                'url' => $this->urls->forPath('/images/og/landing.jpg'),
                            ],
                        ],
                        'mainEntityOfPage' => [
                            '@type' => 'WebPage',
                            '@id' => $canonical,
                        ],
                    ],
                    [
                        '@type' => 'BreadcrumbList',
                        'itemListElement' => [
                            [
                                '@type' => 'ListItem',
                                'position' => 1,
                                'name' => 'Accueil',
                                'item' => $this->urls->forPath('/'),
                            ],
                            [
                                '@type' => 'ListItem',
                                'position' => 2,
                                'name' => $sections[$section][0],
                                'item' => $this->urls->forPath('/' . $section),
                            ],
                            [
                                '@type' => 'ListItem',
                                'position' => 3,
                                'name' => (string) $article['title'],
                                'item' => $canonical,
                            ],
                        ],
                    ],
                ],
            ];
        } elseif ($section === 'guides') {
            $jsonLd = [
                '@context' => 'https://schema.org',
                '@type' => 'Blog',
                'name' => 'Guides DemoBox',
                'description' => $description,
                'url' => $this->urls->forPath('/guides'),
                'inLanguage' => 'fr-FR',
            ];
        }

        return new ViewResponse('/templates/product.twig', [
            'page' => array_merge([
                'title' => $title,
                'description' => $description,
                'indexable' => true,
                'url' => $this->urls->forPath($path),
                'image' => $image,
                'og_type' => $ogType,
                'json_ld' => $jsonLd,
            ], $pageMeta),
            'resource_page' => ['section' => $section, 'items' => $items, 'article' => $article],
        ]);
    }
}
