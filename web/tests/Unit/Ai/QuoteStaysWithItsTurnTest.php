<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;

/**
 * A quoted passage must travel inside the message it was written alongside.
 *
 * Three providers emitted it as its own `role: system` entry instead. In the
 * Custom (OpenRouter) service that was fatal: every system entry is hoisted and
 * concatenated into one preamble, so the passage the user had just selected
 * ended up above two thousand words of tool instructions, detached from the
 * question about it — and every earlier quote piled up in the same block.
 *
 * The observable symptom was a side discussion answering « je ne vois pas le
 * texte dans votre message » to a message that carried a quote. It was right:
 * by the time it read the turn, the passage was nowhere near it.
 *
 * Anthropic's builder already appended the quote to the message text. These pin
 * the other three to that behaviour, and pin the newline that was written as a
 * literal `\n` inside single quotes.
 */
class QuoteStaysWithItsTurnTest extends TestCase
{
    private const SERVICES = [
        'Custom' => 'src/Ai/Infrastructure/Services/Custom/MessageService.php',
        'Cohere' => 'src/Ai/Infrastructure/Services/Cohere/MessageService.php',
        'Ollama' => 'src/Ai/Infrastructure/Services/Ollama/MessageService.php',
        'Anthropic' => 'src/Ai/Infrastructure/Services/Anthropic/MessageHistoryBuilder.php',
        'OpenAi' => 'src/Ai/Infrastructure/Services/OpenAi/MessageHistoryBuilder.php',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function serviceProvider(): array
    {
        $cases = [];

        foreach (self::SERVICES as $name => $path) {
            $cases[$name] = [$path];
        }

        return $cases;
    }

    /**
     * @dataProvider serviceProvider
     */
    public function testTheQuoteIsNeverSentAsItsOwnSystemMessage(string $path): void
    {
        $source = $this->read($path);

        foreach (['generateQuoteMessage', 'quoteMessage('] as $helper) {
            $this->assertStringNotContainsString(
                $helper,
                $source,
                $path . ' still emits the quote as a separate message. Append it'
                    . ' to the text of the turn it belongs to instead.'
            );
        }
    }

    /**
     * @dataProvider serviceProvider
     */
    public function testTheSeparatorIsARealNewline(string $path): void
    {
        $source = $this->read($path);

        $this->assertStringNotContainsString(
            "'The user is referring to this in particular:\\n'",
            $source,
            $path . ' builds the separator in single quotes, so the model'
                . ' receives a literal backslash-n.'
        );

        $this->assertStringContainsString(
            'The user is referring to this in particular',
            $source,
            $path . ' no longer passes the quoted passage at all.'
        );
    }

    public function testEveryProviderThatAcceptsAQuoteWasChecked(): void
    {
        // A provider added later must be added here too, otherwise this suite
        // would keep passing while the new one repeats the defect.
        $found = glob(
            $this->path('src/Ai/Infrastructure/Services/*/Message*.php')
        ) ?: [];

        $quoting = array_filter(
            $found,
            fn(string $file): bool => str_contains(
                (string) file_get_contents($file),
                'getQuote()'
            )
        );

        $this->assertCount(
            count(self::SERVICES),
            $quoting,
            'A message builder handles quotes but is not covered here: '
                . implode(', ', array_map('basename', $quoting))
        );
    }

    private function read(string $relative): string
    {
        $path = $this->path($relative);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function path(string $relative): string
    {
        return __DIR__ . '/../../../' . $relative;
    }
}
