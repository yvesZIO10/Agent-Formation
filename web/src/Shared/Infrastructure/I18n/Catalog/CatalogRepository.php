<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Catalog;

use Gettext\Generator\PoGenerator;
use Gettext\Loader\PoLoader;
use Gettext\Merge;
use Gettext\Translations;
use RuntimeException;
use Shared\Infrastructure\I18n\Target\Target;

/**
 * Reads and writes the `.po` catalogs a target owns.
 */
class CatalogRepository
{
    private PoLoader $loader;
    private PoGenerator $generator;

    public function __construct()
    {
        $this->loader = new PoLoader();
        $this->generator = new PoGenerator();
    }

    public function load(Target $target, string $language): ?Translations
    {
        $path = $target->catalogPath($language);

        if (!is_file($path)) {
            return null;
        }

        $translations = $this->loader->loadFile($path);
        $translations->setDomain($target->domain);

        return $translations;
    }

    /**
     * Write a catalog, replacing the file only once it is fully written.
     *
     * The translate command saves after every batch; a half-written catalog
     * left behind by an interrupted run would be worse than no progress.
     */
    public function save(
        Target $target,
        string $language,
        Translations $translations
    ): void {
        $path = $target->catalogPath($language);
        $dir = dirname($path);

        if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new RuntimeException(
                sprintf('Could not create catalog directory "%s".', $dir)
            );
        }

        $translations->getHeaders()->set('X-Domain', $target->domain);

        $rules = PluralRules::forCatalog($translations, $language);
        $translations->getHeaders()->set('Plural-Forms', $rules->header());

        if (!$translations->getHeaders()->get('Language')) {
            $translations->getHeaders()->set('Language', $language);
        }

        $temp = $path . '.' . getmypid() . '.tmp';

        if (!$this->generator->generateFile($translations, $temp)) {
            throw new RuntimeException(
                sprintf('Could not write catalog "%s".', $temp)
            );
        }

        if (!rename($temp, $path)) {
            // Written beside the catalog for an atomic rename; the name is built here, never from input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            @unlink($temp);

            throw new RuntimeException(
                sprintf('Could not replace catalog "%s".', $path)
            );
        }
    }

    /**
     * Fold a fresh scan into an existing catalog.
     *
     * `Merge::SCAN_AND_LOAD` carries the existing translations over onto the
     * entries the scan found, and drops the rest — a string deleted from the
     * code leaves the catalog, so nothing pays to translate it later. Pass
     * $prune = false to keep those entries instead.
     *
     * @return array{added:int,removed:int,total:int,result:Translations}
     */
    public function merge(
        Translations $scanned,
        ?Translations $existing,
        bool $prune = true
    ): array {
        if (!$existing) {
            return [
                'added' => count($scanned->getTranslations()),
                'removed' => 0,
                'total' => count($scanned->getTranslations()),
                'result' => $scanned,
            ];
        }

        $strategy = $prune
            ? Merge::SCAN_AND_LOAD
            : Merge::SCAN_AND_LOAD & ~Merge::TRANSLATIONS_OURS;

        $before = $existing->getTranslations();
        $found = $scanned->getTranslations();
        $merged = $scanned->mergeWith($existing, $strategy);

        return [
            'added' => count(array_diff_key($found, $before)),
            'removed' => $prune ? count(array_diff_key($before, $found)) : 0,
            'total' => count($merged->getTranslations()),
            'result' => $merged,
        ];
    }

    public function parse(string $contents): Translations
    {
        return $this->loader->loadString($contents);
    }

    public function render(Translations $translations): string
    {
        return $this->generator->generateString($translations);
    }

    /**
     * Carry one catalog's translations onto another.
     *
     * Used when updating: the release's catalog is the base, so its newly
     * translated strings survive, and the installation's own translations are
     * laid over the top, so an operator's edits are not undone. A string the
     * installation left empty keeps whatever the release provided, and one the
     * release no longer has is dropped with it.
     *
     * @return int How many translations were carried over
     */
    public function overlay(Translations $base, Translations $operator): int
    {
        $carried = 0;

        foreach ($operator->getTranslations() as $translation) {
            $existing = $translation->getTranslation();

            if ($existing === null || $existing === '') {
                continue;
            }

            $target = $base->find(
                $translation->getContext(),
                $translation->getOriginal()
            );

            if (!$target) {
                continue;
            }

            $target->translate($existing);
            $plurals = $translation->getPluralTranslations();

            if ($plurals) {
                $target->translatePlural(...array_map('strval', $plurals));
            }

            $carried++;
        }

        return $carried;
    }

    /**
     * How many entries still need a translation.
     */
    public function untranslatedCount(Translations $translations, int $nplurals): int
    {
        $count = 0;

        foreach ($translations->getTranslations() as $translation) {
            if ($this->needsTranslation($translation, $nplurals)) {
                $count++;
            }
        }

        return $count;
    }

    public function needsTranslation(object $translation, int $nplurals): bool
    {
        if ($translation->getOriginal() === '') {
            return false;
        }

        if (!$translation->getTranslation()) {
            return true;
        }

        if ($translation->getPlural() === null) {
            return false;
        }

        $forms = $translation->getPluralTranslations($nplurals - 1);

        foreach ($forms as $form) {
            if ($form === null || $form === '') {
                return true;
            }
        }

        return false;
    }
}
