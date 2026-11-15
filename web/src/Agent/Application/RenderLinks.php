<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;

/**
 * The pages Chromium opens in the media worker (retours d'essai du 10/11): it
 * cannot send the worker's token, so each page has a link signed with it, for
 * one page of one video, for an hour. Anyone else gets a 404.
 */
final class RenderLinks
{
    public const SECONDS = 3600;
    /** The pages a video has: the guide, the slides, a step, its empty background, the mask of its frame. */
    public const PAGE = '/\A(guide|slides|step-[1-9][0-9]{0,2}|background-[1-9][0-9]{0,2}|mask)\z/';

    /** The path of a page, signed: the worker puts its own address in front. */
    public static function path(MediaAssetEntity $asset, string $page, ?int $now = null): string
    {
        return self::signed((string) $asset->getId(), $page, $now);
    }

    /** The same for anything else the worker prints, a certificate (lot 6) for one. */
    public static function signed(string $id, string $page, ?int $now = null): string
    {
        $expires = ($now ?? time()) + self::SECONDS;

        return "/render/{$id}/{$page}?e={$expires}&s=" . self::signature($id, $page, $expires);
    }

    public static function valid(string $asset, string $page, mixed $expires, mixed $signature, ?int $now = null): bool
    {
        if ((preg_match(self::PAGE, $page) !== 1 && $page !== 'certificate') || !is_numeric($expires) || !is_string($signature) || (int) $expires < ($now ?? time())) {
            return false;
        }
        $expected = self::signature($asset, $page, (int) $expires);

        return $expected !== '' && hash_equals($expected, $signature);
    }

    private static function signature(string $asset, string $page, int $expires): string
    {
        $key = trim((string) ($_ENV['MEDIA_WORKER_TOKEN'] ?? getenv('MEDIA_WORKER_TOKEN') ?: ''));

        // Without the worker's token, no page is ever signed: nothing opens.
        return strlen($key) < 32 ? '' : hash_hmac('sha256', "render:{$asset}:{$page}:{$expires}", $key);
    }
}
