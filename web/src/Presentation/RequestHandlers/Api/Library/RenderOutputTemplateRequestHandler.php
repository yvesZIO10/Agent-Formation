<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\DownloadResponse;
use Presentation\Validation\Validator;
use Preset\Application\Services\OutputTemplateDataBuilder;
use Preset\Application\Services\OutputTemplateFieldFiller;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Exceptions\PresetOutputTemplateNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Documents\Templates\OutputTemplateFilters;
use Shared\Infrastructure\Documents\Templates\OutputTemplateRenderService;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/output-template-export', method: RequestMethod::POST)]
class RenderOutputTemplateRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $ac,
        private Validator $validator,
        private PresetOutputTemplateRepositoryInterface $repo,
        private OutputTemplateDataBuilder $dataBuilder,
        private OutputTemplateFieldFiller $fieldFiller,
        private OutputTemplateRenderService $renderer,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'output_template_id' => 'required|uuid',
        ]);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $document = $this->readDocument((string) $request->getAttribute('id'));
        $this->ac->denyUnlessGranted(Permission::LIBRARY_ITEM_READ, $user, $document);

        // A Canvas document belongs to the PromptKit its chat was started from.
        $preset = $document instanceof ArtifactEntity
            ? $document->getConversation()?->getPreset()
            : $document->getPreset();
        if (!$preset) {
            throw new HttpException(
                message: __('This document is not linked to a PromptKit template.'),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY
            );
        }

        $payload = $this->payload($request);
        $outputTemplate = $this->readOutputTemplate((string) $payload['output_template_id']);

        if (!$outputTemplate->getPreset()->getId()->equals($preset->getId())) {
            throw new HttpException(
                message: __('The selected output template does not belong to this PromptKit template.'),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'output_template_id'
            );
        }

        // A Canvas document can be shared while the chat it came from is not.
        // The answers live in that chat, so they only reach the file for
        // someone who may read it; anything else is read from the document.
        $conversation = $document instanceof ArtifactEntity ? $document->getConversation() : null;
        $data = $this->dataBuilder->build(
            $document,
            $conversation === null
                || $this->ac->isGranted(Permission::LIBRARY_ITEM_READ, $user, $conversation)
        );

        // Anything the layout asks for that the form did not carry is read out
        // of the document that was just generated, rather than left blank.
        $inventory = $outputTemplate->getInventory();
        if ($inventory !== null) {
            $data = $this->fieldFiller->fill(
                $document->getWorkspace(),
                $inventory,
                $data,
                (string) $document->getContent()->value
            );
        }

        $rendered = $this->renderer->render(
            $outputTemplate,
            $data,
            (string) $document->getTitle()->value,
            // Dates and amounts are written the way the reader of the document
            // reads them, not the way the server happens to be configured.
            $this->localeOf($request)
        );

        return new DownloadResponse(
            $rendered->getContent(),
            $rendered->getFilename(),
            strlen($rendered->getContent())
        );
    }

    private function localeOf(ServerRequestInterface $request): string
    {
        $locale = $request->getAttribute('locale');
        $code = is_array($locale) ? ($locale['code'] ?? null) : null;

        return is_string($code) && $code !== ''
            ? $code
            : OutputTemplateFilters::DEFAULT_LOCALE;
    }

    private function readDocument(string $id): DocumentEntity|ArtifactEntity
    {
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if ($item instanceof DocumentEntity || $item instanceof ArtifactEntity) {
            return $item;
        }

        throw new NotFoundException();
    }

    private function readOutputTemplate(string $id): PresetOutputTemplateEntity
    {
        try {
            return $this->repo->ofId(new Id($id));
        } catch (PresetOutputTemplateNotFoundException $th) {
            throw new NotFoundException(param: 'output_template_id', previous: $th);
        }
    }
}
