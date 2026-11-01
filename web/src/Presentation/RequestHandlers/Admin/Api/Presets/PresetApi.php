<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Presets;

use Easy\Router\Attributes\Path;
use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\ImageFileEntity;
use InvalidArgumentException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Preset\Infrastructure\Services\PresetPreviewStore;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

#[Path('/presets')]
abstract class PresetApi extends AdminApi
{
    /**
     * PHP drops the whole body -- every field as well as the files -- when a
     * multipart request is larger than post_max_size, which would otherwise
     * surface as the form complaining that its title is missing. Nothing else
     * sends an empty multipart body, so this is safe to read as the upload
     * being too big.
     *
     * @throws UnprocessableEntityException
     */
    protected function assertBodyReceived(ServerRequestInterface $request): void
    {
        $type = $request->getHeaderLine('Content-Type');

        if (!str_contains(strtolower($type), 'multipart/form-data')) {
            return;
        }

        if ($request->getParsedBody() || $request->getUploadedFiles()) {
            return;
        }

        $limit = ini_get('post_max_size') ?: '?';

        throw new UnprocessableEntityException(
            'The upload is too large. The server accepts at most ' . $limit
                . ' per request.',
            param: 'preview'
        );
    }

    /**
     * The settings object, however the form sent it.
     *
     * The admin form travels as multipart so the card artwork can ride along
     * with it, and form data has no nested objects and no null -- so settings
     * arrive as a JSON string there and as an object on a JSON request.
     */
    protected function readSettings(mixed $settings): ?array
    {
        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }

        if (is_object($settings)) {
            $settings = json_decode(json_encode($settings), true);
        }

        return is_array($settings) ? $settings : null;
    }

    /**
     * Card artwork uploaded with the form, stored and ready to be attached.
     *
     * Both slots are optional: an absent one means "leave it alone", which is
     * not the same as the remove_* flags that clear it.
     *
     * @return array{0: ?ImageFileEntity, 1: ?AbstractFileEntity} still, motion
     * @throws UnprocessableEntityException on an unsupported or unreadable file
     */
    protected function readArtwork(
        ServerRequestInterface $request,
        PresetPreviewStore $store
    ): array {
        $files = $request->getUploadedFiles();

        return [
            $this->store(
                $files['preview'] ?? null,
                'preview',
                fn(UploadedFileInterface $file) => $store->storeStill($file)
            ),
            $this->store(
                $files['hover'] ?? null,
                'hover',
                fn(UploadedFileInterface $file) => $store->storeMotion($file)
            ),
        ];
    }

    private function store(
        mixed $file,
        string $param,
        callable $store
    ): ?AbstractFileEntity {
        if (!$file instanceof UploadedFileInterface || !$file->getSize()) {
            return null;
        }

        try {
            return $store($file);
        } catch (InvalidArgumentException $th) {
            // The store's message can name the sniffed MIME type or an
            // image library failure: keep it in `previous`, not the response.
            throw new UnprocessableEntityException(
                'The file could not be read or its type is not supported.',
                param: $param,
                previous: $th
            );
        }
    }
}
