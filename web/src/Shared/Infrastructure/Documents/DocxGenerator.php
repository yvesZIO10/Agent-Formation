<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents;

use RuntimeException;
use ZipArchive;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class DocxGenerator
{
    public function __construct(
        private ?SafeFileRemover $files = null,
    ) {
    }

    private function files(): SafeFileRemover
    {
        return $this->files ??= new SafeFileRemover();
    }

    public function generate(string $title, string $content): string
    {
        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));

        if ($content === '') {
            throw new RuntimeException('Missing document content.');
        }

        $entries = [
            '[Content_Types].xml' => $this->contentTypesXml(),
            '_rels/.rels' => $this->rootRelationshipsXml(),
            'docProps/core.xml' => $this->corePropertiesXml($title !== '' ? $title : 'Generated DOCX'),
            'docProps/app.xml' => $this->appPropertiesXml(),
            'word/document.xml' => $this->documentXml($title, $content),
            'word/styles.xml' => $this->stylesXml(),
            'word/numbering.xml' => $this->numberingXml(),
            'word/_rels/document.xml.rels' => $this->documentRelationshipsXml(),
        ];

        return $this->zip($entries, 'docx_');
    }

    private function zip(array $entries, string $prefix): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('ZipArchive extension is required to generate DOCX files.');
        }

        $path = $this->files()->temporaryFile($prefix);
        if ($path === false) {
            throw new RuntimeException('Unable to prepare the DOCX archive.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
            throw new RuntimeException('Unable to open the DOCX archive for writing.');
        }

        $isOpen = true;
        try {
            foreach ($entries as $name => $contents) {
                $zip->addFromString($name, $contents);
            }

            $zip->close();
            $isOpen = false;
            $binary = file_get_contents($path);
            if ($binary === false) {
                throw new RuntimeException('Unable to finalize the generated DOCX file.');
            }

            return $binary;
        } finally {
            if ($isOpen) {
                @$zip->close();
            }
            $this->files()->removeFile($path, FileRemovalPurpose::TEMPORARY);
        }
    }

    private function contentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/numbering.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/>'
            . '</Types>';
    }

    private function rootRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function corePropertiesXml(string $title): string
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . $this->xml($title) . '</dc:title>'
            . '<dc:creator>Avatawork</dc:creator>'
            . '<cp:lastModifiedBy>Avatawork</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $timestamp . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $timestamp . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function appPropertiesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>Microsoft Word</Application>'
            . '</Properties>';
    }

    private function documentXml(string $title, string $content): string
    {
        $paragraphs = [];
        if ($title !== '') {
            $paragraphs[] = $this->paragraph($title, 'Title');
        }

        foreach ($this->blocks($content) as $block) {
            $paragraphs[] = match ($block['type']) {
                'heading' => $this->paragraph($block['text'], 'Heading' . $block['level']),
                'bullet' => $this->listParagraph($block['text'], 1),
                'number' => $this->listParagraph($block['text'], 2),
                default => $this->paragraph($block['text']),
            };
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>' . implode('', $paragraphs)
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>'
            . '</w:body></w:document>';
    }

    private function stylesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:rPr><w:sz w:val="22"/></w:rPr></w:style>
  <w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:after="280"/></w:pPr><w:rPr><w:b/><w:sz w:val="36"/></w:rPr></w:style>
  <w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:before="260" w:after="120"/></w:pPr><w:rPr><w:b/><w:sz w:val="30"/></w:rPr></w:style>
  <w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:before="220" w:after="100"/></w:pPr><w:rPr><w:b/><w:sz w:val="26"/></w:rPr></w:style>
  <w:style w:type="paragraph" w:styleId="Heading3"><w:name w:val="heading 3"/><w:basedOn w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:before="180" w:after="80"/></w:pPr><w:rPr><w:b/><w:sz w:val="24"/></w:rPr></w:style>
</w:styles>
XML;
    }

    private function numberingXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:abstractNum w:abstractNumId="0"><w:multiLevelType w:val="singleLevel"/><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="bullet"/><w:lvlText w:val="•"/><w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr></w:lvl></w:abstractNum>
  <w:abstractNum w:abstractNumId="1"><w:multiLevelType w:val="singleLevel"/><w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/><w:lvlText w:val="%1."/><w:pPr><w:ind w:left="720" w:hanging="360"/></w:pPr></w:lvl></w:abstractNum>
  <w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num>
  <w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num>
</w:numbering>
XML;
    }

    private function documentRelationshipsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/numbering" Target="numbering.xml"/>'
            . '</Relationships>';
    }

    private function paragraph(string $text, ?string $style = null): string
    {
        $styleXml = $style ? '<w:pStyle w:val="' . $this->xmlAttr($style) . '"/>' : '';
        return '<w:p><w:pPr>' . $styleXml . '<w:spacing w:after="120"/></w:pPr><w:r><w:t xml:space="preserve">' . $this->xml($this->clean($text)) . '</w:t></w:r></w:p>';
    }

    private function listParagraph(string $text, int $numId): string
    {
        return '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="' . $numId . '"/></w:numPr><w:spacing w:after="80"/></w:pPr><w:r><w:t xml:space="preserve">' . $this->xml($this->clean($text)) . '</w:t></w:r></w:p>';
    }

    private function blocks(string $content): array
    {
        $blocks = [];
        foreach (preg_split('/\n+/', $content) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^(#{1,3})\s+(.*)$/', $line, $m) === 1) {
                $blocks[] = ['type' => 'heading', 'level' => strlen($m[1]), 'text' => $m[2]];
            } elseif (preg_match('/^[-*]\s+(.*)$/', $line, $m) === 1) {
                $blocks[] = ['type' => 'bullet', 'text' => $m[1]];
            } elseif (preg_match('/^\d+[.)]\s+(.*)$/', $line, $m) === 1) {
                $blocks[] = ['type' => 'number', 'text' => $m[1]];
            } else {
                $blocks[] = ['type' => 'paragraph', 'text' => $line];
            }
        }
        return $blocks;
    }

    private function clean(string $text): string
    {
        $text = preg_replace('/\[(.*?)\]\((.*?)\)/', '$1 ($2)', $text) ?? $text;
        $text = preg_replace('/[`*_]{1,2}([^`]+)[`*_]{1,2}/', '$1', $text) ?? $text;
        return trim($text);
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function xmlAttr(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
