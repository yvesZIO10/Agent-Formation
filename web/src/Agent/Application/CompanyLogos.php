<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The logo of a company (lot 5, D): on its guides and the title of its
 * tutorials. PNG or JPEG of 1 MB at most, decoded and drawn again, so
 * nothing but pixels is kept; never larger than 800 x 400. Private, in the
 * media bucket of the company.
 */
class CompanyLogos
{
    public const MAX_BYTES = 1024 * 1024;
    private const MAX_WIDTH = 800;
    private const MAX_HEIGHT = 400;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private ImageUploadHelper $images,
    ) {
    }

    /** @throws InvalidArgumentException A file that is not a small PNG or JPEG. */
    public function save(WorkspaceEntity $workspace, UploadedFileInterface $file): void
    {
        // What arrived, not what the browser says it sent.
        if (($file->getSize() ?? 0) > self::MAX_BYTES || strlen((string) $file->getStream()) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Le logo fait 1 Mo au plus.');
        }
        try {
            $type = $this->images->resolveType($file);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Le logo est une image PNG ou JPEG.');
        }
        if (!in_array($type['mime'], ['image/png', 'image/jpeg'], true)) {
            throw new InvalidArgumentException('Le logo est une image PNG ou JPEG.');
        }
        $file->getStream()->rewind();
        $source = @imagecreatefromstring($file->getStream()->getContents());
        if ($source === false) {
            throw new InvalidArgumentException('Ce logo ne se lit pas.');
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $scale = min(1, self::MAX_WIDTH / $w, self::MAX_HEIGHT / $h);
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $logo = imagecreatetruecolor($nw, $nh);
        imagealphablending($logo, false);
        imagesavealpha($logo, true);
        imagefill($logo, 0, 0, (int) imagecolorallocatealpha($logo, 255, 255, 255, 127));
        imagecopyresampled($logo, $source, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($logo, null, 9);
        $png = (string) ob_get_clean();

        $this->remove($workspace);
        $key = self::prefix($workspace) . bin2hex(random_bytes(8)) . '.png';
        $this->store->put($key, $png, 'image/png');
        $workspace->setLogoKey($key);
        $this->em->flush();
    }

    public function remove(WorkspaceEntity $workspace): void
    {
        if ($workspace->getLogoKey() !== null) {
            $this->store->deletePrefix(self::prefix($workspace));
            $workspace->setLogoKey(null);
            $this->em->flush();
        }
    }

    public function png(WorkspaceEntity $workspace): ?string
    {
        $key = $workspace->getLogoKey();

        return $key === null ? null : $this->store->read($key);
    }

    /** The logo on white, as JPEG: what a PDF draws without a library. */
    public function jpeg(WorkspaceEntity $workspace): ?string
    {
        $png = $this->png($workspace);
        $image = $png === null ? false : @imagecreatefromstring($png);
        if ($image === false) {
            return null;
        }
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        ob_start();
        imagejpeg($flat, null, 90);

        return (string) ob_get_clean();
    }

    /**
     * The colours of the logo, for the background of the guides (retours d'essai du 10/11): the most present colour
     * that is neither white, black nor grey, and a lighter one beside it. Null without a logo or without colour.
     *
     * @return array{0:string,1:string}|null
     */
    public function colors(WorkspaceEntity $workspace): ?array
    {
        $png = $this->png($workspace);
        $image = $png === null ? false : @imagecreatefromstring($png);

        return $image === false ? null : self::dominant($image);
    }

    /** @return array{0:string,1:string}|null */
    public static function dominant(\GdImage $image): ?array
    {
        $small = imagecreatetruecolor(32, 32);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 32, 32, imagesx($image), imagesy($image));
        $buckets = [];
        for ($y = 0; $y < 32; $y++) {
            for ($x = 0; $x < 32; $x++) {
                $c = imagecolorat($small, $x, $y);
                [$a, $r, $g, $b] = [($c >> 24) & 0x7F, ($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
                $spread = max($r, $g, $b) - min($r, $g, $b);
                if ($a > 60 || $spread < 40 || max($r, $g, $b) < 40) {
                    continue; // Transparent, grey, white or black: not a brand colour.
                }
                $key = ($r >> 5) . '-' . ($g >> 5) . '-' . ($b >> 5);
                $buckets[$key] ??= [0, 0, 0, 0];
                $buckets[$key] = [$buckets[$key][0] + 1, $buckets[$key][1] + $r, $buckets[$key][2] + $g, $buckets[$key][3] + $b];
            }
        }
        if ($buckets === []) {
            return null;
        }
        usort($buckets, static fn(array $p, array $q): int => $q[0] <=> $p[0]);
        [$n, $r, $g, $b] = $buckets[0];
        $main = [(int) ($r / $n), (int) ($g / $n), (int) ($b / $n)];
        $light = array_map(static fn(int $v): int => (int) min(255, $v + (255 - $v) * 0.45), $main);

        return [sprintf('#%02x%02x%02x', ...$main), sprintf('#%02x%02x%02x', ...$light)];
    }

    /** A short link for the media worker, from inside. */
    public function workerUrl(WorkspaceEntity $workspace, int $seconds, bool $inside = true): ?string
    {
        $key = $workspace->getLogoKey();

        $store = $inside ? $this->store : $this->store->forFilmStudio();

        return $key === null ? null : $store->getUrl($key, $seconds, inside: $inside);
    }

    /** Where the front reads it; the version changes with the logo, so no cache keeps the old one. */
    public static function url(WorkspaceEntity $workspace): ?string
    {
        $key = $workspace->getLogoKey();

        return $key === null ? null : "/api/workspaces/{$workspace->getId()}/logo?v=" . substr(md5($key), 0, 8);
    }

    private static function prefix(WorkspaceEntity $workspace): string
    {
        return "media/{$workspace->getId()}/logo/";
    }
}
