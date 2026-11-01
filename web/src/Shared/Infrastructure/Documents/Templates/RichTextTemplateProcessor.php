<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Html;
use PhpOffice\PhpWord\Shared\XMLWriter;
use PhpOffice\PhpWord\TemplateProcessor;
use Throwable;

/**
 * A template processor that can put formatted text where a macro sits.
 *
 * PhpWord replaces a macro with a string, so the prose a model writes arrived
 * in Word as one flat paragraph: headings, bold and lists all came out as the
 * characters that spell them. Its own `setComplexBlock()` does better but
 * takes a single element, and a page of prose is many.
 *
 * The pieces are all PhpWord's: parse the HTML into elements, write each one
 * with the writer PhpWord would have used, and replace the paragraph holding
 * the macro with the lot. Only `replaceXmlBlock()` needed opening up, which is
 * why this is a subclass rather than a helper.
 */
class RichTextTemplateProcessor extends TemplateProcessor
{
    /**
     * Replaces the paragraph holding $search with formatted HTML.
     *
     * Returns false when the HTML cannot be parsed, so the caller can fall
     * back to writing it as plain text: a document that reads poorly still
     * beats an export that fails.
     */
    public function setRichValue(string $search, string $html): bool
    {
        $html = trim($html);

        if ($html === '') {
            $this->setValue($search, '');

            return true;
        }

        try {
            $xml = $this->toWordXml($html);
        } catch (Throwable) {
            return false;
        }

        // PhpWord's HTML reader is lenient: handed something it does not
        // recognise it drops it quietly rather than complaining, which would
        // silently shorten the document. Formatting is worth losing, words are
        // not, so the text is counted on both sides before this is accepted.
        if ($xml === '' || mb_strlen($this->plainText($xml)) < mb_strlen($this->plainText($html))) {
            return false;
        }

        $this->replaceXmlBlock(static::ensureMacroCompleted($search), $xml, 'w:p');

        return true;
    }

    /**
     * @throws Throwable when PhpWord cannot make sense of the markup
     */
    private function toWordXml(string $html): string
    {
        $word = new PhpWord();
        $section = $word->addSection();

        // addHtml is strict about what it accepts; a fragment is wrapped so
        // that loose text nodes still land in a paragraph.
        Html::addHtml($section, '<div>' . $html . '</div>', false, false);

        $xml = '';
        foreach ($section->getElements() as $element) {
            $xml .= $this->elementXml($element);
        }

        return $xml;
    }

    /**
     * The words a piece of markup carries, whatever the markup is.
     *
     * Only what really looks like a tag is removed. `strip_tags()` reads a
     * stray `<` as the start of one and swallows everything up to the next
     * `>`, which would make malformed input measure as short as the empty
     * result it produces — and hide exactly the loss this guards against.
     */
    private function plainText(string $markup): string
    {
        $text = (string) preg_replace('#</?[a-zA-Z][^>]*>#', '', $markup);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', '', $text));
    }

    private function elementXml(AbstractElement $element): string
    {
        $name = substr(
            $element::class,
            (int) strrpos($element::class, '\\') + 1
        );
        $writerClass = 'PhpOffice\\PhpWord\\Writer\\Word2007\\Element\\' . $name;

        if (!class_exists($writerClass)) {
            return '';
        }

        $xmlWriter = new XMLWriter();
        (new $writerClass($xmlWriter, $element, false))->write();

        return $xmlWriter->getData();
    }
}
