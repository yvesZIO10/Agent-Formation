<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Option\Application\Commands\DeleteOptionCommand;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\OptionSubmissionSecretPreserver;
use Option\Domain\Exceptions\OptionNotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * Saves the Composio settings, where removing a row has to mean something.
 *
 * The generic options endpoint merges a submission into what is stored: it
 * can add a toolkit and change one, but never drop one. A row deleted in the
 * screen therefore came back on the next page load, and the only way to be
 * rid of it was to edit the database — which is how this was found.
 *
 * The two maps this screen owns are replaced wholesale: they are lists a
 * person edits, not settings that accumulate. The rest of the option, the
 * key included, still goes through the merge and its secret preservation.
 */
#[Route(path: '/composio', method: RequestMethod::POST)]
final class SaveComposioOptionsRequestHandler extends OptionsApi implements
    RequestHandlerInterface
{
    /** The maps the screen replaces rather than adds to. */
    private const REPLACED = ['toolkits', 'actions'];

    public function __construct(
        private Dispatcher $dispatcher,
        private OptionSubmissionSecretPreserver $secretPreserver,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->asArrays($request->getParsedBody());

        try {
            $preserved = $this->secretPreserver->preserve($body);
        } catch (InvalidArgumentException $exception) {
            // The client is told nothing beyond « refused » — that is the
            // rule here, and it is a good one. The reason goes to the log,
            // because « invalid request » with no trace of why sent me
            // looking in the wrong place for an hour.
            $this->logger?->error('Composio settings refused a secret update.', ['exception' => $exception]);

            throw new UnprocessableEntityException(
                'Invalid Composio secret update request.',
                previous: $exception,
            );
        }

        $composio = $preserved['composio'] ?? null;

        if (!is_array($composio)) {
            return new EmptyResponse();
        }

        // Emptied first, so a row the person removed does not survive the
        // merge that follows.
        foreach (self::REPLACED as $map) {
            $this->forget('composio.' . $map);
        }

        $this->dispatcher->dispatch(new SaveOptionCommand(
            'composio',
            (string) json_encode($composio, JSON_THROW_ON_ERROR),
        ));

        return new EmptyResponse();
    }

    /**
     * The submitted body, with every level as an array.
     *
     * RequestBodyParserMiddleware hands the body back through
     * `json_decode(json_encode(...))` without the associative flag, so every
     * nested level arrives as a stdClass. This handler read `composio` as an
     * array, found an object, and returned an empty 204 — a save that
     * answered « enregistré » and changed nothing, every single time.
     *
     * @return array<string,mixed>
     */
    private function asArrays(mixed $body): array
    {
        if ($body === null) {
            return [];
        }

        $arrays = json_decode(
            (string) json_encode($body),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        return is_array($arrays) ? $arrays : [];
    }

    /**
     * A map that was never written has nothing to forget, and saying so is
     * not a failure worth refusing the whole save for.
     */
    private function forget(string $path): void
    {
        try {
            $this->dispatcher->dispatch(new DeleteOptionCommand($path));
        } catch (OptionNotFoundException) {
            return;
        }
    }
}
