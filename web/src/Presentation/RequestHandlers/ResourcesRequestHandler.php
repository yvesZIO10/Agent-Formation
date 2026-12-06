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

        if ($slug !== null) {
            $article = $this->resources->one($section, (string) $slug);
            if ($article === null) {
                return new ViewResponse('/templates/product.twig', ['resource_page' => ['section' => $section, 'items' => [], 'article' => null, 'missing' => true]], StatusCode::NOT_FOUND);
            }
            $title = $article['title'];
            $description = $article['description'] ?: $description;
            $path .= '/' . $article['slug'];
        }

        return new ViewResponse('/templates/product.twig', [
            'page' => [
                'title' => $title,
                'description' => $description,
                'indexable' => true,
                'url' => $this->urls->forPath($path),
                'image' => $this->urls->forPath('/images/og/landing.jpg'),
            ],
            'resource_page' => ['section' => $section, 'items' => $items, 'article' => $article],
        ]);
    }
}
