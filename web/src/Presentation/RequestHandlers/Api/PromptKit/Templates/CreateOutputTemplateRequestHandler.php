<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\PromptKit\Templates;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\PresetOutputTemplateResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Application\Services\PromptKitPlanService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Presentation\Validation\ValidationException;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Repositories\PresetOutputTemplateRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Documents\Templates\OutputTemplateInventory;
use Shared\Infrastructure\Documents\Templates\UnreadableOutputTemplateException;
use Shared\Infrastructure\Documents\Templates\UnreadableOutputTemplateReason;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use Shared\Infrastructure\Uploads\OutputTemplateUploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Stores an output template on a PromptKit template.
 *
 * Without an id it only reads the file and returns the variables it asks for.
 * The create page has no template to attach files to yet, but its prompt is
 * built from those variables, so it needs them before anything is saved.
 */
#[Route(path: '/[uuid:id]/output-templates', method: RequestMethod::POST)]
#[Route(path: '/output-templates/inspect', method: RequestMethod::POST)]
class CreateOutputTemplateRequestHandler extends TemplateApi implements RequestHandlerInterface
{
    private const MAX_TEMPLATE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private Dispatcher $dispatcher,
        private PresetAccessControl $ac,
        private Validator $validator,
        private PresetOutputTemplateRepositoryInterface $repo,
        private EntityManagerInterface $em,
        private CdnInterface $cdn,
        private OutputTemplateInventory $inventory,
        private PromptKitPlanService $plans,
        private PersistentRateLimiter $rateLimiter,
        private OutputTemplateUploadPolicy $uploads,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $id = $request->getAttribute('id');
        $preset = null;

        if ($id) {
            $preset = $this->readPreset((string) $id);
            $this->ac->denyUnlessGranted(Permission::PRESET_EDIT, $user, $preset);
        } elseif (!$this->plans->isEnabled($workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        } else {
            // Reading stores nothing, so nothing else bounds it: each call
            // opens up to 10 MB of Office file in memory.
            $decision = $this->rateLimiter->consume(
                'promptkit-output-template-inspect',
                (string) $workspace->getId() . ':' . (string) $user->getId(),
                30,
                600,
            );

            if (!$decision->allowed) {
                throw new HttpException(
                    message: __('Too many files analysed in a short time. Wait a moment, then try again.'),
                    statusCode: StatusCode::TOO_MANY_REQUESTS,
                    errorCode: 'rate_limited',
                );
            }
        }

        /** @var UploadedFileInterface $uploadedFile */
        $uploadedFile = $request->getUploadedFiles()['file'];

        $this->assertSizeIsWorkable($uploadedFile);

        // The type is proven by the content: the client decides neither the
        // stored extension nor the media type.
        try {
            $upload = $this->uploads->validate($uploadedFile);
        } catch (UploadValidationException $exception) {
            throw new ValidationException(
                __('This file cannot be used as a template: upload a Word, Excel, PowerPoint or HTML file of 25 MB at most.'),
                'file',
                previous: $exception
            );
        }

        $extension = $upload->extension;
        $contents = $upload->contents;

        // Read the file before storing it. A template nobody can open is
        // refused while the person can still replace it, rather than failing
        // at export time in front of whoever asked for the document.
        try {
            $inventory = $this->inventory->analyze($contents, $extension);
        } catch (UnreadableOutputTemplateException $error) {
            throw new HttpException(
                message: $this->explainRefusal($error),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'file',
                previous: $error,
                errorCode: $error->reason->value,
            );
        }

        if (!$preset) {
            return new JsonResponse([
                'object' => 'output_template_inventory',
                'inventory' => $inventory,
            ]);
        }

        $objectKey = ltrim($this->cdn->generatePath($extension, $workspace, $user), '/');
        $cdnPath = '/' . $objectKey;
        $this->cdn->write($cdnPath, $contents);

        $file = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($objectKey),
            new Url($this->cdn->getUrl($objectKey)),
            new Size($upload->size)
        );

