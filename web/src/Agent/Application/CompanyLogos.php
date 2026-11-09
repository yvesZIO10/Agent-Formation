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

    /** A short link for the media worker, from inside. */
    public function workerUrl(WorkspaceEntity $workspace, int $seconds): ?string
    {
        $key = $workspace->getLogoKey();

        return $key === null ? null : $this->store->getUrl($key, $seconds, inside: true);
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
