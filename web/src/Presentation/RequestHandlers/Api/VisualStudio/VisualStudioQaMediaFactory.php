<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Progress;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Title;
use Billing\Domain\ValueObjects\CreditCount;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Voice\Domain\Entities\VoiceEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class VisualStudioQaMediaFactory
{
    private const VIDEO_MP4_BASE64 = 'AAAAIGZ0eXBpc29tAAACAGlzb21pc28yYXZjMW1wNDEAAAMPbW9vdgAAAGxtdmhkAAAAAAAAAAAAAAAAAAAD6AAAA+gAAQAAAQAAAAAAAAAAAAAAAAEAAAAAAAAAAAAAAAAAAAABAAAAAAAAAAAAAAAAAABAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAgAAAjp0cmFrAAAAXHRraGQAAAADAAAAAAAAAAAAAAABAAAAAAAAA+gAAAAAAAAAAAAAAAAAAAAAAAEAAAAAAAAAAAAAAAAAAAABAAAAAAAAAAAAAAAAAABAAAAAAKAAAABaAAAAAAAkZWR0cwAAABxlbHN0AAAAAAAAAAEAAAPoAAAAAAABAAAAAAGybWRpYQAAACBtZGhkAAAAAAAAAAAAAAAAAABAAAAAQABVxAAAAAAALWhkbHIAAAAAAAAAAHZpZGUAAAAAAAAAAAAAAABWaWRlb0hhbmRsZXIAAAABXW1pbmYAAAAUdm1oZAAAAAEAAAAAAAAAAAAAACRkaW5mAAAAHGRyZWYAAAAAAAAAAQAAAAx1cmwgAAAAAQAAAR1zdGJsAAAAuXN0c2QAAAAAAAAAAQAAAKlhdmMxAAAAAAAAAAEAAAAAAAAAAAAAAAAAAAAAAKAAWgBIAAAASAAAAAAAAAABFUxhdmM2Mi4xMS4xMDAgbGlieDI2NAAAAAAAAAAAAAAAGP//AAAAL2F2Y0MBQsAK/+EAGGdCwAraCjfkwEQAAAMABAAAAwAIPEiagAEABGjOD8gAAAAQcGFzcAAAAAEAAAABAAAAFGJ0cnQAAAAAAAAUqAAAAAAAAAAYc3R0cwAAAAAAAAABAAAAAQAAQAAAAAAcc3RzYwAAAAAAAAABAAAAAQAAAAEAAAABAAAAFHN0c3oAAAAAAAAClQAAAAEAAAAUc3RjbwAAAAAAAAABAAADPwAAAGF1ZHRhAAAAWW1ldGEAAAAAAAAAIWhkbHIAAAAAAAAAAG1kaXJhcHBsAAAAAAAAAAAAAAAALGlsc3QAAAAkqXRvbwAAABxkYXRhAAAAAQAAAABMYXZmNjIuMy4xMDAAAAAIZnJlZQAAAp1tZGF0AAACVQYF//9R3EXpvebZSLeWLNgg2SPu73gyNjQgLSBjb3JlIDE2NSByMzIyMyAwNDgwY2IwIC0gSC4yNjQvTVBFRy00IEFWQyBjb2RlYyAtIENvcHlsZWZ0IDIwMDMtMjAyNSAtIGh0dHA6Ly93d3cudmlkZW9sYW4ub3JnL3gyNjQuaHRtbCAtIG9wdGlvbnM6IGNhYmFjPTAgcmVmPTEgZGVibG9jaz0wOi0zOi0zIGFuYWx5c2U9MDowIG1lPWRpYSBzdWJtZT0wIHBzeT0xIHBzeV9yZD0yLjAwOjAuNzAgbWl4ZWRfcmVmPTAgbWVfcmFuZ2U9MTYgY2hyb21hX21lPTEgdHJlbGxpcz0wIDh4OGRjdD0wIGNxbT0wIGRlYWR6b25lPTIxLDExIGZhc3RfcHNraXA9MSBjaHJvbWFfcXBfb2Zmc2V0PTAgdGhyZWFkcz0zIGxvb2thaGVhZF90aHJlYWRzPTEgc2xpY2VkX3RocmVhZHM9MCBucj0wIGRlY2ltYXRlPTEgaW50ZXJsYWNlZD0wIGJsdXJheV9jb21wYXQ9MCBjb25zdHJhaW5lZF9pbnRyYT0wIGJmcmFtZXM9MCB3ZWlnaHRwPTAga2V5aW50PTI1MCBrZXlpbnRfbWluPTEgc2NlbmVjdXQ9MCBpbnRyYV9yZWZyZXNoPTAgcmM9Y3JmIG1idHJlZT0wIGNyZj0yMy4wIHFjb21wPTAuNjAgcXBtaW49MCBxcG1heD02OSBxcHN0ZXA9NCBpcF9yYXRpbz0xLjQwIGFxPTAAgAAAADhliIQ6JigACQLJycnJycnJycnXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXg==';

    private const AUDIO_MP3_BASE64 = 'SUQzBAAAAAAAIlRTU0UAAAAOAAADTGF2ZjYyLjMuMTAwAAAAAAAAAAAAAAD/83DAAAAAAAAAAAAASW5mbwAAAA8AAAASAAAIDwAjIyMjIzAwMDAwMD09PT09SkpKSkpKV1dXV1dkZGRkZGRxcXFxcX5+fn5+fouLi4uLmJiYmJiYpaWlpaWlsrKysrK/v7+/v7/MzMzMzNnZ2dnZ2ebm5ubm8vLy8vLy//////8AAAAATGF2YzYyLjExAAAAAAAAAAAAAAAAJAPMAAAAAAAACA/pwOfPAAAAAAAAAAAAAAAAAP/zQMQAFEiOgBdYMAA/3LhG43G43G43G6enpIxGIYfyMUlJGHLi8AJyFnDAIxALWLUD4DgMBhZNMHAQBAEHS5/lHTnLv0hjgN+kMcu/u6f6gGf7unLh8EAQ0/5cHw+qgggBLEQEAYEA//NCxAkW6dKxv42gA6AAAAOIRrwnwnvhPQA0+RwDBILMi9AEniUxZwGUeBzg2YLRgxV7yZIqRUy/xQQhYho5oyv/mReLyJdLqX/+Xi8Yl0upF4vI///l0umReLwKSCot/////////gVA//NAxAkWOIYcAd/QAAowA8AGBQA0YBEAMmAZAJJgDYDsYFqDlGHaimBiP7RUZywKFmIdBF5gNABcYDOBeH2amCEHHjGXIEQKXHmv/3b0fYvV//34jv///fFv/3fWijR9tY5ZF4q3FDz/80LECxTaphQAD8SMCoAyYAcA1GBLwehpDwIYYBiAZmADABRbNQdajTxQAeKwAn9PyZO3Tt/Xtr/83RLb/uq89v/Q7p252+v+/5urpZq43Qkp+n0xlbEgAK+DDACfNePCfnY6vgQimJ7/80DEExDogiIsDn6EGA1qzhm1gFMYA6ALlpEx2vuJD44AHJsq0pY9iPbdX9v+pjv5nddp/r/1No6bf+asWmsB/ITOVeWOpTzsdXgIRTI4MB5U2DPAgJ4wCMAVLMJjs7cSHxwAUUR/ev/zQsQqEPiGIWwOfoT8Zdp7xe7rVsu/2qI5D/Sqqhl7VOkk//u6kUgAGAm8+y86lPekrIAuGZWhgQqfwaB8BLGATgCYGAAEx2duJD44ALKI7Zytvv3fs60Lq17/VyN3//7It//+pe3/pv/zQMRCD6CGIZAOfoRcIuaEeHIACiwM1IMDDYqjWkAMIwEEAfMAKAAi26p2IO+MAFiMX/9Xp/9v/Xp6bdfVf//S3/orrq3ZP3/6/7ta3Ub1x3+2qpX/zpI3YiamABABzAHgEIwM9dCN//NCxF4SkqYYAKfExH5gLQwEcAdMAMAAC26p2IOWOAGCMX/6f/+v//9N///Svf9Pb40UmL/1JR1oMxDX7Pu9SnYA/VtjrJc6krsU7OC4ZpTGBRoXRpqwD0YBqAGg4AISLZ25ENkABEpz//NAxG8RWe4YAAfEcPuWqnuyXt477ndP9mQ/0/9fI///IVX1+vqTJgmzAiYfIBgQYGkaGBzqBxtGAEwYCiAKgIAgLXqBsMdsgAOFEff///t99v/TVv/0/+//t9B73oRV/9dkTf/V9K3/80LEhA+ohiFqDn6EncqPMAARdWzEs3snqQOlt+FjmZRg3y8Hw8BwCgP0cGJv/GJWSAIPmlfemrX+236dPrvXvpr///Z1u//9afsAKlghNy55Z1Ju5RuIj+coGBPlfhpcgCMAgGMOABH/80DEoRGZ7hgAp8TETdrbsRMkAIHz4Fr0Wben9Nso9DrH/+7/9T7VYBqd//9lFZAqyYzU6z7HMR+ghS9AcWdThgf5xUblIAyGAtgBIKAJC7aw7KH3IAEBqXuvWuXjU2irzKMmdULirf/zQsS1DsCCLlQWPKChI55A63XsTWrEP9pb/3n4ji2x3fvbuZGKobL7LfLJGDPjqFiC5AByMDgIjBWT245eYBwMCBADQEAiAYALRPVsbmQALzHvL/vZEp0S/226u27JS6+2myf+Tnb67//zQMTWEBiCJZQOPoTce7O73p1+vfv07um1sVpvm7ffXa9hxlFMQU1FMy4xMDBVVVVVVVVVlAAZuOOSD/w/959/ef/+G5uRPUuguYVAvMcR0OqguMVBKMIgGQGD4EkGIiCDihwuH59T//NCxPAUWIYY0g5+hLxBBDpezD/u/sfyFv//9Oqx3/+1AgEwg00AAAgBiCMBdX/CCDTLxWB/zTTNkUwCzYp/YcSDPdRNVBQwiKDAIdMhFHf7MRhUwWBw4BpVMm7/+AgonQ6kKgpdypn1//NAxPoWuqoQAKfExP//UwYIXjQfWu11rNbuP//+riHJZahiKOXWjUNVZbKcv////Z2/biSyxWjEsd/eNaVRqrS0v//////v/F4cscqSich+Nz8s5vHKmpsQVWEj36gwD5qIAGHwqE3/80LE6hGwfmGfXXgCYSBrEv+4oGP6gaVMQU1FMy4xMDBMQU1FMy4xMDBVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVX/80DE/ytiCnDVmeAAVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVf/zQsSjAAADSAHAAABVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVQ==';

    public function __construct(
        private LibraryItemRepositoryInterface $repo,
        private CdnInterface $cdn,
    ) {}

    public function createImage(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $model,
        array $params
    ): ImageEntity {
        $bytes = $this->createPngBytes($params);
        $file = $this->createImageFile($workspace, $user, $bytes, 320, 180);
        $url = $this->cdn->getUrl($file->getObjectKey()->value);
        $image = new ImageEntity(
            $workspace,
            $user,
            new Model($model),
            RequestParams::fromArray($params),
            new CreditCount(0)
        );

        $image->setTitle(new Title('[QA] Canva image'));
        $image->setOutputFile($file);
        $image->setState(State::COMPLETED);
        $image->setProgress(new Progress(100));
        $this->addQaMeta($image, $params, $model);
        $image->addMeta('provider_output_url', $url);
        $image->addMeta('provider_response_url', $url);

        $this->repo->add($image)->flush();

        return $image;
    }

    public function createVideo(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $model,
        array $params
    ): VideoEntity {
        $videoFile = $this->createFile(
            $workspace,
            $user,
            'mp4',
            base64_decode(self::VIDEO_MP4_BASE64, true) ?: ''
        );
        $cover = $this->createImageFile($workspace, $user, $this->createPngBytes($params), 320, 180);
        $video = new VideoEntity(
            $workspace,
            $user,
            new Model($model),
            RequestParams::fromArray($params),
            new CreditCount(0)
        );

        $video->setTitle(new Title('[QA] Canva video'));
        $video->setOutputFile($videoFile);
        $video->setCoverImage($cover);
        $video->setState(State::COMPLETED);
        $video->setProgress(new Progress(100));
        $this->addQaMeta($video, $params, $model);

        $this->repo->add($video)->flush();

        return $video;
    }

    public function createSpeech(
        WorkspaceEntity $workspace,
        UserEntity $user,
        VoiceEntity $voice,
        array $params
    ): SpeechEntity {
        $audioFile = $this->createFile(
            $workspace,
            $user,
            'mp3',
            base64_decode(self::AUDIO_MP3_BASE64, true) ?: ''
        );
        $speech = new SpeechEntity(
            $workspace,
            $user,
            $audioFile,
            new Title('[QA] Canva speech'),
            new Content((string) ($params['prompt'] ?? '')),
            $voice,
            RequestParams::fromArray($params),
            new CreditCount(0)
        );

        $speech->setProgress(new Progress(100));
        $this->addQaMeta($speech, $params, $voice->getModel()->value);

        $this->repo->add($speech)->flush();

        return $speech;
    }

    private function createFile(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $extension,
        string $bytes
    ): FileEntity {
        $objectKey = $this->cdn->generatePath($extension, $workspace, $user);
        $this->cdn->write($objectKey, $bytes);

        return new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($objectKey),
            new Url($this->cdn->getUrl($objectKey)),
            new Size(strlen($bytes))
        );
    }

    private function createImageFile(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $bytes,
        int $width,
        int $height
    ): ImageFileEntity {
        $objectKey = $this->cdn->generatePath('png', $workspace, $user);
        $this->cdn->write($objectKey, $bytes);

        return new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($objectKey),
            new Url($this->cdn->getUrl($objectKey)),
            new Size(strlen($bytes)),
            new Width($width),
            new Height($height),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj')
        );
    }

    private function createPngBytes(array $params): string
    {
        $width = 320;
        $height = 180;
        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 23, 26, 32);
        $line = imagecolorallocate($image, 58, 65, 77);
        $accent = imagecolorallocate($image, 35, 200, 110);
        $text = imagecolorallocate($image, 242, 245, 247);

        imagefilledrectangle($image, 0, 0, $width, $height, $background);
        for ($x = 0; $x < $width; $x += 24) {
            imageline($image, $x, 0, $x, $height, $line);
        }
        for ($y = 0; $y < $height; $y += 24) {
            imageline($image, 0, $y, $width, $y, $line);
        }
        imagefilledrectangle($image, 18, 18, 302, 162, imagecolorallocate($image, 31, 36, 43));
        imagerectangle($image, 18, 18, 302, 162, $accent);
        imagestring($image, 5, 34, 54, 'Canva QA', $text);
        imagestring($image, 3, 34, 82, $this->summarize((string) ($params['visual_studio_node'] ?? 'node'), 34), $accent);
        imagestring($image, 2, 34, 112, 'No provider call / 0 credits', $text);

        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function addQaMeta(ImageEntity|VideoEntity|SpeechEntity $entity, array $params, string $model): void
    {
        $prompt = (string) ($params['prompt'] ?? '');

        $entity
            ->addMeta('visual_studio_dry_run', true)
            ->addMeta('visual_studio_node', (string) ($params['visual_studio_node'] ?? ''))
            ->addMeta('qa_scenario', (string) ($params['qa_scenario'] ?? 'success'))
            ->addMeta('model', $model)
            ->addMeta('prompt_summary', $this->summarize($prompt))
            ->addMeta('work_folder_context_present', str_contains($prompt, 'Avatawork work folder context'));
    }

    private function summarize(string $value, int $max = 120): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max - 1) . '...';
    }
}
