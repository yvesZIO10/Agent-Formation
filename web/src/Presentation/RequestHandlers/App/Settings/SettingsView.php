<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Settings;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\RequestHandlers\App\AppView;
use Presentation\Response\ViewResponse;
use Shared\Infrastructure\I18n\LocaleSettings;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The settings area. Each page is a template under
 * /templates/app/settings/, selected by name from the path.
 *
 * Security is split across three pages rather than one: the overview links
 * out to the email and password forms, which keep their own routes so that
 * the sensitive forms stay individually addressable.
 */
#[Path('/settings')]
#[Route(
    path: '/security/[email|password:name]',
    method: RequestMethod::GET,
    priority: Priority::HIGH
)]
#[Route(
    path: '/[general|account|security|capabilities|api-keys|memories|shortcuts:name]?',
    method: RequestMethod::GET,
    priority: Priority::HIGH
)]
class SettingsView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private LocaleSettings $localeSettings,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $name = $request->getAttribute('name') ?? 'index';

        return new ViewResponse(
            '/templates/app/settings/' . $name . '.twig',
            [
                'locales' => $this->localeSettings->all(),
            ]
        );
    }
}
