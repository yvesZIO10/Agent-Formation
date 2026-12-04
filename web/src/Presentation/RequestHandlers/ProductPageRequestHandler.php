<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The product pages of the public site (/produit/:slug), drawn by React from pages/modules/content.js: one per module
 * (Agents Live, SOP Studio, Capsules) and per group of features (Courses, Learners). Only the slugs listed here
 * answer 200; their title and description go into the page head (product.twig). Keep both lists in step.
 */
#[Middleware(ViewMiddleware::class)]
#[Route(path: '/[locale:locale]?/produit/[agents-live|capsules|formations:slug]', method: RequestMethod::GET)]
class ProductPageRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $pages = [
            'agents-live' => [
                __('Agents Live'),
                __('One agent presents your software or your topic live, answers by voice and gives the floor in turn, at the hour that suits each person. In demo mode, it presents your product to your prospects.'),
            ],
            'capsules' => [
                __('Capsules'),
                __('Describe the message: the agent writes the script, you approve it, then it animates, voices and edits the film in the style of your company.'),
            ],
            'formations' => [
                __('Courses'),
                __('Modules, lessons, quizzes and certificates around your videos: you assign them to your teams, you follow their progress, and the agent films again what your software changed.'),
            ],
        ];
        [$title, $description] = $pages[(string) $request->getAttribute('slug')];

        return new ViewResponse('/templates/product.twig', [
            'page' => ['title' => $title, 'description' => $description, 'indexable' => true],
        ]);
    }
}
