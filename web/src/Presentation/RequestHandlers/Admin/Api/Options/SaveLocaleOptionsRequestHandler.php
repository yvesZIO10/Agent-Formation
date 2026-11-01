<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Application\Commands\SaveOptionCommand;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\I18n\LocaleSettings;

/**
 * Saves which languages the installation offers and which one it defaults to.
 *
 * Deliberately not the generic options endpoint: that one writes whatever it is
 * handed, and the three rules below are what stop an operator locking
 * themselves out of their own site with a checkbox.
 */
#[Route(path: '/locale', method: RequestMethod::POST)]
class SaveLocaleOptionsRequestHandler extends OptionsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private LocaleSettings $localeSettings,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = json_decode(
            json_encode($request->getParsedBody()),
            true
        ) ?? [];

        // `enabled` is deliberately not `required`: an empty list is a
        // meaningful mistake with an answer worth spelling out, and the
        // validator would only say "enabled is required".
        $this->validator->validate($params, [
            'enabled' => 'array',
            'enabled.*' => 'required|string',
            'default' => 'required|string',
        ]);

        $enabled = array_values(array_unique($params['enabled'] ?? []));
        $default = $params['default'];

        foreach ($enabled as $code) {
            if (!$this->localeSettings->has($code)) {
                throw new UnprocessableEntityException(
                    sprintf('%s is not one of the available languages.', $code),
                    param: 'enabled'
                );
            }
        }

        // An empty list reads as "never chosen" everywhere else, which would
        // silently hand the site back to whatever locale.json says.
        if (!$enabled) {
            throw new UnprocessableEntityException(
                'At least one language has to stay enabled.',
                param: 'enabled'
            );
        }

        // Without this the site has a default nobody can reach: every request
        // falls back to it, and every URL carrying it redirects away.
        if (!in_array($default, $enabled, true)) {
            throw new UnprocessableEntityException(
                'The default language has to be one of the enabled ones.',
                param: 'default'
            );
        }

        $this->dispatcher->dispatch(new SaveOptionCommand(
            'locale',
            json_encode(['enabled' => $enabled, 'default' => $default])
        ));

        return new EmptyResponse();
    }
}
