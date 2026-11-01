<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\ValueObjects\Meta;

final class LibraryItemMetaResourceFilter
{
    private const HIDDEN_KEYS = [
        'falai_cancel_url',
        'falai_id',
        'falai_response_url',
        'falai_status_url',
        'falai_webhook_digests',
        'gateway_request_id',
        'luma_id',
        'provider_request_id',
        'request_id',
    ];

    public static function publicMeta(Meta $meta): Meta
    {
        $data = $meta->data ?? [];
        foreach (array_keys($data) as $key) {
            $normalized = strtolower((string) $key);
            if (
                in_array($normalized, self::HIDDEN_KEYS, true)
                || str_starts_with($normalized, 'falai_')
                || str_starts_with($normalized, 'luma_')
                || str_starts_with($normalized, 'provider_')
                || str_ends_with($normalized, '_response_url')
                || str_ends_with($normalized, '_request_id')
                || str_ends_with($normalized, '_generation_id')
                || (
                    str_ends_with($normalized, '_id')
                    && preg_match('/^(falai|luma|provider|gateway)_/', $normalized)
                )
            ) {
                unset($data[$key]);
            }
        }

        return new Meta($data ?: null);
    }
}
