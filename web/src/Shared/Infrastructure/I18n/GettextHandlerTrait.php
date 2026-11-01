<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n;

use Gettext\Scanner\ParsedFunction;
use Gettext\Translation;

/**
 * Maps a parsed call of one of the nine gettext functions onto a translation.
 *
 * Shared by the Twig and JavaScript scanners so both stay in step with
 * `Shared\Infrastructure\I18n\Twig\GetTextExtension`.
 */
trait GettextHandlerTrait
{
    /**
     * The nine functions `GetTextExtension` registers, each routed to the
     * handler below.
     *
     * @return array<string,string>
     */
    public static function gettextFunctions(): array
    {
        return array_fill_keys([
            '__',
            'noop__',
            'n__',
            'p__',
            'd__',
            'dp__',
            'dn__',
            'np__',
            'dnp__',
        ], 'handler');
    }

    protected function handler(ParsedFunction $function): ?Translation
    {
        $original = null;
        $plural = null;
        $domain = null;
        $context = null;

        match ($function->getName()) {
            '__', 'noop__' => list($original) = array_pad($function->getArguments(), 1, null),
            'n__' => list($original, $plural) = array_pad($function->getArguments(), 2, null),
            'p__' => list($context, $original) = array_pad($function->getArguments(), 2, null),
            'd__' => list($domain, $original) = array_pad($function->getArguments(), 2, null),
            'dp__' => list($domain, $context, $original) = array_pad($function->getArguments(), 3, null),
            'dn__' => list($domain, $original, $plural) = array_pad($function->getArguments(), 3, null),
            'np__' => list($context, $original, $plural) = array_pad($function->getArguments(), 3, null),
            'dnp__' => list($domain, $context, $original, $plural) = array_pad($function->getArguments(), 4, null),
            default => null,
        };

        // A call whose message is not a literal — `__(message)` in toast.js —
        // cannot be extracted; skip it rather than recording a bogus entry.
        return $original ? $this->addComments(
            $function,
            $this->saveTranslation($domain, $context, $original, $plural)
        ) : null;
    }
}
