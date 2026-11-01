<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Presets;

use Category\Domain\Exceptions\CategoryNotFoundException;
use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Preset\Infrastructure\Services\PresetPreviewStore;
use Presentation\Resources\Admin\Api\PresetResource;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Preset\Domain\Exceptions\TemplateExistsException;

#[Route(path: '/', method: RequestMethod::POST)]
class CreatePresetRequestHandler extends PresetApi implements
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
        $payload = (object) $request->getParsedBody();

        $cmd = new CreatePresetCommand(
            $payload->type ?? Type::COMPLETION->value,
            $payload->title,
        );

        if (property_exists($payload, 'description')) {
            $cmd->setDescription($payload->description);
        }

        if (property_exists($payload, 'status')) {
            $cmd->setStatus((int) $payload->status);
        }

        if (property_exists($payload, 'template')) {
            $cmd->setTemplate($payload->template);
        }

        if (property_exists($payload, 'image')) {
            $cmd->setImage($payload->image);
        }

        if (property_exists($payload, 'color')) {
            $cmd->setColor($payload->color);
        }

        if (property_exists($payload, 'model')) {
            $cmd->setModel($payload->model ?: null);
        }

        if (property_exists($payload, 'category')) {
            $cmd->setCategoryId($payload->category);
        }

        if (property_exists($payload, 'settings')) {
            $cmd->setSettings($this->readSettings($payload->settings));
        }

        if (property_exists($payload, 'is_locked')) {
            $cmd->setLocked((bool) $payload->is_locked);
        }

        // Stored before the preset exists, so a rejected file fails the whole
        // request rather than leaving a template the admin has to illustrate
        // on a second trip. A stored object with no preset to attach it to is
        // the cheaper accident of the two.
        [$preview, $hover] = $this->readArtwork($request, $this->previews);

        $cmd->setPreviewFile($preview);
        $cmd->setHoverFile($hover);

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
        } catch (TemplateExistsException $th) {
            throw new HttpException(
                message: 'Template already exists',
                statusCode: StatusCode::CONFLICT,
                param: 'template',
                previous: $th
            );
        }

        return new JsonResponse(
            new PresetResource($preset),
            StatusCode::CREATED
        );
    }

    /**
     * @param ServerRequestInterface $req
     * @return void
     * @throws ValidationException
     */
    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'type' => 'string|in:' . implode(",", array_map(fn (Type $type) => $type->value, Type::cases())),
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'integer|in:' . implode(",", array_map(fn (Status $type) => $type->value, Status::cases())),
            'template' => 'nullable|string',
            'image' => 'nullable|string',
            'color' => 'nullable|string',
            'model' => 'nullable|string',
            'category' => 'nullable|uuid',
            // A JSON string on a multipart submit, an object on a JSON one.
            'settings' => 'sometimes|nullable',
            'is_locked' => 'sometimes|boolean',
            'preview' => 'sometimes|uploaded_file',
            'hover' => 'sometimes|uploaded_file'
        ]);
    }
}