        $payload = (array) $request->getParsedBody();
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            $title = trim(pathinfo((string) $uploadedFile->getClientFilename(), PATHINFO_FILENAME));
        }

        if ($title === '') {
            $title = 'PromptKit output template';
        }

        $template = new PresetOutputTemplateEntity(
            $preset,
            $file,
            $title,
            $extension
        );
        $template->setInventory($inventory);

        $makeDefault = filter_var($payload['is_default'] ?? false, FILTER_VALIDATE_BOOL);
        if ($makeDefault || !$preset->getDefaultOutputTemplate()) {
            $template->setDefault(true);
            $preset->setDefaultOutputTemplate($template);
        } else {
            $preset->addOutputTemplate($template);
        }

        try {
            $this->em->persist($file);
            $this->repo->add($template);
            $this->em->flush();
        } catch (Throwable $th) {
            try {
                $this->cdn->delete($cdnPath);
            } catch (Throwable) {
                // Best effort rollback; keep the original persistence error.
            }

            throw $th;
        }

        return new JsonResponse(
            new PresetOutputTemplateResource($template),
            StatusCode::CREATED
        );
    }

    /**
     * A template is opened, filled and written out entirely in memory, while
     * the browser waits. There is no size beyond which that stops working
     * gracefully — it just gets slower until something times out — so the line
     * is drawn where a designed layout has no business being.
     */
    private function assertSizeIsWorkable(UploadedFileInterface $file): void
    {
        $size = (int) $file->getSize();

        if ($size <= self::MAX_TEMPLATE_BYTES) {
            return;
        }

        throw new HttpException(
            message: __(
                'This file is %1$s MB. An output template is a layout, not a document: keep it under %2$s MB by removing the images or the sample content it carries.',
                (string) round($size / 1048576, 1),
                (string) (self::MAX_TEMPLATE_BYTES / 1048576)
            ),
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            param: 'file',
            errorCode: 'output_template_too_large',
        );
    }

    /**
     * Says what is wrong with the file and what to do about it.
     *
     * A refusal the person cannot act on is only marginally better than the
     * export failing later, so every case names the cause and the fix.
     */
    private function explainRefusal(UnreadableOutputTemplateException $error): string
    {
        $expected = strtoupper($error->format);
        $detected = strtoupper((string) $error->detectedFormat);

        return match ($error->reason) {
            UnreadableOutputTemplateReason::EMPTY_FILE
                => __('This file is empty. Upload the %s template you designed.', $expected),

            UnreadableOutputTemplateReason::LEGACY_OFFICE_FORMAT
                => __('This file uses the old Office format (.doc, .xls or .ppt). Open it in Office, then use "Save as" to save it in %s.', $expected),

            UnreadableOutputTemplateReason::PASSWORD_PROTECTED
                => __('This file is password-protected, so its content cannot be read. Remove the password in Office, then upload it again.'),

            UnreadableOutputTemplateReason::WRONG_OFFICE_FORMAT
                => __('This file is a %1$s document renamed to %2$s. Upload it as %1$s, or export it to %2$s from Office.', $detected, $expected),

            UnreadableOutputTemplateReason::NOT_AN_OFFICE_FILE
                => __('This file is not an Office document. Check that you picked the right file: a %s template is expected.', $expected),

            UnreadableOutputTemplateReason::UNSUPPORTED_FORMAT
                => __('Output templates accept DOCX, XLSX, HTML and PPTX only.'),

            UnreadableOutputTemplateReason::UNBALANCED_BLOCK
                => __('A repeated or conditional section is not closed. Every ${each:name} needs its ${/each:name}, and the same goes for ${if:name} and ${unless:name}.'),

            UnreadableOutputTemplateReason::NESTED_BLOCK
                => __('A repeated or conditional section contains another one. Only one level is supported: flatten the inner section.'),

            UnreadableOutputTemplateReason::BLOCKS_NOT_SUPPORTED
                => __('Repeated and conditional sections are not available in %s. Use DOCX or HTML for them, or remove the ${each:…} and ${if:…} markers.', $expected),

            UnreadableOutputTemplateReason::DAMAGED
                => __('This %s file is damaged and cannot be opened. Open it in Office and save a fresh copy, then upload that one.', $expected),
        };
    }

    private function validateRequest(ServerRequestInterface $request): void
    {
        $this->validator->validateRequest($request, [
            'file' => 'required|uploaded_file|mimes:docx,xlsx,html,pptx',
            'title' => 'nullable|string|max:255',
            'is_default' => 'nullable|boolean',
        ]);
    }

    private function readPreset(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }
    }
}
