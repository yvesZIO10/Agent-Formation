<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Js;

use Gettext\Scanner\FunctionsScannerInterface;
use Gettext\Scanner\ParsedFunction;

/**
 * Finds gettext calls in JavaScript source.
 *
 * Hand-written rather than delegating to a parser so extraction needs nothing
 * but PHP — an operator who edits a template should not have to install Node
 * to refresh their catalogs.
 *
 * The lexer only has to be good enough to know what is *not* code: strings,
 * template literals, comments and regular expressions. Everything else is
 * reduced to three token kinds, and a second pass looks for `name (` runs.
 * Arguments that are not string literals resolve to null, matching how the
 * Twig scanner treats non-constant expressions, so `__(message)` is skipped
 * instead of being recorded as the literal "message".
 */
class JsFunctionsScanner implements FunctionsScannerInterface
{
    private const T_STRING = 'string';
    private const T_NAME = 'name';
    private const T_PUNCTUATION = 'punctuation';
    private const T_OTHER = 'other';

    /**
     * @param array<string,string> $functions Function name => handler name
     */
    public function __construct(
        private array $functions = [],
        private ?string $baseDir = null,
    ) {}

    /**
     * @return ParsedFunction[]
     */
    public function scan(string $code, string $filename): array
    {
        $tokens = $this->tokenize($code);
        $functions = [];

        if ($this->baseDir && str_starts_with($filename, $this->baseDir)) {
            $filename = substr($filename, strlen($this->baseDir));
        }

        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (
                $token['type'] !== self::T_NAME
                || !isset($this->functions[$token['value']])
                || ($tokens[$i + 1]['value'] ?? null) !== '('
            ) {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;

            if ($previous) {
                // A property access such as `i18n.__('x')` is a different
                // function, and `function __(str)` is the helper's own
                // declaration rather than a call.
                $skip = ['.', '?.', 'function'];

                if (in_array($previous['value'], $skip, true)) {
                    continue;
                }
            }

            $arguments = $this->readArguments($tokens, $i + 2);

            if ($arguments === null) {
                continue;
            }

            $function = new ParsedFunction(
                $token['value'],
                $filename,
                $token['line']
            );

            foreach ($arguments as $argument) {
                $function->addArgument($argument);
            }

            $functions[] = $function;
        }

        return $functions;
    }

