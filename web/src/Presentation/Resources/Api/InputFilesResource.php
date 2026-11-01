<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use File\Domain\Entities\ImageFileEntity;
use JsonSerializable;
use Override;

/**
 * The media a generation was made from.
 *
 * Items generated since input media became first-class carry real file
 * entities and serialize through ImageFileResource, which resolves the URL at
 * request time -- the only way a signed URL is still valid when someone opens
 * the item months later.
 *
 * Older items have nothing to hand: every provider stored the raw upload
 * object into `request_params`, where it became `{}`. Two providers happened
 * to leave something usable behind, so those shapes are recovered below and
 * everything else yields an empty list. Better an absent section than a row of
 * broken thumbnails.
 */
class InputFilesResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(private AbstractLibraryItemEntity $item) {}

    #[Override]
    public function jsonSerialize(): array
    {
        $files = [];

        foreach ($this->item->getInputFiles() as $file) {
            $files[] = $file instanceof ImageFileEntity
                ? new ImageFileResource($file)
                : new FileResource($file);
        }

        return $files ?: $this->legacy();
    }

    /**
     * URLs recoverable from the request params of items generated before this
     * existed. Luma wrote its keyframes as plain URL strings, xAi wrote a
     * single `image_url`, and both echoed parts of the provider request body.
     *
     * @return array<int, array<string, mixed>>
     */
    private function legacy(): array
    {
        $params = (array) $this->item->getRequestParams();
        $urls = [];

        foreach (['frames', 'images'] as $key) {
            foreach ((array) ($params[$key] ?? []) as $value) {
                if (is_string($value) && $value !== '') {
                    $urls[] = $value;
                }
            }
        }

        if (isset($params['image_url']) && is_string($params['image_url'])) {
            $urls[] = $params['image_url'];
        }

        foreach ((array) ($params['keyframes'] ?? []) as $frame) {
            $url = ((array) $frame)['url'] ?? null;

            if (is_string($url)) {
                $urls[] = $url;
            }
        }

        $ref = ((array) ($params['modify_image_ref'] ?? []))['url'] ?? null;
        if (is_string($ref)) {
            $urls[] = $ref;
        }

        // Never a base64 data URI: those are the megabyte blobs older xAi
        // videos inlined, and they are excluded from the payload deliberately.
        $urls = array_filter(
            $urls,
            fn(string $url): bool => !str_starts_with($url, 'data:')
        );

        return array_map(
            fn(string $url): array => [
                'object' => 'image_file',
                'url' => $url,
                'meta' => null,
            ],
            array_values(array_unique($urls))
        );
    }
}
