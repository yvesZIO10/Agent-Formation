<?php

declare(strict_types=1);

namespace Shared\Domain;

/**
 * The suppliers of the platform are never named to its customers (the founder, 07/12): a message that names one
 * (a key missing, a refusal, a timeout) reaches a company as a plain « service unavailable ». The back office, the
 * founder's own, keeps the real message.
 */
final class ProviderNames
{
    /**
     * Google is a supplier, but Google Drive, Agenda, Sheets… are the company's own apps it connected.
     * The last line: the addresses of the suppliers, which a network failure quotes.
     */
    private const PATTERN = '/\b(?:OpenAI|OpenRouter|Anthropic|Claude|ElevenLabs|Gemini|GPT(?:-Live)?|Whisper|Composio|Piper|Seedance|Veo|Lyria|Seedream|Qwen|FLUX|Nano Banana|Google(?! (?:Drive|Agenda|Calendar|Sheets|Docs|Meet|Workspace|Slides|Forms|Chat))'
        . '|(?:openai|openrouter|anthropic|elevenlabs|composio)\.(?:com|ai|io|dev)|(?:generativelanguage|texttospeech)\.googleapis)\b/u';

    public const NEUTRAL = 'Ce service est momentanément indisponible. Réessayez dans un instant ; si cela continue, prévenez le support de DemoBox.';

    public static function named(string $message): bool
    {
        return preg_match(self::PATTERN, $message) === 1;
    }

    public static function hide(string $message): string
    {
        return self::named($message) ? self::NEUTRAL : $message;
    }
}