    /**
     * Read a call's arguments, starting just after the opening parenthesis.
     *
     * Nested calls are deliberately not consumed: the outer loop walks every
     * token, so `${__('Close')}` inside an argument is found on its own.
     *
     * @param array<int,array{type:string,value:string,line:int}> $tokens
     * @return array<int,string|null>|null Null when the call is unterminated
     */
    private function readArguments(array $tokens, int $start): ?array
    {
        $arguments = [];
        $current = [];
        $depth = 0;
        $count = count($tokens);

        for ($i = $start; $i < $count; $i++) {
            $token = $tokens[$i];
            $value = $token['value'];

            if ($token['type'] === self::T_PUNCTUATION) {
                if (in_array($value, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($value, [')', ']', '}'], true)) {
                    if ($value === ')' && $depth === 0) {
                        if ($current || $arguments) {
                            $arguments[] = $this->resolve($current);
                        }

                        return $arguments;
                    }

                    $depth--;
                } elseif ($value === ',' && $depth === 0) {
                    $arguments[] = $this->resolve($current);
                    $current = [];

                    continue;
                }
            }

            $current[] = $token;
        }

        return null;
    }

    /**
     * A run of tokens is a usable argument only when it is one string literal,
     * or several joined with `+`.
     *
     * @param array<int,array{type:string,value:string,line:int}> $tokens
     */
    private function resolve(array $tokens): ?string
    {
        if (!$tokens) {
            return null;
        }

        $value = '';

        foreach ($tokens as $index => $token) {
            $expected = $index % 2 === 0 ? self::T_STRING : self::T_PUNCTUATION;

            if ($token['type'] !== $expected) {
                return null;
            }

            if ($expected === self::T_PUNCTUATION && $token['value'] !== '+') {
                return null;
            }

            if ($expected === self::T_STRING) {
                $value .= $token['value'];
            }
        }

        // A trailing `+` means the expression continues into something that is
        // not a literal.
        return count($tokens) % 2 === 1 ? $value : null;
    }

    /**
     * @return array<int,array{type:string,value:string,line:int}>
     */
    private function tokenize(string $code, int $line = 1): array
    {
        $tokens = [];
        $length = strlen($code);
        $i = 0;

        while ($i < $length) {
            $char = $code[$i];

            if ($char === "\n") {
                $line++;
                $i++;
                continue;
            }

            if ($char === ' ' || $char === "\t" || $char === "\r") {
                $i++;
                continue;
            }

            $next = $code[$i + 1] ?? '';

            if ($char === '/' && $next === '/') {
                while ($i < $length && $code[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            if ($char === '/' && $next === '*') {
                $end = strpos($code, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $line += substr_count($code, "\n", $i, $end - $i);
                $i = $end;
                continue;
            }

            if ($char === '/' && $this->regexAllowed($tokens)) {
                $this->skipRegex($code, $i, $line);
                $tokens[] = $this->token(self::T_OTHER, '/', $line);
                continue;
            }

            if ($char === "'" || $char === '"') {
                $startLine = $line;
                $value = $this->readString($code, $i, $line, $char);
                $tokens[] = $this->token(self::T_STRING, $value, $startLine);
                continue;
            }

            if ($char === '`') {
                $startLine = $line;
                $tokens = array_merge(
                    $tokens,
                    $this->readTemplate($code, $i, $line, $startLine)
                );
                continue;
            }

            if (preg_match('/[A-Za-z_$]/', $char)) {
                $start = $i;

                while (
                    $i < $length
                    && preg_match('/[A-Za-z0-9_$]/', $code[$i])
                ) {
                    $i++;
                }

                $tokens[] = $this->token(
                    self::T_NAME,
                    substr($code, $start, $i - $start),
                    $line
                );
                continue;
            }

            // `?.` has to stay one token so optional property access is not
            // mistaken for a bare call.
            if ($char === '?' && $next === '.') {
                $tokens[] = $this->token(self::T_PUNCTUATION, '?.', $line);
                $i += 2;
                continue;
            }

            if (str_contains('()[]{},.+', $char)) {
                $tokens[] = $this->token(self::T_PUNCTUATION, $char, $line);
                $i++;
                continue;
            }

            $tokens[] = $this->token(self::T_OTHER, $char, $line);
            $i++;
        }

        return $tokens;
    }

    /**
     * A slash opens a regular expression unless the previous token could end
     * an expression, in which case it is division.
     *
     * @param array<int,array{type:string,value:string,line:int}> $tokens
     */
    private function regexAllowed(array $tokens): bool
    {
        $previous = end($tokens);

        if ($previous === false) {
            return true;
        }

        if ($previous['type'] === self::T_STRING) {
            return false;
        }

        if ($previous['type'] === self::T_NAME) {
            // Keywords are followed by expressions; identifiers are not.
            return in_array($previous['value'], [
                'return', 'typeof', 'instanceof', 'in', 'of', 'new',
                'delete', 'void', 'case', 'do', 'else', 'yield', 'await',
            ], true);
        }

        return !in_array($previous['value'], [')', ']', '}'], true);
    }

    private function skipRegex(string $code, int &$i, int &$line): void
    {
        $length = strlen($code);
        $i++; // opening slash
        $inClass = false;

        while ($i < $length) {
            $char = $code[$i];

            if ($char === '\\') {
                $i += 2;
                continue;
            }

            if ($char === "\n") {
                // An unterminated regex means the heuristic was wrong; stop
                // rather than swallowing the rest of the file.
                return;
            }

            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif ($char === '/' && !$inClass) {
                $i++;

                while ($i < $length && preg_match('/[a-z]/', $code[$i])) {
                    $i++;
                }

                return;
            }

            $i++;
        }
    }

    private function readString(
        string $code,
        int &$i,
        int &$line,
        string $quote
    ): string {
        $length = strlen($code);
        $i++; // opening quote
        $raw = '';

        while ($i < $length) {
            $char = $code[$i];

            if ($char === '\\') {
                $raw .= $char . ($code[$i + 1] ?? '');

                if (($code[$i + 1] ?? '') === "\n") {
                    $line++;
                }

                $i += 2;
                continue;
            }

            if ($char === $quote) {
                $i++;
                break;
            }

            if ($char === "\n") {
                $line++;
            }

            $raw .= $char;
            $i++;
        }

        return $this->decode($raw);
    }

    /**
     * Read a template literal.
     *
     * Without substitutions it is an ordinary string. With them it cannot be a
     * message itself, but the substitutions are code and may hold calls of
     * their own, so they are tokenized and spliced into the stream.
     *
     * @return array<int,array{type:string,value:string,line:int}>
     */
    private function readTemplate(
        string $code,
        int &$i,
        int &$line,
        int $startLine
    ): array {
        $length = strlen($code);
        $i++; // opening backtick
        $raw = '';
        $embedded = [];

        while ($i < $length) {
            $char = $code[$i];

            if ($char === '\\') {
                $raw .= $char . ($code[$i + 1] ?? '');
                $i += 2;
                continue;
            }

            if ($char === '`') {
                $i++;
                break;
            }

            if ($char === '$' && ($code[$i + 1] ?? '') === '{') {
                $i += 2;
                $expressionLine = $line;
                $expression = $this->readBalanced($code, $i, $line);
                $embedded[] = $this->tokenize($expression, $expressionLine);
                continue;
            }

            if ($char === "\n") {
                $line++;
            }

            $raw .= $char;
            $i++;
        }

        if (!$embedded) {
            return [$this->token(self::T_STRING, $this->decode($raw), $startLine)];
        }

        return array_merge(
            [$this->token(self::T_OTHER, '`', $startLine)],
            ...$embedded
        );
    }

    /**
     * Read up to the `}` that closes a template substitution, respecting
     * nested braces, strings and templates.
     */
    private function readBalanced(string $code, int &$i, int &$line): string
    {
        $length = strlen($code);
        $start = $i;
        $depth = 0;

        while ($i < $length) {
            $char = $code[$i];

            if ($char === "'" || $char === '"') {
                $this->readString($code, $i, $line, $char);
                continue;
            }

            if ($char === '`') {
                $this->readTemplate($code, $i, $line, $line);
                continue;
            }

            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                if ($depth === 0) {
                    $expression = substr($code, $start, $i - $start);
                    $i++;

                    return $expression;
                }

                $depth--;
            } elseif ($char === "\n") {
                $line++;
            }

            $i++;
        }

        return substr($code, $start);
    }

    private function decode(string $raw): string
    {
        return preg_replace_callback(
            '/\\\\(u\{([0-9a-fA-F]+)\}|u([0-9a-fA-F]{4})|x([0-9a-fA-F]{2})|\n|.)/',
            function (array $m): string {
                if (isset($m[2]) && $m[2] !== '') {
                    return mb_chr((int) hexdec($m[2]), 'UTF-8');
                }

                if (isset($m[3]) && $m[3] !== '') {
                    return mb_chr((int) hexdec($m[3]), 'UTF-8');
                }

                if (isset($m[4]) && $m[4] !== '') {
                    return mb_chr((int) hexdec($m[4]), 'UTF-8');
                }

                return match ($m[1]) {
                    'n' => "\n",
                    't' => "\t",
                    'r' => "\r",
                    'b' => "\x08",
                    'f' => "\x0C",
                    'v' => "\x0B",
                    '0' => "\0",
                    "\n" => '', // line continuation
                    default => $m[1],
                };
            },
            $raw
        ) ?? $raw;
    }

    /**
     * @return array{type:string,value:string,line:int}
     */
    private function token(string $type, string $value, int $line): array
    {
        return ['type' => $type, 'value' => $value, 'line' => $line];
    }
}
