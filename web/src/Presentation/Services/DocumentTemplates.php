<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Application\Services\EditorDocumentFormatter;
use Easy\Container\Attributes\Inject;

/**
 * The catalogue of document templates (e15): the platform's own, and those an
 * admin adds in Settings › Writer without a deployment. A template is a
 * structure (headings, grey hints) and, optionally, an instruction the
 * document's agent follows to fill it — announced with its price before it
 * runs, never run on opening, and never scheduling anything.
 *
 * An admin writes a structure as Markdown, where a line starting with « ? »
 * is a grey hint, and « # ?… » a heading still to be written.
 */
final class DocumentTemplates
{
    public function __construct(
        #[Inject('option.features.writer.document_templates')]
        private mixed $custom = null,
        private EditorDocumentFormatter $formatter = new EditorDocumentFormatter(),
    ) {
    }

    /** @return list<array{key:string,icon:string,title:string,description:string,blocks:list<array>,instruction:string}> */
    public function all(): array
    {
        return [...$this->platform(), ...$this->admin()];
    }

    /** @return list<array{key:string,icon:string,title:string,description:string,structure:string,instruction:string}> */
    public function adminEditable(): array
    {
        $list = is_string($this->custom) ? json_decode($this->custom, true) : $this->custom;
        $templates = [];
        foreach (is_array($list) ? array_slice($list, 0, 40) : [] as $index => $template) {
            if (!is_array($template) || trim((string) ($template['title'] ?? '')) === '' || trim((string) ($template['structure'] ?? '')) === '') {
                continue;
            }
            $templates[] = [
                'key' => 'admin-' . $index,
                'icon' => preg_match('/^ti-[a-z0-9-]{1,40}$/', (string) ($template['icon'] ?? '')) ? (string) $template['icon'] : 'ti-file-text',
                'title' => mb_substr(trim((string) $template['title']), 0, 80),
                'description' => mb_substr(trim((string) ($template['description'] ?? '')), 0, 200),
                'structure' => mb_substr((string) $template['structure'], 0, 8000),
                'instruction' => mb_substr(trim((string) ($template['instruction'] ?? '')), 0, 4000),
            ];
        }

        return $templates;
    }

    /** A structure as the editor stores it: Markdown, a « ? » line being a grey hint. */
    public function blocks(string $structure): array
    {
        $blocks = [];
        $markdown = [];
        $flush = function () use (&$blocks, &$markdown): void {
            if (trim(implode("\n", $markdown)) !== '') {
                array_push($blocks, ...($this->formatter->markdownToEditorValue(implode("\n", $markdown))['blocks'] ?? []));
            }
            $markdown = [];
        };

        foreach (preg_split('/\R/', $structure) ?: [] as $line) {
            if (preg_match('/^(#{1,3})\s*\?\s*(.+)$/u', $line, $heading)) {
                $flush();
                $blocks[] = ['type' => 'header', 'data' => ['text' => '', 'level' => strlen($heading[1]), 'hint' => trim($heading[2])]];
            } elseif (preg_match('/^\?\s*(.+)$/u', $line, $hint)) {
                $flush();
                $blocks[] = ['type' => 'paragraph', 'data' => ['text' => '', 'hint' => trim($hint[1])]];
            } else {
                $markdown[] = $line;
            }
        }
        $flush();

        return $blocks;
    }

    /** @return list<array> */
    private function admin(): array
    {
        return array_map(fn (array $template): array => [
            'key' => $template['key'],
            'icon' => $template['icon'],
            'title' => $template['title'],
            'description' => $template['description'],
            'blocks' => $this->blocks($template['structure']),
            'instruction' => $template['instruction'],
        ], $this->adminEditable());
    }

    /** The three the editor started with, the brief now able to fill itself from the client folder. */
    private function platform(): array
    {
        $title = fn (string $hint): array => ['type' => 'header', 'data' => ['text' => '', 'level' => 1, 'hint' => $hint]];
        $part = fn (string $text): array => ['type' => 'header', 'data' => ['text' => $text, 'level' => 2]];
        $line = fn (string $hint): array => ['type' => 'paragraph', 'data' => ['text' => '', 'hint' => $hint]];

        return [[
            'key' => 'brief',
            'icon' => 'ti-target-arrow',
            'title' => __('Project brief'),
            'description' => __('Context, goals, audience, budget and deliverables.'),
            'blocks' => [
                $title(__('Project name')),
                $part(__('Context')), $line(__('Where the project comes from, and why now.')),
                $part(__('Goals')), $line(__('What success looks like, in two or three results.')),
                $part(__('Target audience')), $line(__('Who it is for, and what they should think or do.')),
                $part(__('Budget and timeline')), $line(__('The budget, the key dates and the deadline.')),
                $part(__('Deliverables')), $line(__('What will be delivered, one per line.')),
            ],
            'instruction' => __('Fill this project brief from what the client folder holds: its context, goals, audience, budget, timeline and deliverables. Cite the source of each piece of information (document, task or note of the folder). Leave a part empty when the folder says nothing about it.'),
        ], [
            'key' => 'meeting',
            'icon' => 'ti-users',
            'title' => __('Meeting notes'),
            'description' => __('Participants, decisions and next steps.'),
            'blocks' => [
                $title(__('Meeting subject')), $line(__('Date and participants.')),
                $part(__('Decisions')), $line(__('What was decided.')),
                $part(__('Next steps')), $line(__('Who does what, and by when.')),
            ],
            'instruction' => '',
        ], [
            'key' => 'creative',
            'icon' => 'ti-bulb',
            'title' => __('Creative brief'),
            'description' => __('The problem, the message, the tone and the constraints.'),
            'blocks' => [
                $title(__('Campaign name')),
                $part(__('The problem')), $line(__('What the brand must solve, in one sentence.')),
                $part(__('The message')), $line(__('The one idea the audience must remember.')),
                $part(__('Tone')), $line(__('How it should sound, and how it should not.')),
                $part(__('Constraints')), $line(__('Formats, mandatory mentions, deadlines.')),
            ],
            'instruction' => '',
        ]];
    }
}
