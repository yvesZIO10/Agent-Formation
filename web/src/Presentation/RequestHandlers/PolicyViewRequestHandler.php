<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\ViewResponse;
use Presentation\Response\RedirectResponse;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/policies/[privacy|refund|terms|legal|dpa:policy]', method: RequestMethod::GET)]
class PolicyViewRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private readonly ContainerInterface $container
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $policy = $request->getAttribute('policy');

        if ($policy === 'terms') {
            $policy = 'tos';
        }

        try {
            $content = $this->container->get('option.policies.' . $policy);
        } catch (NotFoundExceptionInterface) {
            return new ViewResponse(
                '/templates/product.twig',
                ['policy_page' => ['slug' => $policy, 'content' => '']],
                StatusCode::NOT_FOUND
            );
        }

        // Check if content is a valid URL and redirect if it is
        if ($this->isValidUrl($content)) {
            return new RedirectResponse($content);
        }

        if ($policy === 'legal') {
            $content = $this->business() . $content;
        }

        return new ViewResponse(
            '/templates/product.twig',
            [
                'policy_page' => [
                    'slug' => $policy,
                    'content' => (string) $content,
                ],
            ]
        );
    }

    /**
     * The legal notice opens on the business set in Settings › Public details, so that its name and address are
     * written in one place only.
     */
    private function business(): string
    {
        $lines = [];
        foreach (['option.business.name', 'option.business.address'] as $key) {
            try {
                $value = trim((string) $this->container->get($key));
            } catch (NotFoundExceptionInterface) {
                continue;
            }
            if ($value !== '') {
                $lines[] = $value;
            }
        }
        if ($lines === []) {
            return '';
        }
        $lines[0] = '**' . $lines[0] . '**';

        return implode("  \n", str_replace(["\r\n", "\n"], "  \n", $lines)) . "\n\n";
    }

    /**
     * Check if the given content is a valid URL
     */
    private function isValidUrl(string $content): bool
    {
        // Trim whitespace and check if it looks like a URL
        $trimmedContent = trim($content);

        // Check if it starts with http:// or https://
        if (preg_match('/^https?:\/\/.+/', $trimmedContent)) {
            // Validate the URL format
            return filter_var($trimmedContent, FILTER_VALIDATE_URL) !== false;
        }

        return false;
    }
}
