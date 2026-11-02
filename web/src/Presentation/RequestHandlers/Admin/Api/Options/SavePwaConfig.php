<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Application\Commands\SaveOptionCommand;
use Override;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;

/**
 * Toggles PWA discovery without mutating release artifacts at runtime.
 *
 * The mono-brand Avatawork manifest and icons are built, reviewed and cached
 * with the release. Administrative uploads cannot replace them.
 */
#[Route(path: '/pwa', method: RequestMethod::POST)]
final class SavePwaConfig extends OptionsApi implements RequestHandlerInterface
{
    private const RELEASE_MANAGED_FIELDS = [
        'name',
        'short_name',
        'description',
        'theme_color',
        'background_color',
        'display',
        'maskable_icon',
        'icons',
    ];

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
    ) {
    }

    /**
     * @throws ValidationException
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = json_decode(
            json_encode($request->getParsedBody(), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $this->validator->validate($payload, [
            'pwa.is_enabled' => 'sometimes|boolean',
        ]);

        if (!isset($payload['pwa']) || !is_array($payload['pwa'])) {
            return new EmptyResponse();
        }

        $uploaded = $request->getUploadedFiles()['pwa']['icon'] ?? null;
        if ($uploaded !== null && $uploaded->getSize() > 0) {
            $this->rejectReleaseArtifactMutation();
        }

        foreach (self::RELEASE_MANAGED_FIELDS as $field) {
            if (array_key_exists($field, $payload['pwa'])) {
                $this->rejectReleaseArtifactMutation();
            }
        }

        $enabled = !empty($payload['pwa']['is_enabled']);
        $this->dispatcher->dispatch(new SaveOptionCommand(
            'pwa',
            json_encode(
                ['is_enabled' => $enabled ? '1' : '0'],
                JSON_THROW_ON_ERROR
            )
        ));

        return new EmptyResponse();
    }

    private function rejectReleaseArtifactMutation(): never
    {
        throw new UnprocessableEntityException(
            'The Avatawork manifest and icons are managed by the release process.'
        );
    }
}
