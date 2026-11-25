<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use InvalidArgumentException;

/**
 * How the subtitles of a video look (retouches du 23/11): their size, colour,
 * what is behind them, where they sit, burned into the image by the montage
 * or drawn by the player, shown or hidden when the player opens. The style of
 * a video wins over the company's, which wins over the default.
 */
final class Captions
{
    /** Pixels on a 1080-high image: the worker burns them so, the player scales them to its height. */
    public const SIZES = ['small' => 36, 'medium' => 46, 'large' => 58];
    public const PLATES = ['none', 'dark', 'light'];
    public const POSITIONS = ['bottom', 'top'];
    public const DEFAULT = ['size' => 'medium', 'color' => '#ffffff', 'plate' => 'dark', 'position' => 'bottom', 'burned' => false, 'shown' => true];

    /**
     * The fields given, checked; the others are left out.
     *
     * @return array<string,string|bool>
     * @throws InvalidArgumentException
     */
    public static function read(mixed $style): array
    {
        if (!is_array($style)) {
            throw new InvalidArgumentException('Le style des sous-titres est un objet.');
        }
        $read = [];
        $choice = static function (string $key, array $among) use ($style, &$read): void {
            if (array_key_exists($key, $style)) {
                $read[$key] = in_array($style[$key], $among, true) ? $style[$key] : throw new InvalidArgumentException("{$key} vaut " . implode(', ', $among) . '.');
            }
        };
        $choice('size', array_keys(self::SIZES));
        $choice('plate', self::PLATES);
        $choice('position', self::POSITIONS);
        if (array_key_exists('color', $style)) {
            $color = is_string($style['color']) ? strtolower(trim($style['color'])) : '';
            $read['color'] = preg_match('/\A#[0-9a-f]{6}\z/', $color) === 1 ? $color : throw new InvalidArgumentException('La couleur des sous-titres s’écrit #rrggbb.');
        }
        foreach (['burned', 'shown'] as $key) {
            if (array_key_exists($key, $style)) {
                $read[$key] = is_bool($style[$key]) ? $style[$key] : throw new InvalidArgumentException("{$key} vaut true ou false.");
            }
        }

        return $read;
    }

    /** @return array{size:string,color:string,plate:string,position:string,burned:bool,shown:bool} */
    public static function of(MediaAssetEntity $asset): array
    {
        $own = $asset->getNarration()['edits']['captions'] ?? [];

        /** @var array{size:string,color:string,plate:string,position:string,burned:bool,shown:bool} */
        return (is_array($own) ? $own : []) + $asset->getWorkspace()->getCaptions() + self::DEFAULT;
    }

    /**
     * What the worker draws: the size in pixels, the colour, the plate, the place.
     *
     * @param array{size:string,color:string,plate:string,position:string} $style
     * @return array{size_px:int,color:string,plate:string,position:string}
     */
    public static function forWorker(array $style): array
    {
        return ['size_px' => self::SIZES[$style['size']], 'color' => $style['color'], 'plate' => $style['plate'], 'position' => $style['position']];
    }
}
