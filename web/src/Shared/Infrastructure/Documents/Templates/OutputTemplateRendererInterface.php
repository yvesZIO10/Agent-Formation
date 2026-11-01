<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

interface OutputTemplateRendererInterface
{
    /**
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    public function render(
        string $templateContents,
        string $downloadName,
        array $scalars,
        array $collections = [],
        string $locale = OutputTemplateFilters::DEFAULT_LOCALE,
    ): TemplateRenderResult;
}
