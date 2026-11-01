<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\DocumentReader\Readers\WordDocumentReader;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PHPUnit\Framework\TestCase;

final class WordDocumentReaderTest extends TestCase
{
    public function testTableOnlyDocumentRetainsItsTextInReadingOrder(): void
    {
        $word = new PhpWord();
        $table = $word->addSection()->addTable();
        $table->addRow();
        $table->addCell()->addText('Procédure');
        $table->addCell()->addText('Activer le compte');
        $table->addRow();
        $table->addCell()->addText('Vérification');
        $table->addCell()->addText('Confirmer les accès');
        $path = tempnam(sys_get_temp_dir(), 'word-reader-');
        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);
            $reader = new WordDocumentReader();
            $text = $reader->read(file_get_contents($path));
            self::assertSame('Procédure Activer le compte Vérification Confirmer les accès', trim($text));
            self::assertSame('Procédure', $reader->read(file_get_contents($path), 9));
        } finally {
            unlink($path);
        }
    }
}
