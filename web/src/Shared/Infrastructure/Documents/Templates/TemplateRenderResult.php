<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

class TemplateRenderResult
{
    public function __construct(
        private string $content,
        private string $filename,
    ) {
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getFilename(): string
    {
        return $this->filename;
    }
}
