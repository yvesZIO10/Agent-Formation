<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Translation;

use Gettext\Translation;
use Gettext\Translations;
use Shared\Infrastructure\I18n\Catalog\CatalogRepository;
use Shared\Infrastructure\I18n\Catalog\PluralRules;
use Shared\Infrastructure\I18n\Target\Target;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Fills in one catalog's missing translations.
 *
 * Batches go out several at a time and the catalog is written after every
 * group, so stopping the command loses at most one group of work and
 * re-running picks up exactly where it left off.
 */
class CatalogTranslator
{
    public function __construct(
        private CatalogRepository $catalogs,
        private PlaceholderGuard $guard,
    ) {}

    /**
     * @param array{batchSize:int,concurrency:int,force:bool} $options
     * @param callable|null $onProgress Receives (int $done, int $total)
     * @param callable|null $onFailure Receives (string $original, string $why)
     * @param callable|null $onTranslated Receives (string $original, string $result)
     * @return array{translated:int,failed:int,pending:int}
     */
    public function translate(
        OpenAiTranslator $api,
        Target $target,
        string $language,
        Translations $catalog,
        array $options,
        ?callable $onProgress = null,
        ?callable $onFailure = null,
        ?callable $onTranslated = null,
    ): array {
        $rules = PluralRules::forCatalog($catalog, $language);
        $pending = $this->pending($catalog, $rules, $options['force']);
        $total = count($pending);

        if (!$total) {
            return ['translated' => 0, 'failed' => 0, 'pending' => 0];
        }

        $label = $this->languageLabel($language);
        $batches = array_chunk($pending, max(1, $options['batchSize']), true);
        $groups = array_chunk($batches, max(1, $options['concurrency']));

        $translated = 0;
        $failed = 0;
        $done = 0;

        foreach ($groups as $group) {
            $inflight = [];

            foreach ($group as $index => $batch) {
                $inflight[$index] = [
                    'batch' => $batch,
                    'response' => $api->send(
                        $this->requests($batch, $rules),
                        $label
                    ),
                ];
            }

            foreach ($inflight as $entry) {
                $result = $this->apply(
                    $api,
                    $entry['batch'],
                    $entry['response'],
                    $rules,
                    $label,
                    $onFailure,
                    $onTranslated
                );

                $translated += $result['translated'];
                $failed += $result['failed'];
                $done += count($entry['batch']);

                if ($onProgress) {
                    $onProgress($done, $total);
                }
            }

            // Persist the group before starting the next one.
            $this->catalogs->save($target, $language, $catalog);
        }

        return [
            'translated' => $translated,
            'failed' => $failed,
            'pending' => $total - $translated,
        ];
    }

    /**
     * @param Translation[] $batch
     * @return array{translated:int,failed:int}
     */
    private function apply(
        OpenAiTranslator $api,
        array $batch,
        ResponseInterface $response,
        PluralRules $rules,
        string $label,
        ?callable $onFailure,
        ?callable $onTranslated,
    ): array {
        try {
            $answers = $api->read($response);
        } catch (TranslationException $e) {
            foreach ($batch as $translation) {
                if ($onFailure) {
                    $onFailure($translation->getOriginal(), $e->getMessage());
                }
            }

            return ['translated' => 0, 'failed' => count($batch)];
        }

        $translated = 0;
        $problems = [];

        foreach ($batch as $id => $translation) {
            $answer = $answers[(string) $id] ?? null;

            if ($answer === null) {
                $problems[(string) $id] = 'No translation was returned.';
                continue;
            }

            $issue = $this->check($translation, $answer, $rules);

            if ($issue) {
                $problems[(string) $id] = $issue;
                continue;
            }

            $this->store($translation, $answer, $rules);
            $translated++;

            if ($onTranslated) {
                $onTranslated(
                    $translation->getOriginal(),
                    is_array($answer) ? ($answer[0] ?? '') : $answer
                );
            }
        }

        if (!$problems) {
            return ['translated' => $translated, 'failed' => 0];
        }

        // One corrective round: tell the model exactly what it broke. This is
        // where most placeholder damage gets repaired.
        $retryBatch = array_intersect_key($batch, $problems);

        try {
            $answers = $api->read($api->retry(
                $this->requests($retryBatch, $rules),
                $label,
                $problems
            ));
        } catch (TranslationException $e) {
            foreach ($retryBatch as $translation) {
                if ($onFailure) {
                    $onFailure($translation->getOriginal(), $e->getMessage());
                }
            }

            return ['translated' => $translated, 'failed' => count($retryBatch)];
        }

        $failed = 0;

        foreach ($retryBatch as $id => $translation) {
            $answer = $answers[(string) $id] ?? null;
            $issue = $answer === null
                ? 'No translation was returned.'
                : $this->check($translation, $answer, $rules);

            if ($issue) {
                $failed++;

                if ($onFailure) {
                    $onFailure($translation->getOriginal(), $issue);
                }

                continue;
            }

            $this->store($translation, $answer, $rules);
            $translated++;

            if ($onTranslated) {
                $onTranslated(
                    $translation->getOriginal(),
                    is_array($answer) ? ($answer[0] ?? '') : $answer
                );
            }
        }

        return ['translated' => $translated, 'failed' => $failed];
    }

