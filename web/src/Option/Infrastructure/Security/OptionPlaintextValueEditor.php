<?php

declare(strict_types=1);

namespace Option\Infrastructure\Security;

use JsonException;
use SensitiveParameter;

final class OptionPlaintextValueEditor
{
    public function merge(
        #[SensitiveParameter] ?string $current,
        #[SensitiveParameter] ?string $submitted,
    ): ?string {
        if (!$current) {
            return $submitted;
        }

        $currentArray = json_decode($current, true);
        if (!$currentArray || !is_array($currentArray)) {
            return $submitted;
        }

        $newArray = json_decode((string) $submitted, true);
        if (!$newArray || !is_array($newArray)) {
            return $submitted;
        }

        return $this->encodeJson(
            $this->replaceValue($currentArray, $newArray),
        );
    }

    public function deleteNested(
        #[SensitiveParameter] ?string $current,
        string $path,
    ): ?string {
        $decoded = json_decode((string) $current, true);
        if (!$decoded || !is_array($decoded)) {
            return $current;
        }

        return $this->encodeJson(
            $this->removeNestedPath($decoded, $path),
        );
    }

    /**
     * @param array<string|int,mixed> $current
     * @param array<string|int,mixed> $new
     * @return array<string|int,mixed>
     */
    private function replaceValue(array $current, array $new): array
    {
        foreach ($new as $key => $value) {
            if (
                is_array($value)
                && isset($current[$key])
                && is_array($current[$key])
                && !array_is_list($current[$key])
            ) {
                $current[$key] = $this->replaceValue(
                    $current[$key],
                    $value,
                );
                continue;
            }

            $current[$key] = $value;
        }

        return $current;
    }

    /** @param array<string|int,mixed> $value */
    private function encodeJson(array $value): string
    {
        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR
                    | JSON_INVALID_UTF8_SUBSTITUTE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new OptionStorageException(
                'The option value cannot be encoded.',
                previous: $exception,
            );
        }
    }

    /**
     * @param array<string|int,mixed> $values
     * @return array<string|int,mixed>
     */
    private function removeNestedPath(array $values, string $path): array
    {
        $keys = [];
        $currentPath = $path;

        while (preg_match('/^(.+?)\[(\d+)\](.*)$/', $currentPath, $matches)) {
            $keys[] = $matches[1];
            $keys[] = (int) $matches[2];
            $currentPath = $matches[3];
            if ($currentPath !== '' && $currentPath[0] === '.') {
                $currentPath = substr($currentPath, 1);
            }
        }

        if ($currentPath !== '') {
            $keys = array_merge($keys, explode('.', $currentPath));
        }

        $cursor = &$values;
        foreach ($keys as $index => $key) {
            if (!is_array($cursor) || !array_key_exists($key, $cursor)) {
                return $values;
            }
            if ($index === count($keys) - 1) {
                unset($cursor[$key]);
                break;
            }
            $cursor = &$cursor[$key];
        }

        return $values;
    }
}
