<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationEntity;
use Psr\Log\LoggerInterface;
use Shared\Domain\OwnWords;
use Shared\Domain\ProviderNames;
use Throwable;
use User\Domain\Entities\UserEntity;

/**
 * The tools of the thread. The list of those that wait for a click lives
 * here, in the code of the server: neither Claude, nor a tool, nor a text
 * read on a screen can shorten it (criterion 14).
 */
class ConversationToolbox
{
    /** Validate, record, clarify interactively, and later publish, assign, send to employees. */
    public const CONFIRMED = [
        'ask_questions',
        'propose_plan',
        'validate_scenario',
        // A montage replaces the video its learners see (23/11): after the preview, on a click.
        'mount_video',
        'start_recording',
        'build_course',
        'publish_course',
        'assign_course',
        'post_announcement',
        'send_to_learners',
    ];

    /** They only look: run again without harm when the process that ran them died. A tool not named here may have acted. */
    private const READ_ONLY = [
        'check_software_updates',
        'find_connected_tools',
        'find_tutorials',
        'get_job_status',
        'get_replay_diff',
        'get_value_report',
        'inspect_recorded_video',
        'list_app_endpoints',
        'list_learner_questions',
        'navigate_app',
        Tools\LookAtFilesTool::NAME,
        Tools\OpenInSandboxTool::NAME,
        'open_questions',
        'read_course',
        'read_document',
        'search_conversations',
        'search_knowledge_base',
        'update_progress',
        'who_is_late',
        'withdraw_card',
    ];

    /**
     * What a helper may do besides looking: what it writes is a piece of its own, which another helper does not touch.
     * Neither a question nor a card, which need the creator; nor what a thread makes one at a time (its film, its
     * tutorial, its course); nor what the company remembers.
     */
    private const HELPERS_WRITE = [
        'call_app_api',
        Tools\CloudBrowserTool::NAME,
        'draft_roleplay_from_sop',
        'edit_document',
        'edit_presentation',
        'generate_visual',
        'use_connected_tool',
        'write_document',
        'write_quiz',
    ];

    /** They only look, but at what is between the agent and the creator. */
    private const NOT_FOR_HELPERS = ['navigate_app', Tools\OpenConversationTool::NAME, 'withdraw_card'];

    /** How the first provider finds the tools of ON_DEMAND. */
    public const SEARCH = 'tool_search_tool_bm25';

    /**
     * The long definitions that most threads never use. The first provider is given their names, and reads one only once
     * its own search has found it: a request reads twice less, and more of the thread fits. A tool not named here is
     * read with every request, as all are by the others.
     */
    public const ON_DEMAND = [
        'assign_course',
        'build_course',
        'build_path',
        'capture_product_visual',
        Tools\ChromeBrowserTool::NAME,
        Tools\CloudBrowserTool::NAME,
        'draft_roleplay_from_sop',
        'draft_webinar',
        'edit_presentation',
        'edit_video',
        'fetch_stock_media',
        'find_connected_tools',
        'generate_music',
        'generate_scene_images',
        'generate_scene_videos',
        'generate_simulation',
        'generate_visual',
        'import_media_to_project',
        'import_video_url',
        'make_film',
        'manage_course_lessons',
        Tools\OpenConversationTool::NAME,
        'retouch_in_openscreen',
        Tools\ScheduleTool::NAME,
        'use_connected_tool',
        'use_knowledge_asset',
        'watch_video',
        'write_quiz',
    ];

    /**
     * What the voice does itself: what is said in a sentence and done at once. The rest, any new tool included, is the
     * work of the agent, asked with ASK_AGENT: within its budget, and whatever is cut meanwhile. The voice also pays for
     * each of these definitions again every time someone speaks.
     */
    private const SPOKEN = [
        'find_tutorials',
        'get_job_status',
        'get_value_report',
        'list_learner_questions',
        'memory',
        'mount_video',
        'navigate_app',
        'open_questions',
        'publish_course',
        'read_course',
        'read_document',
        Tools\ScheduleTool::NAME,
        'search_conversations',
        'search_knowledge_base',
        'start_recording',
        'start_rehearsal',
        'validate_scenario',
        'who_is_late',
        'withdraw_card',
    ];

