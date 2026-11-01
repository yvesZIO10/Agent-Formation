<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Twig;

use Gettext\Scanner\CodeScanner;
use Gettext\Scanner\FunctionsScannerInterface;
use Gettext\Translations;
use Shared\Infrastructure\I18n\GettextHandlerTrait;
use Twig\Environment;

class Scanner extends CodeScanner
{
    use GettextHandlerTrait;

    public function __construct(
        private Environment $twig,
        private string $baseDir = '',
        Translations ...$translations,
    ) {
        parent::__construct(...$translations);

        $this->setFunctions(self::gettextFunctions());
    }

    public function getFunctionsScanner(): FunctionsScannerInterface
    {
        return new FunctionsScanner($this->twig, $this->functions, $this->baseDir);
    }
}
