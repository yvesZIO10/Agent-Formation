<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use File\Infrastructure\FileService;
use InvalidArgumentException;
use Preset\Domain\Entities\PresetOutputTemplateEntity;

class OutputTemplateRenderService
{
    public function __construct(
        private FileService $files,
        private DocxOutputTemplateRenderer $docx,
        private XlsxOutputTemplateRenderer $xlsx,
        private HtmlOutputTemplateRenderer $html,
        private PptxOutputTemplateRenderer $pptx,
    ) {
    }

    /**
     * @param array{scalars: array<string,string>, collections: array<string,array<int,array<string,string>>>} $data
     */
    public function render(
        PresetOutputTemplateEntity $template,
        array $data,
        string $documentTitle,
        string $locale = OutputTemplateFilters::DEFAULT_LOCALE,
    ): TemplateRenderResult {
        $renderer = match ($template->getFormat()) {
            'docx' => $this->docx,
            'xlsx' => $this->xlsx,
            'html' => $this->html,
            'pptx' => $this->pptx,
            default => throw new InvalidArgumentException('Unsupported output template format.'),
        };

        $downloadName = $this->sanitizeFilename($documentTitle !== '' ? $documentTitle : $template->getTitle());

        return $renderer->render(
            $this->files->getFileContents($template->getFile()),
            $downloadName,
            $data['scalars'] ?? [],
            $data['collections'] ?? [],
            $locale,
        );
    }

    private function sanitizeFilename(string $name): string
    {
        $name = trim($name);
        $name = preg_replace('/[^\pL\pN._-]+/u', '-', $name) ?? $name;
        $name = preg_replace('/-+/', '-', $name) ?? $name;
        $name = trim($name, '-._');

        return $name !== '' ? $name : 'export';
    }
}
