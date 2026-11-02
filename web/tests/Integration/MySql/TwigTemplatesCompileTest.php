<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Twig\Environment;
use Twig\Error\Error;

/** A template that names a removed function or a missing file breaks here, not at the first visit. */
final class TwigTemplatesCompileTest extends MySqlTestCase
{
    public function testEveryTemplateCompiles(): void
    {
        /** @var Environment $twig */
        $twig = $this->service(Environment::class);
        $root = dirname(__DIR__, 3) . '/resources/views';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        $errors = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'twig') {
                continue;
            }
            $name = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
            try {
                $twig->load($name);
            } catch (Error $error) {
                $errors[] = $name . ': ' . $error->getRawMessage();
            }
        }

        self::assertSame([], $errors);
    }
}
