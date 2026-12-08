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
#[Route(path: '/policies/[privacy|refund|terms|tos|legal|dpa:policy]', method: RequestMethod::GET)]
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
            $content = (string) $this->container->get('option.policies.' . $policy);
        } catch (NotFoundExceptionInterface) {
            $content = '';
        }

        if (trim($content) === '') {
            $content = $this->defaultContent($policy);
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

    private function defaultContent(string $policy): string
    {
        return match ($policy) {
            'tos' => "## Conditions générales d’utilisation\n\nL’accès à la plateforme DemoBox est régi par les présentes conditions générales d’utilisation. Chaque espace entreprise reste strictement cloisonné et ses contenus demeurent la propriété exclusive de l’entreprise cliente.\n\nPour toute question contractuelle, contactez notre équipe via `/contact`.",
            'privacy' => "## Politique de confidentialité\n\nDemoBox héberge les données des entreprises sur deux nœuds isolés en Allemagne et applique un cloisonnement strict par entreprise. Les données ne sont jamais utilisées pour entraîner des modèles d’intelligence artificielle tiers.\n\nVous pouvez exercer vos droits d’accès, de rectification et d’effacement depuis **Mon compte › Données personnelles** ou via `/contact`.",
            'refund' => "## Politique de remboursement\n\nLes abonnements peuvent être résiliés à tout moment depuis **Entreprise › Abonnement** et prennent fin au terme de la période en cours. Pour les formations de la place de marché, une demande de remboursement peut être soumise dans le délai prévu tant que moins de la moitié du cours a été suivie.",
            'dpa' => "## Accord de traitement des données (DPA)\n\nDemoBox agit en qualité de sous-traitant au sens du RGPD pour le compte des entreprises clientes, avec chiffrement en transit et au repos, journal d’audit signé HMAC et sauvegardes chiffrées conservées 30 jours.",
            default => "## Mentions légales\n\nPlateforme éditée par DemoBox. Pour toute demande officielle, écrivez-nous depuis `/contact`.",
        };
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
