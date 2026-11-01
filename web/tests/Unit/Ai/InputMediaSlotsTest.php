<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\InputMediaStore;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Tests\Support\Fixtures;

/**
 * 27/10: Remix gave back only the main references. Every picture a generation
 * was made from is now kept, each with the zone it came in.
 */
final class InputMediaSlotsTest extends TestCase
{
    public function testEveryReferencePictureIsKeptWithItsZone(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturnCallback(fn (string $ext) => 'uploads/' . uniqid() . '.' . $ext);
        $cdn->method('getUrl')->willReturn('https://cdn.test/reference.png');
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $store = new InputMediaStore($cdn, new ImageUploadHelper());

        $files = $store->storeAll([
            'prompt' => 'A bottle on black sand',
            'images' => [$this->png('main.png')],
            'media_style_reference' => [$this->png('style.png')],
            'aspect_ratio' => '1:1',
        ], $workspace, $user);

        self::assertCount(2, $files);
        self::assertSame(['images', 'media_style_reference'], array_map(fn ($file) => $file->getMeta('slot'), $files));
        self::assertSame('style.png', $files[1]->getMeta('name'));
    }

    private function png(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();

        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            $name,
            'image/png',
        );
    }
}
