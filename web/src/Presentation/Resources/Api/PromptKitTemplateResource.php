<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Entities\PresetOutputTemplateEntity;
use Preset\Domain\Placeholder\ParserService;

class PromptKitTemplateResource implements JsonSerializable
{
    use Traits\TwigResource;

    /**
     * @param array<string> $extend
     */
    public function __construct(
        private PresetEntity $preset,
        private array $extend = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $preset = $this->preset;

        $output = [
            'object' => 'promptkit_template',
            'id' => $preset->getId(),
            'type' => $preset->getType(),
            'status' => $preset->getStatus(),
            'scope' => $preset->getScope(),
            'title' => $preset->getTitle(),
            'description' => $preset->getDescription(),
            'image' => $this->normalizeIcon($preset->getImage()->value),
            'color' => $preset->getColor(),
            'created_at' => new DateTimeResource($preset->getCreatedAt()),
            'updated_at' => new DateTimeResource($preset->getUpdatedAt()),
            'category' => $preset->getCategory()
                ? new CategoryResource($preset->getCategory())
                : null,
            'workspace' => $preset->getWorkspace()
                ? ['id' => $preset->getWorkspace()->getId(), 'name' => $preset->getWorkspace()->getName()]
                : null,
            'user' => $preset->getUser()
                ? new UserResource($preset->getUser())
                : null,
            'settings' => $preset->getSettings()->data ?? [],
            'default_model' => $preset->getModel(),
            'is_locked' => $preset->isLocked(),
            'has_dataset' => $preset->hasDataset(),
        ];

        if (in_array('template', $this->extend, true) || !$preset->isLocked()) {
            $output['template'] = $preset->getTemplate();
        }

        $output['input_fields'] = $this->extractInputFields(
            (string) $preset->getTemplate()->value
        );

        if (in_array('dataset', $this->extend, true)) {
            $dataset = [];

            foreach ($preset->getDataset() as $unit) {
                $dataset[] = match (true) {
                    $unit instanceof \Dataset\Domain\Entities\FileUnitEntity => new FileUnitResource($unit),
                    $unit instanceof \Dataset\Domain\Entities\LinkUnitEntity => new LinkUnitResource($unit),
                    default => null,
                };
            }

            $output['dataset'] = array_values(array_filter($dataset));
        }

        if (in_array('output_templates', $this->extend, true)) {
            $output['output_templates'] = array_values(array_map(
                static fn(PresetOutputTemplateEntity $template): PresetOutputTemplateResource => new PresetOutputTemplateResource($template),
                iterator_to_array($preset->getOutputTemplates(), false)
            ));
        }

        return $output;
    }

    private function normalizeIcon(?string $icon): string
    {
        $icon = trim((string) $icon);
        $icon = preg_replace('/^ti\s+ti-/', '', $icon) ?? $icon;
        $icon = preg_replace('/^ti-/', '', $icon) ?? $icon;
        $icon = preg_replace('/^ti\s+/', '', $icon) ?? $icon;

        return $icon !== '' ? $icon : 'sparkles';
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function extractInputFields(string $template): array
    {
        if (trim($template) === '') {
            return [];
        }

        // The same pattern and the same name the generation will look up, so a
        // field shown here is a field that actually gets filled.
        preg_match_all(ParserService::PATTERN, $template, $matches, PREG_SET_ORDER);

        $fields = [];
        $seen = [];
        foreach ($matches as $match) {
            $raw = trim((string) ($match[1] ?: $match[2] ?: ''));
            if ($raw === '') {
                continue;
            }

            $parts = array_values(
                array_filter(
                    array_map('trim', explode('|', $raw)),
                    static fn(string $part): bool => $part !== ''
                )
            );

            if (!$parts) {
                continue;
            }

            $name = ParserService::fieldName((string) array_shift($parts));
            if ($name === '' || isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $filters = [];
            foreach ($parts as $part) {
                $segment = array_map('trim', explode(':', $part, 2));
                $filters[$segment[0]] = $segment[1] ?? true;
            }

            $label = $filters['label'] ?? $this->humanizeFieldName($name);
            $input = array_key_exists('multiline', $filters) ? 'textarea' : 'text';
            $options = [];
            $columns = [];

            if (($filters['type'] ?? null) === 'enum') {
                $input = 'select';
                $options = array_values(
                    array_filter(
                        array_map(
                            static function (string $value): array {
                                $value = trim($value);

                                return [
                                    'value' => $value,
                                    'label' => $value,
                                ];
                            },
                            explode(',', (string) ($filters['options'] ?? ''))
                        ),
                        static fn(array $option): bool => $option['value'] !== ''
                    )
                );
            } elseif (($filters['type'] ?? null) === 'table') {
                $input = 'table';
                $columns = $this->extractTableColumns((string) ($filters['columns'] ?? ''));
            } elseif (in_array($name, ['language', 'tone'], true)) {
                $input = 'select';
                $options = $this->builtinOptions($name);
            }

            $fields[] = [
                'name' => $name,
                'label' => $label,
                'help' => (string) ($filters['info'] ?? ''),
                'required' => !array_key_exists('optional', $filters),
                'placeholder' => (string) ($filters['placeholder'] ?? ''),
                'default_value' => $filters['value'] ?? ($input === 'table' ? [] : ''),
                'input' => $input,
                'options' => $options,
                'columns' => $columns,
            ];
        }

        return $fields;
    }

    /**
     * @return array<int,array{value:string,label:string}>
     */
    private function builtinOptions(string $name): array
    {
        if ($name === 'tone') {
            return array_map(
                static fn(string $tone): array => ['value' => $tone, 'label' => $tone],
                [
                    'Professional',
                    'Funny',
                    'Casual',
                    'Excited',
                    'Witty',
                    'Sarcastic',
                    'Dramatic',
                    'Feminine',
                    'Masculine',
                    'Grumpy',
                    'Bold',
                    'Secretive',
                ]
            );
        }

        if ($name === 'language') {
            return array_map(
                static fn(string $language): array => ['value' => $language, 'label' => $language],
                [
                    'English',
                    'French',
                    'Spanish',
                    'German',
                    'Italian',
                    'Portuguese',
                    'Arabic',
                    'Chinese',
                    'Japanese',
                    'Korean',
                    'Dutch',
                    'Hindi',
                    'Indonesian',
                    'Russian',
                    'Turkish',
                    'Vietnamese',
                ]
            );
        }

        return [];
    }

    /**
     * @return array<int,array{name:string,label:string}>
     */
    private function extractTableColumns(string $value): array
    {
        $columns = [];

        foreach (explode(';', $value) as $column) {
            [$name, $label] = array_map(
                static fn(string $segment): string => trim($segment),
                array_pad(explode('=', $column, 2), 2, '')
            );

            if ($name === '') {
                continue;
            }

            $columns[] = [
                'name' => $name,
                'label' => $label !== '' ? $label : $this->humanizeFieldName($name),
            ];
        }

        return $columns;
    }

    private function humanizeFieldName(string $name): string
    {
        $value = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name;
        $value = preg_replace('/[_-]+/', ' ', $value) ?? $value;
        $value = trim($value);

        if ($value === '') {
            return $name;
        }

        return ucfirst($value);
    }
}
