<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Presets;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Commands\UpdatePresetCommand;
use Preset\Infrastructure\Services\PresetPreviewStore;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Status;
use Presentation\Resources\Admin\Api\PresetResource;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Exceptions\TemplateExistsException;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdatePresetRequestHandler extends PresetApi implements
    RequestHandlerInterface
{
    /**
     * @param Validator $validator
     * @param Dispatcher $dispatcher
     * @return void
     */
    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
        private PresetPreviewStore $previews,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     * @throws ValidationException
     * @throws HttpException
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertBodyReceived($request);
        $this->validateRequest($request);

        $id = $request->getAttribute('id');
        $payload = (object) $request->getParsedBody();

        $cmd = new UpdatePresetCommand($id);

        if (property_exists($payload, 'title')) {
            $cmd->setTitle($payload->title);
        }

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description);
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int)$payload->status);
        }

        if (property_exists($payload, 'template')) {
            $cmd->setTemplate($payload->template ?: null);
        }

        if (property_exists($payload, 'image')) {
            $cmd->setImage($payload->image ?: null);
        }

        if (property_exists($payload, 'color')) {
            $cmd->setColor($payload->color ?: null);
        }

        if (property_exists($payload, 'model')) {
            $cmd->setModel($payload->model ?: null);
        }

        if (property_exists($payload, 'category')) {
            $cmd->setCategoryId($payload->category ?: null);
        }

        if (property_exists($payload, 'settings')) {
            $cmd->setSettings($this->readSettings($payload->settings));
        }

        if (property_exists($payload, 'is_locked')) {
            $cmd->setLocked((bool) $payload->is_locked);
        }

        // Artwork uploaded with the form. Stored before the update so a file
        // the store refuses fails the request outright, leaving the preset as
        // it was rather than half-updated.
        [$preview, $hover] = $this->readArtwork($request, $this->previews);

        $cmd->setPreviewFile($preview);
        $cmd->setHoverFile($hover);

        // Removal is deferred to Save rather than applied on click, so the
        // artwork is only discarded once the admin commits the form. The
        // objects are noted now and dropped after the update succeeds --
        // discarding them first would strand the card if the save failed. A
        // replacement supersedes what it replaces, so it is discarded too.
        $discard = [];

        if (!empty($payload->remove_preview) || $preview) {
            if (!empty($payload->remove_preview)) {
                $cmd->removePreview();
            }

            $discard[] = 'preview';
        }

        if (!empty($payload->remove_hover) || $hover) {
            if (!empty($payload->remove_hover)) {
                $cmd->removeHover();
            }

            $discard[] = 'hover';
        }

        $doomed = [];

        if ($discard) {
            try {
                /** @var PresetEntity $current */
                $current = $this->dispatcher->dispatch(new ReadPresetCommand($id));

                foreach ($discard as $slot) {
                    $file = $slot === 'hover'
                        ? $current->getHoverFile()
                        : $current->getPreviewFile();

                    if ($file) {
                        $doomed[] = $file;
                    }
                }
            } catch (PresetNotFoundException) {
                // The update below reports this properly.
            }
        }

        if (property_exists($payload, 'before')) {
            $cmd->setBefore($payload->before ?: null);
        }

        if (property_exists($payload, 'after')) {
            $cmd->setAfter($payload->after ?: null);
        }

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch($cmd);
        } catch (
            CategoryNotFoundException | CategoryNotAvailableForTargetException $th
        ) {
            throw new ValidationException(
                'The selected category is not available for PromptKit.',
                'category',
                previous: $th
            );
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (TemplateExistsException $th) {
            throw new HttpException(
                message: 'Template already exists',
                statusCode: StatusCode::CONFLICT,
                param: 'template',
                previous: $th
            );
        }

        foreach ($doomed as $file) {
            $this->previews->discard($file);
        }

        return new JsonResponse(new PresetResource($preset));
    }

    /**
     * @param ServerRequestInterface $req
     * @return void
     * @throws ValidationException
     */
    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'title' => 'string|max:255',
            'description' => 'nullable|string',
            'status' => 'nullable|in:' . implode(",", array_map(fn(Status $status) => $status->value, Status::cases())),
            'template' => 'nullable|string',
            'image' => 'nullable|string',
            'color' => 'nullable|string',
            'model' => 'nullable|string',
            'category' => 'nullable|string',
            // A JSON string on a multipart submit, an object on a JSON one.
            'settings' => 'sometimes|nullable',
            'is_locked' => 'sometimes|boolean',
            'remove_preview' => 'sometimes|boolean',
            'remove_hover' => 'sometimes|boolean',
            'preview' => 'sometimes|uploaded_file',
            'hover' => 'sometimes|uploaded_file',
            'before' => 'nullable|uuid',
            'after' => 'nullable|uuid'
        ]);
    }
}
