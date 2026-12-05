<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The pages of the public site around the sale (/contact, /tarifs, then the security and about pages), drawn by
 * React: only the pages listed here answer 200, with their title and description in the page head. Keep the route,
 * this list and SeoFilesRequestHandler::PAGES in step.
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/[contact|tarifs|securite:page]', method: RequestMethod::GET)]
class PublicPageRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pages = [
            'contact' => [
                __('Contact'),
                __('Tell us about your software and your teams: a demo, a quote or the pilot programme, we answer you quickly.'),
            ],
            'tarifs' => [
                __('Pricing'),
                __('By the seat, in CFA francs: a Creator seat for those who make the courses, a Learner seat at a small price for those who follow them. Paid with Paystack or on quote.'),
            ],
            'securite' => [
                __('Security'),
                __('How DemoBox protects your data and keeps its agent under control: each company apart, encrypted videos and backups, forbidden actions and a signed log.'),
            ],
        ];
        $page = (string) $request->getAttribute('page');
        [$title, $description] = $pages[$page];

        return new ViewResponse('/templates/product.twig', [
            'page' => [
                'title' => $title,
                'description' => $description,
                'indexable' => true,
                'url' => $this->urls->forPath('/' . $page),
                'image' => $this->urls->forPath('/images/og/landing.jpg'),
            ],
        ]);
    }
}