    /** What only the voice has: it hands a request over to the agent of the thread (ConversationTurns::askAloud), or stops it. */
    public const ASK_AGENT = 'ask_agent';
    public const STOP_AGENT = 'stop_agent';
    private const OF_THE_VOICE = [[
        'name' => self::ASK_AGENT,
        'description' => "Confie une demande du créateur à l'agent de ce fil, qui a tous les outils que tu n'as pas : écrire et corriger un document, un quiz, une formation, un parcours ; préparer et filmer un tutoriel, corriger un scénario, monter une vidéo ; films, images, musique, webinaires, présentations ; fichiers Word, Excel, PowerPoint et PDF ; recherche sur le web, navigation sur un site, applications branchées ; réglages, équipes et membres. Appelle-le dès que la demande en a besoin, et aussi quand elle précise ou corrige ce que l'agent fait déjà. Il travaille pendant que vous parlez, son travail s'affiche dans le fil, et tu es prévenu quand il a fini.",
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'request' => ['type' => 'string', 'description' => "Ce que le créateur demande, dans ses mots, avec tout ce qu'il a précisé pendant l'appel : sujet, nombre, public, ton, dates. L'agent n'entend pas l'appel."],
            ],
            'required' => ['request'],
        ],
    ], [
        'name' => self::STOP_AGENT,
        'description' => "Arrête tout de suite ce que l'agent de ce fil est en train de faire ; ce qui est déjà écrit reste. À appeler quand le créateur ne veut plus de ce travail. Pour le corriger ou le changer, c'est `ask_agent`.",
        'input_schema' => ['type' => 'object'],
    ]];

    /** @var array<string,ConversationTool> */
    private array $tools = [];

    /** @param iterable<ConversationTool> $tools */
    public function __construct(iterable $tools = [], private ?LoggerInterface $logger = null)
    {
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    public function register(ConversationTool $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    /**
     * A tool of the list always waits; one that says when (a quiz of a published course) waits then,
     * judged by the server on what is stored, never on what Claude claims.
     *
     * @param array<string,mixed> $input
     */
    public function needsConfirmation(string $name, ?ConversationEntity $conversation = null, array $input = []): bool
    {
        if (in_array($name, self::CONFIRMED, true)) {
            return true;
        }
        $tool = $this->tools[$name] ?? null;
        if (!$tool instanceof ConfirmedWhen || $conversation === null) {
            return false;
        }
        try {
            return $tool->needsConfirmation($conversation, $input);
        } catch (Throwable) {
            // In doubt, a click.
            return true;
        }
    }

    /** @param array<string,mixed> $input */
    public function isReadOnly(string $name, array $input): bool
    {
        return (in_array($name, self::READ_ONLY, true) && !($name === 'check_software_updates' && (trim((string) ($input['new_version'] ?? '')) !== '' || ($input['launch_check'] ?? false) === true)))
            || ($name === 'call_app_api' && strtoupper((string) ($input['method'] ?? 'GET')) === 'GET')
            || ($name === 'memory' && ($input['command'] ?? '') === 'view')
            || ($name === Tools\ChromeBrowserTool::NAME && in_array($input['action'] ?? '', Tools\ChromeBrowserTool::LOOKS, true))
            || ($name === Tools\CloudBrowserTool::NAME && in_array($input['action'] ?? '', Tools\CloudBrowserTool::LOOKS, true))
            || ($name === 'use_knowledge_asset' && in_array($input['action'] ?? '', ['list_assets', 'read'], true));
    }

    /** @return list<string> The tools of a helper. */
    public function ofHelpers(bool $reviewing = false): array
    {
        return array_values(array_intersect(
            array_keys($this->tools),
            array_diff([...self::READ_ONLY, ...($reviewing ? ['call_app_api'] : self::HELPERS_WRITE), 'memory', 'use_knowledge_asset'], self::NOT_FOR_HELPERS),
        ));
    }

    /**
     * Why a helper may not make this call, judged here whatever its instructions say. Null: it may.
     *
     * @param array<string,mixed> $input
     * @param bool $reviewing A reviewer: it only looks.
     */
    public function refusedToHelpers(string $name, ConversationEntity $conversation, array $input, bool $reviewing = false): ?string
    {
        if ($reviewing && !(in_array($name, $this->ofHelpers(true), true) && $this->isReadOnly($name, $input))) {
            return 'Tu relis : tu ne changes rien. Écris la correction à faire dans ton rapport, l\'agent la fera.';
        }
        if (!in_array($name, $this->ofHelpers(), true) || !($this->isReadOnly($name, $input) || in_array($name, self::HELPERS_WRITE, true))) {
            return 'Une aide n\'a pas cette action. Fais ta part autrement, ou dis dans ton rapport ce que l\'agent devra faire lui-même.';
        }

        return $this->needsConfirmation($name, $conversation, $input)
            ? 'Cette action engage le créateur et demande son clic : une aide ne peut pas la proposer. Décris-la dans ton rapport, avec son contenu exact : l\'agent la proposera.'
            : null;
    }

    /**
     * Why the voice does not make this call itself. Null: it may.
     *
     * @param array<string,mixed> $input
     * @param bool $atWork The agent works in the thread and alone writes there: the voice may still look.
     */
    public function refusedToVoice(string $name, array $input, bool $atWork): ?string
    {
        $how = ' : confie-lui la demande avec `' . self::ASK_AGENT . '`.';

        return match (true) {
            !in_array($name, self::SPOKEN, true) => "C'est le travail de l'agent de ce fil{$how}",
            $atWork && !$this->isReadOnly($name, $input) => "L'agent travaille en ce moment dans ce fil{$how} Il la lira à sa prochaine étape.",
            default => null,
        };
    }

    public function publicationIssue(string $name, ConversationEntity $conversation, array $input): ?string
    {
        $tool = $this->tools[$name] ?? null;
        return $tool instanceof Tools\BuildPathTool ? $tool->publicationIssue($conversation, $input) : null;
    }

    /**
     * @param bool $sandbox The model is one of the first provider: it has a sandbox, and searches its tools. The others do neither.
     * @param bool $spoken For the voice, which leaves the rest to the agent.
     * @return list<array<string,mixed>>
     */
    public function definitions(bool $sandbox = false, bool $spoken = false): array
    {
        $tools = array_diff_key(
            $spoken ? array_intersect_key($this->tools, array_flip(self::SPOKEN)) : $this->tools,
            $sandbox ? [] : [Tools\OpenInSandboxTool::NAME => 1, Tools\LookAtFilesTool::NAME => 1],
        );

        return [
            ...array_values(array_map(
                static fn(ConversationTool $tool): array => $tool->definition()
                    + ($sandbox && in_array($tool->name(), self::ON_DEMAND, true) ? ['defer_loading' => true] : []),
                $tools,
            )),
            ...($spoken ? self::OF_THE_VOICE : []),
        ];
    }

    /**
     * What the model wrote for a tool, as the tool expects it: some models write a list as text, its JSON in quotes.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function read(string $name, array $input): array
    {
        foreach (array_keys($this->listsInText($name, $input)) as $field) {
            $meant = json_decode((string) $input[$field], true);
            if (is_array($meant)) {
                $input[$field] = $meant;
            }
        }

        return $input;
    }

    /**
     * The lists and objects the model wrote as text: their schema, by field.
     *
     * @param array<string,mixed> $input
     * @return array<string,array<string,mixed>>
     */
    private function listsInText(string $name, array $input): array
    {
        $texts = array_filter($input, static fn(mixed $v): bool => is_string($v) && preg_match('/\A\s*[\[{]/', $v) === 1);
        $fields = $texts === [] ? [] : (array) (($this->tools[$name] ?? null)?->definition()['input_schema']['properties'] ?? []);

        return array_filter(array_intersect_key($fields, $texts), static fn(array $field): bool => in_array($field['type'] ?? null, ['array', 'object'], true));
    }

    /**
     * What a field looks like once filled, for a model that wrote it wrong: shown the shape, it writes it right (25/12).
     *
     * @param array<string,mixed> $schema
     */
    private static function example(array $schema): mixed
    {
        $fields = (array) ($schema['properties'] ?? []);

        return match ($schema['type'] ?? null) {
            'array' => [self::example($schema['items'] ?? [])],
            'object' => $fields === [] ? ['…' => '…'] : array_map(self::example(...), array_intersect_key($fields, array_flip($schema['required'] ?? array_keys($fields)))),
            'integer', 'number' => 1,
            'boolean' => true,
            default => $schema['enum'][0] ?? '…',
        };
    }

    /**
     * What a card says when the server knows it better than the model, asked once, as the call is made.
     *
     * @param array<string,mixed> $input As read() left it.
     * @return array{0: array<string,mixed>, 1: ?string} The input to keep, and why there is nothing to agree to, or to run.
     */
    public function shown(string $name, ConversationEntity $conversation, array $input): array
    {
        $tool = $this->tools[$name] ?? null;
        try {
            // Nobody can read it: the tool would run as if it had not been given, and complain of something else.
            // These very words, with the shape: Haiku 5.5 never broke it again in 96 tries, one time in two with other words (25/12).
            $lost = $this->listsInText($name, $input);
            if ($lost !== []) {
                return [$input, "Rien n'a été fait : « " . implode(' », « ', array_keys($lost)) . " » n'est pas du JSON lisible. Refais l'appel avec cette forme : " . json_encode(array_map(self::example(...), $lost), JSON_UNESCAPED_UNICODE) . '.'];
            }

            return [$tool instanceof ShownByServer ? $tool->shown($conversation, $input) : $input, null];
        } catch (Throwable $e) {
            return [$input, self::failure($name, $e, $this->logger)['error']];
        }
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool} The result, and whether it failed.
     */
    public function call(string $name, ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $tool = $this->tools[$name] ?? null;
        if ($tool === null) {
            return [['error' => "L'outil {$name} n'existe pas."], true];
        }
        try {
            return [$tool->call($conversation, $user, $input), false];
        } catch (Throwable $e) {
            return [self::failure($name, $e, $this->logger), true];
        }
    }

    /**
     * What the agent reads of a tool that failed: the words of the tool, or that it broke inside, which the log tells
     * whole. A supplier of the platform is never named to the creator, even through the agent (07/12).
     *
     * @return array{error:string,shown?:string}
     */
    public static function failure(string $name, Throwable $e, ?LoggerInterface $logger): array
    {
        if (!OwnWords::are($e)) {
            $logger?->error('A tool of the agent broke', ['tool' => $name, 'exception' => $e]);

            return [
                'error' => 'Une panne interne a empêché cette action. Réessaie une fois ; si elle recommence, fais autrement et dis-le.',
                'shown' => 'Une panne interne a empêché cette action.',
            ];
        }

        return ['error' => ProviderNames::hide($e->getMessage())] + ($e instanceof ToolRefusal ? ['shown' => ProviderNames::hide($e->shown)] : []);
    }
}
