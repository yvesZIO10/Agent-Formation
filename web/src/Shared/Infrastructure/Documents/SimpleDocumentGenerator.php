<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents;

use DOMDocument;
use JsonException;
use RuntimeException;

class SimpleDocumentGenerator
{
    /**
     * @return array{extension:string, content:string}
     */
    public function generate(
        string $format,
        string $title,
        string $content,
        ?array $sheets = null,
    ): array {
        $format = $this->normalizeFormat($format);

        return match ($format) {
            'html' => [
                'extension' => 'html',
                'content' => $this->generateHtml($title, $content),
            ],
            'markdown' => [
                'extension' => 'md',
                'content' => $this->generateMarkdown($title, $content),
            ],
            'csv' => [
                'extension' => 'csv',
                'content' => $this->generateCsv($content),
            ],
            'json' => [
                'extension' => 'json',
                'content' => $this->generateJson($content),
            ],
            'xml' => [
                'extension' => 'xml',
                'content' => $this->generateXml($content),
            ],
            'docx' => [
                'extension' => 'docx',
                'content' => (new DocxGenerator())->generate($title, $content),
            ],
            'xlsx' => [
                'extension' => 'xlsx',
                'content' => (new XlsxGenerator())->generate($title, $content, $sheets),
            ],
            default => throw new RuntimeException('Unsupported document format.'),
        };
    }

    public function normalizeFormat(string $format): string
    {
        $format = strtolower(trim($format));

        return match ($format) {
            'md' => 'markdown',
            default => $format,
        };
    }

    private function generateHtml(string $title, string $content): string
    {
        $content = $this->stripOuterCodeFence($content);
        $content = trim($this->normalizeLineEndings($content));

        if ($content === '') {
            throw new RuntimeException('Missing document content.');
        }

        if (
            str_contains(strtolower($content), '<!doctype html')
            || preg_match('/<html[\s>]/i', $content) === 1
        ) {
            return $content;
        }

        $body = $this->looksLikeHtml($content)
            ? $content
            : $this->renderPlainTextAsHtml($content);

        $escapedTitle = htmlspecialchars(
            $title !== '' ? $title : 'Generated document',
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$escapedTitle}</title>
    <style>
        body { font-family: Arial, sans-serif; line-height: 1.6; color: #111827; margin: 0; background: #ffffff; }
        article { max-width: 860px; margin: 0 auto; padding: 48px 24px 64px; }
        h1, h2, h3, h4, h5, h6 { color: #0f172a; line-height: 1.2; }
        table { width: 100%; border-collapse: collapse; margin: 24px 0; }
        th, td { border: 1px solid #d1d5db; padding: 10px 12px; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; }
        code, pre { font-family: Consolas, Monaco, monospace; }
        pre { background: #f8fafc; border: 1px solid #e5e7eb; padding: 16px; border-radius: 12px; overflow-x: auto; }
        blockquote { border-left: 4px solid #d1d5db; margin: 20px 0; padding-left: 16px; color: #4b5563; }
    </style>
</head>
<body>
    <article>
{$body}
    </article>
</body>
</html>
HTML;
    }

    private function generateMarkdown(string $title, string $content): string
    {
        $content = trim($this->normalizeLineEndings(
            $this->stripOuterCodeFence($content)
        ));

        if ($content === '') {
            throw new RuntimeException('Missing document content.');
        }

        if (
            $title !== ''
            && preg_match('/^\s*#/', $content) !== 1
            && preg_match('/^\s*---\s*$/m', $content) !== 1
        ) {
            $content = '# ' . $title . "\n\n" . $content;
        }

        return rtrim($content) . "\n";
    }

    private function generateCsv(string $content): string
    {
        $content = trim($this->normalizeLineEndings(
            $this->stripOuterCodeFence($content)
        ));

        if ($content === '') {
            throw new RuntimeException('Missing document content.');
        }

        $bom = "\xEF\xBB\xBF";
        $content = rtrim($content) . "\n";

        return str_starts_with($content, $bom)
            ? $content
            : $bom . $content;
    }

    private function generateJson(string $content): string
    {
        $content = trim($this->stripOuterCodeFence($content));

        if ($content === '') {
            throw new RuntimeException('Missing document content.');
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

            return (string) json_encode(
                $decoded,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ) . "\n";
        } catch (JsonException $th) {
            throw new RuntimeException(
                'Invalid JSON content. Return valid JSON only without markdown fences or explanations.',
                previous: $th
            );
        }
    }

    private function generateXml(string $content): string
    {
        $content = trim($this->stripOuterCodeFence($content));

        if ($content === '') {
            throw new RuntimeException('Missing document content.');
        }

        if (!str_starts_with($content, '<?xml')) {
            $content = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . $content;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument('1.0', 'UTF-8');
            $document->preserveWhiteSpace = false;
            $document->formatOutput = true;

            if (!$document->loadXML($content, LIBXML_NONET)) {
                throw new RuntimeException(
                    'Invalid XML content. Return valid XML only without markdown fences or explanations.'
                );
            }

            $result = $document->saveXML();

            if ($result === false) {
                throw new RuntimeException('Unable to generate the XML document.');
            }

            return $result;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function stripOuterCodeFence(string $content): string
    {
        $content = trim($content);

        if (
            preg_match('/\A```(?:[a-z0-9_+-]+)?\s*\R([\s\S]*?)\R```\s*\z/i', $content, $matches) === 1
        ) {
            return trim($matches[1]);
        }

        return $content;
    }

    private function normalizeLineEndings(string $content): string
    {
        return str_replace(["\r\n", "\r"], "\n", $content);
    }

    private function looksLikeHtml(string $content): bool
    {
        return preg_match('/<[a-z][a-z0-9-]*(?:\s|>)/i', $content) === 1;
    }

    private function renderPlainTextAsHtml(string $content): string
    {
        $blocks = preg_split('/\n{2,}/', trim($content)) ?: [];
        $paragraphs = [];

        foreach ($blocks as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }

            $paragraphs[] = '<p>'
                . nl2br(
                    htmlspecialchars(
                        $block,
                        ENT_QUOTES | ENT_SUBSTITUTE,
                        'UTF-8'
                    )
                )
                . '</p>';
        }

        return implode("\n\n", $paragraphs);
    }
}
