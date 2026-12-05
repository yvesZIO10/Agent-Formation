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
 * The use-case pages of the public site (/solutions/:slug), drawn by React from pages/solutions/content.js. Only the
 * slugs listed here answer 200; their title and description go into the page head. Keep both lists, and
 * SeoFilesRequestHandler::PAGES, in step.
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/solutions/[integration|rh-qualite|erp-comptabilite|ventes:slug]', method: RequestMethod::GET)]
class SolutionPageRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pages = [
            'integration' => [
                __('Onboarding new hires'),
                __('A welcome course built from your software and your procedures, assigned on arrival, and an assistant that answers their questions.'),
                'formations',
            ],
            'rh-qualite' => [
                __('HR and quality procedures'),
                __('One version of each procedure, corrected together and published with its history. A course and its quiz prove it is known.'),
                'sop-studio',
            ],
            'erp-comptabilite' => [
                __('Accounting and ERP'),
                __('The agent opens your software, performs the task and films it. When a new version comes out, only what changed is filmed again.'),
                'landing',
            ],
            'ventes' => [
                __('Training sales teams'),
                __('An animated capsule for each offer, sessions hosted live by an agent with their replay, and a demo agent that presents your product to your prospects.'),
                'agents-live',
            ],
        ];
        $slug = (string) $request->getAttribute('slug');
        [$title, $description, $image] = $pages[$slug];

        return new ViewResponse('/templates/product.twig', [
            'page' => [
                'title' => $title,
                'description' => $description,
                'indexable' => true,
                'url' => $this->urls->forPath('/solutions/' . $slug),
                // the poster of the product page closest to the need
                'image' => $this->urls->forPath('/images/og/' . $image . '.jpg'),
            ],
        ]);
    }
}
