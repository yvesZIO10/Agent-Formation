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
 * The product pages of the public site (/produit/:slug), drawn by React from pages/modules/content.js: one per module
 * (Agents Live, SOP Studio, Capsules) and per group of features (Courses, Learners). Only the slugs listed here
 * answer 200; their title and description go into the page head (product.twig). Keep both lists in step.
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/produit/[agents-live|sop-studio|capsules|formations|apprenants:slug]', method: RequestMethod::GET)]
class ProductPageRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pages = [
            'agents-live' => [
                __('Agents Live'),
                __('One agent presents your software or your topic live, answers by voice and gives the floor in turn, at the hour that suits each person. In demo mode, it presents your product to your prospects.'),
            ],
            'sop-studio' => [
                __('SOP Studio'),
                __('Drop a Word or PDF document, or describe the procedure: the agent draws out the steps and the roles, you correct it together and publish it. Your teams read it, and their assistant answers about it.'),
            ],
            'capsules' => [
                __('Capsules'),
                __('Describe the message: the agent writes the script, you approve it, then it animates, voices and edits the film in the style of your company.'),
            ],
            'formations' => [
                __('Courses'),
                __('Modules, lessons, quizzes and certificates around your videos: you assign them to your teams, you follow their progress, and the agent films again what your software changed.'),
            ],
            'apprenants' => [
                __('Learners'),
                __('An assistant that answers from your courses and procedures and opens the video at the right moment, a catalogue that is easy to search, and a certificate at the end of each course: on a computer or a phone.'),
            ],
        ];
        $slug = (string) $request->getAttribute('slug');
        [$title, $description] = $pages[$slug];

        return new ViewResponse('/templates/product.twig', [
            'page' => [
                'title' => $title,
                'description' => $description,
                'indexable' => true,
                'url' => $this->urls->forPath('/produit/' . $slug),
                // the poster of the page's film
                'image' => $this->urls->forPath('/images/og/' . $slug . '.jpg'),
            ],
        ]);
    }
}