    /**
     * @param string|string[] $answer
     * @return string|null The problem, or null when the answer is usable
     */
    private function check(
        Translation $translation,
        string|array $answer,
        PluralRules $rules
    ): ?string {
        $plural = $translation->getPlural();

        if ($plural === null) {
            if (!is_string($answer) || trim($answer) === '') {
                return 'Expected a single string.';
            }

            return $this->placeholderIssue($translation->getOriginal(), $answer);
        }

        if (!is_array($answer)) {
            return sprintf(
                'Expected %d plural forms, got a single string.',
                $rules->count
            );
        }

        if (count($answer) !== $rules->count) {
            return sprintf(
                'Expected %d plural forms, got %d.',
                $rules->count,
                count($answer)
            );
        }

        foreach ($answer as $index => $form) {
            if (trim((string) $form) === '') {
                return sprintf('Plural form %d was empty.', $index);
            }

            // Form 0 follows the singular, the rest follow the plural.
            $source = $index === 0 ? $translation->getOriginal() : $plural;
            $issue = $this->placeholderIssue($source, $form);

            if ($issue) {
                return $issue;
            }
        }

        return null;
    }

    private function placeholderIssue(string $original, string $answer): ?string
    {
        $diff = $this->guard->diff($original, $answer);

        if (!$diff['missing'] && !$diff['unexpected']) {
            return null;
        }

        $parts = [];

        if ($diff['missing']) {
            $parts[] = 'dropped ' . implode(', ', $diff['missing']);
        }

        if ($diff['unexpected']) {
            $parts[] = 'invented ' . implode(', ', $diff['unexpected']);
        }

        return 'Placeholders changed: ' . implode('; ', $parts) . '.';
    }

    /**
     * @param string|string[] $answer
     */
    private function store(
        Translation $translation,
        string|array $answer,
        PluralRules $rules
    ): void {
        if (is_string($answer)) {
            $translation->translate($answer);

            return;
        }

        // msgstr[0] is the plain translation; the rest are the plural forms.
        $translation->translate((string) array_shift($answer));

        if ($answer) {
            $translation->translatePlural(...array_map('strval', $answer));
        }
    }

    /**
     * @param Translation[] $batch
     * @return TranslationRequest[]
     */
    private function requests(array $batch, PluralRules $rules): array
    {
        $requests = [];

        foreach ($batch as $id => $translation) {
            $requests[] = new TranslationRequest(
                (string) $id,
                $translation->getOriginal(),
                $translation->getPlural(),
                $translation->getContext(),
                $translation->getPlural() === null ? [] : $rules->describeForms()
            );
        }

        return $requests;
    }

    /**
     * Entries still needing work, keyed by a short id the model can echo back.
     *
     * @return array<string,Translation>
     */
    private function pending(
        Translations $catalog,
        PluralRules $rules,
        bool $force
    ): array {
        $pending = [];
        $index = 0;

        foreach ($catalog->getTranslations() as $translation) {
            if ($translation->getOriginal() === '') {
                continue;
            }

            if (!$force && !$this->catalogs->needsTranslation($translation, $rules->count)) {
                continue;
            }

            // The gettext id embeds the context and can be long; a counter
            // keeps the request payload small and the ids unambiguous.
            $pending['t' . ++$index] = $translation;
        }

        return $pending;
    }

    private function languageLabel(string $language): string
    {
        $name = class_exists(\Locale::class)
            ? \Locale::getDisplayName(str_replace('-', '_', $language), 'en')
            : null;

        return $name ? sprintf('%s (%s)', $name, $language) : $language;
    }
}
