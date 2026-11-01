<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionExcerpts;
use Ai\Infrastructure\Services\DocumentReader\DocumentReader;
use Dataset\Domain\Entities\FileUnitEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;

/**
 * La base de connaissances d'un assistant se lit avec le lecteur du produit.
 *
 * Une pièce de cette base est un fichier ; la lire ne demandait pas un lecteur
 * spécialisé, seulement de reconnaître ce type de source.
 */
final class KnowledgeBaseReadingTest extends TestCase
{
    public function testAKnowledgeFileIsReadLikeAnyOtherDocument(): void
    {
        $excerpts = $this->excerpts("Le code de vérification est MARJOLAINE-7742.\n");

        $unit = new FileUnitEntity($this->file('note.txt', 46));

        self::assertStringContainsString(
            'MARJOLAINE-7742',
            $excerpts->plainText($unit, 60000)
        );
    }

    public function testAKnowledgeFileIsTruncatedLikeAnyOtherDocument(): void
    {
        $excerpts = $this->excerpts(str_repeat('a', 5000));

        $unit = new FileUnitEntity($this->file('long.txt', 5000));

        self::assertSame(120, mb_strlen($excerpts->plainText($unit, 120)));
    }

    private function excerpts(string $contents): MissionExcerpts
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $files = $this->createMock(FileService::class);
        $files->method('getFileStream')->willReturn($stream);

        // MissionAccess est final : la lecture ne l'appelle pas, une instance
        // non initialisée suffit à satisfaire la signature.
        $access = (new \ReflectionClass(MissionAccess::class))->newInstanceWithoutConstructor();

        return new MissionExcerpts($access, $files, $this->createMock(DocumentReader::class));
    }

    private function file(string $name, int $size): FileEntity
    {
        return new FileEntity(
            new Storage('private'),
            new ObjectKey('assistant/' . $name),
            new Url(),
            new Size($size)
        );
    }
}
