<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Adbar\Dot;
use Ai\Application\AgentLimits;
use Ai\Application\AiModels;
use Ai\Application\VideoVision\VideoVisionEngine;
use Ai\Application\ModuleModels;
use Ai\Domain\Entities\AiModelEntity;
use Assistant\Infrastructure\Embeddings;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use JsonException;
use Learning\Application\Certificates;
use Learning\Application\ComposioConnector;
use Learning\Application\Reminders;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Option\Application\Commands\SaveOptionCommand;
use Option\Application\SmtpOptionSecretPreserver;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Helpers\ImageUploadHelper;

#[Route(path: '/', method: RequestMethod::POST)]
class SaveOptionsRequestHandler extends OptionsApi implements RequestHandlerInterface
{
    private ?ImageUploadHelper $helper;

    public function __construct(
        private Dispatcher $dispatcher,
        private SmtpOptionSecretPreserver $secretPreserver,
        #[Inject('config.dirs.uploads')]
        private string $uploadDir,
        ?ImageUploadHelper $helper = null,
        private ?AiModels $aiModels = null,
        private ?Embeddings $embeddings = null,
    ) {
        $this->helper = $helper;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // The server settings (debug, cache) are the deployment's, read from .env:
        // the administration no longer writes them.
        $rawBody = $request->getParsedBody();
        $body = is_array($rawBody) || is_object($rawBody)
            ? json_decode(json_encode($rawBody, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)
            : [];
        if (!is_array($body)) {
            $body = [];
        }
        if (array_key_exists('env', $body)) {
            throw new UnprocessableEntityException('The server settings are not changed from the administration.');
        }

        // Languages and the PWA have their own routes, with their rules (one
        // language stays enabled, the manifest is the release's): not around them.
        foreach (['locale' => '/options/locale', 'pwa' => '/options/pwa'] as $key => $route) {
            if (array_key_exists($key, $body)) {
                throw new UnprocessableEntityException(sprintf('This setting is saved through %s.', $route));
            }
        }

        try {
            $payloadValues = $this->secretPreserver->preserve($body);
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityException(
                'Invalid secret update request.',
                previous: $exception
            );
        }

        $payload = (object) $payloadValues;
        $this->normalizeBillingOptions($payload);
        $this->normalizeMarketOptions($payload);
        $this->normalizeAiRoleOptions($payload);
        $this->normalizeVideoReadingModel($payload);
        $this->normalizeVideoVisionOptions($payload);
        $this->normalizeAssistantOptions($payload);
        $this->normalizeAgentOptions($payload);
        $this->normalizeWebinarOptions($payload);
        $this->normalizeTemplateOptions($payload);
        $this->normalizeServerSettings($payload);

        foreach ((array) $payload as $key => $value) {
            $this->saveOption((string) $key, $value);
        }

        $dot = new Dot();
        foreach ($this->getFiles($request->getUploadedFiles()) as $key => $file) {
            if ($file->getSize() > 0) {
                $dot->set($key, $this->saveFile($file));
            }
        }

        foreach ($dot->all() as $key => $value) {
            $this->saveOption((string) $key, $value);
        }

        return new EmptyResponse();
    }

    private function saveOption(string $key, mixed $value): void
    {
        $this->dispatcher->dispatch(new SaveOptionCommand(
            $key,
            $this->encodeOptionValue($key, $value)
        ));
    }

    private function encodeOptionValue(string $key, mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        try {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR
                    | JSON_INVALID_UTF8_SUBSTITUTE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_UNESCAPED_UNICODE
            );
        } catch (JsonException $exception) {
            throw new UnprocessableEntityException(
                'Invalid option payload.',
                $key,
                $exception
            );
        }
    }

    private function normalizeBillingOptions(object $payload): void
    {
        if (isset($payload->billing) && !is_array($payload->billing) && !is_object($payload->billing)) {
            throw new UnprocessableEntityException(
                'Invalid billing configuration.',
                'billing'
            );
        }
    }

    /**
     * The default templates of the companies (lot 6, palier 7, PR 3): the certificate and the two e-mails of the
     * reminders, checked as a company's own.
     */
    private function normalizeTemplateOptions(object $payload): void
    {
        try {
            if (isset($payload->certificate)) {
                $payload->certificate = Certificates::checked((array) $payload->certificate);
            }
            if (isset($payload->reminders)) {
                $payload->reminders = Reminders::texts((array) $payload->reminders);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new UnprocessableEntityException($invalid->getMessage(), isset($payload->reminders) ? 'reminders' : 'certificate');
        }
    }

    /**
     * The market place (lot 6, palier 6): a commission of 0 to 50 %, a refund window of 0 (none) to 60 days,
     * payouts every week or every month.
     */
    private function normalizeMarketOptions(object $payload): void
    {
        if (!isset($payload->market)) {
            return;
        }
        $market = (array) $payload->market;
        $rules = ['commission_percent' => [0, 50], 'refund_days' => [0, 60]];
        foreach ($rules as $key => [$low, $high]) {
            if (array_key_exists($key, $market)) {
                $value = $market[$key];
                if (!is_numeric($value) || (float) $value < $low || (float) $value > $high) {
                    throw new UnprocessableEntityException("Give a value from {$low} to {$high}.", "market.{$key}");
                }
                $market[$key] = $key === 'refund_days' ? (int) $value : round((float) $value, 2);
            }
        }
        if (array_key_exists('payout_every', $market) && !in_array($market['payout_every'], ['week', 'month'], true)) {
            throw new UnprocessableEntityException('Payouts go every week or every month.', 'market.payout_every');
        }
        $payload->market = $market;
    }

    /**
     * Where the companies get the agent (mise en service pilote, PR 5): its page on the Microsoft Store, and the
     * installer kept as a fallback. Empty, or an HTTPS address: Postes opens it in a new tab.
     */
    private function normalizeAgentOptions(object $payload): void
    {
        if (!isset($payload->agent)) {
            return;
        }
        $agent = (array) $payload->agent;
        foreach (['store_url', 'installer_url'] as $key) {
            if (!array_key_exists($key, $agent)) {
                continue;
            }
            $url = trim((string) $agent[$key]);
            if ($url !== '' && (strlen($url) > 500 || parse_url($url, PHP_URL_SCHEME) !== 'https' || !filter_var($url, FILTER_VALIDATE_URL))) {
                // A code invalid_…: the screen tells this message again in French, not a generic one.
                throw new \Presentation\Exceptions\HttpException(
                    message: 'Give an address that starts with https://.',
                    param: "agent.{$key}",
                    errorCode: 'invalid_agent_url',
                );
            }
            $agent[$key] = $url;
        }
        if (array_key_exists('target_version', $agent)) {
            $ver = trim((string) $agent['target_version']);
            if ($ver !== '' && preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', $ver) !== 1) {
                throw new UnprocessableEntityException('Invalid agent version format.', 'agent.target_version');
            }
            $agent['target_version'] = $ver;
        }
        if (array_key_exists('offline_alert_minutes', $agent) && $agent['offline_alert_minutes'] !== '') {
            $min = $agent['offline_alert_minutes'];
            if (!is_numeric($min) || (int) $min < 5 || (int) $min > 1440) {
                throw new UnprocessableEntityException('Give a value from 5 to 1440.', 'agent.offline_alert_minutes');
            }
            $agent['offline_alert_minutes'] = (int) $min;
        }
        if (array_key_exists('consecutive_failures_alert', $agent) && $agent['consecutive_failures_alert'] !== '') {
            $cnt = $agent['consecutive_failures_alert'];
            if (!is_numeric($cnt) || (int) $cnt < 1 || (int) $cnt > 20) {
                throw new UnprocessableEntityException('Give a value from 1 to 20.', 'agent.consecutive_failures_alert');
            }
            $agent['consecutive_failures_alert'] = (int) $cnt;
        }
        $payload->agent = $agent;
    }

    /** Platform defaults for new webinars (voice, duration, timezone). */
    private function normalizeWebinarOptions(object $payload): void
    {
        if (!isset($payload->webinar)) {
            return;
        }
        $wb = (array) $payload->webinar;
        if (array_key_exists('default_voice', $wb)) {
            $v = strtolower(trim((string) $wb['default_voice']));
            if ($v !== '' && !in_array($v, \Conversation\Infrastructure\LiveSessions::VOICES, true)) {
                throw new UnprocessableEntityException('Choose a GPT-Live voice from the list.', 'webinar.default_voice');
            }
            $wb['default_voice'] = $v !== '' ? $v : \Conversation\Infrastructure\LiveSessions::DEFAULT_VOICE;
        }
        if (array_key_exists('default_duration_min', $wb) && $wb['default_duration_min'] !== '') {
            $dur = $wb['default_duration_min'];
            if (!is_numeric($dur) || (int) $dur < 5 || (int) $dur > 60) {
                throw new UnprocessableEntityException('Give a value from 5 to 60.', 'webinar.default_duration_min');
            }
            $wb['default_duration_min'] = (int) $dur;
        }
        if (array_key_exists('default_timezone', $wb)) {
            $tz = trim((string) $wb['default_timezone']);
            if ($tz !== '') {
                try {
                    new \DateTimeZone($tz);
                } catch (\Throwable) {
                    throw new UnprocessableEntityException('Invalid time zone.', 'webinar.default_timezone');
                }
            }
            $wb['default_timezone'] = $tz !== '' ? $tz : 'Europe/Paris';
        }
        $payload->webinar = $wb;
    }

    /**
     * Unified agentic engine model roles (`ai.model_primary`, `ai.model_fast`, `ai.model_complex`).
     * Accepts any enabled conversational LLM from `AiModels` (Anthropic direct or OpenRouter); the adviser
     * (`ai.model_advisor`) is a Claude stronger than a Haiku, `none`, or empty for the newest Opus.
     */
    private function normalizeAiRoleOptions(object $payload): void
    {
        if (!isset($payload->ai) || (!is_array($payload->ai) && !is_object($payload->ai))) {
            return;
        }
        $allowed = $this->allowedLlmKeys();
        $ai = (array) $payload->ai;
        foreach (['model_primary', 'model_fast', 'model_complex', 'model_advisor', 'creator_model', 'sop_model', 'quiz_model', ...array_map(static fn(string $m): string => $m . '_model', array_keys(ModuleModels::LINES))] as $key) {
            if (!array_key_exists($key, $ai)) {
                continue;
            }
            $val = trim((string) $ai[$key]);
            if ($val === '' || $val === 'auto') {
                $ai[$key] = null;
                continue;
            }
            if ($key === 'model_advisor' && $val === 'none') {
                $ai[$key] = $val;
                continue;
            }
            // The fast helpers turn thinking off, which Fable refuses.
            $unfit = ($key === 'model_fast' && str_starts_with($val, 'claude-fable'))
                || ($key === 'model_advisor' && preg_match('/\\Aclaude-(sonnet|opus|fable)-/', $val) !== 1)
                || (isset(ModuleModels::LINES[substr($key, 0, -6)]) && !in_array($val, $this->modelsOf(substr($key, 0, -6)), true));
            if (!in_array($val, $allowed, true) || $unfit) {
                throw new UnprocessableEntityException('Choose an enabled AI model of the list.', "ai.{$key}");
            }
            $ai[$key] = $val;
        }
        $this->normalizeEfforts($ai, 'ai', ['creator_effort', 'sop_effort', ...array_map(static fn(string $m): string => $m . '_effort', array_keys(ModuleModels::LINES))]);
        if (array_key_exists('work_budget', $ai)) {
            $budget = trim((string) $ai['work_budget']);
            if ($budget !== '' && (!ctype_digit($budget) || (int) $budget < AgentLimits::LEAST_BUDGET || (int) $budget > AgentLimits::MOST_BUDGET)) {
                throw new UnprocessableEntityException(
                    sprintf('La limite est un nombre entier de crédits, de %d à %d.', AgentLimits::LEAST_BUDGET, AgentLimits::MOST_BUDGET),
                    'ai.work_budget',
                );
            }
            $ai['work_budget'] = $budget === '' ? null : (int) $budget;
        }
        $payload->ai = $ai;
    }

    /**
     * The level of each chat: `auto` is the one of its model. A level its model does not take is not sent (AgentRuntime,
     * ConversationTurns), so changing the model never breaks a chat.
     *
     * @param array<string,mixed> $set
     * @param list<string> $keys
     */
    private function normalizeEfforts(array &$set, string $group, array $keys): void
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $set)) {
                continue;
            }
            $effort = trim((string) $set[$key]);
            if (!in_array($effort, ['', 'auto', ...AiModelEntity::EFFORTS], true)) {
                throw new UnprocessableEntityException('Choose a level of the list.', "{$group}.{$key}");
            }
            $set[$key] = in_array($effort, ['', 'auto'], true) ? null : $effort;
        }
    }

    /** The video reading model: empty or `none` (videos are only transcribed), or a model that can watch a video. */
    private function normalizeVideoReadingModel(object $payload): void
    {
        if (!isset($payload->openrouter) || (!is_array($payload->openrouter) && !is_object($payload->openrouter))) {
            return;
        }
        $openrouter = (array) $payload->openrouter;
        if (!array_key_exists('video_reading_model', $openrouter)) {
            return;
        }
        $value = trim((string) $openrouter['video_reading_model']);
        $value = $value === 'none' ? '' : $value;
        $readers = array_map(static fn($m): string => $m->getModelKey(), $this->aiModels?->videoReaders() ?? []);
        if ($value !== '' && !in_array($value, $readers, true)) {
            throw new UnprocessableEntityException('Choose a model that can watch a video.', 'openrouter.video_reading_model');
        }
        $openrouter['video_reading_model'] = $value === '' ? null : $value;
        $payload->openrouter = $openrouter;
    }

    /** Multi-provider Video Vision Engine settings (`option.video_vision`). */
    private function normalizeVideoVisionOptions(object $payload): void
    {
        if (!isset($payload->video_vision) || (!is_array($payload->video_vision) && !is_object($payload->video_vision))) {
            return;
        }
        $vv = (array) $payload->video_vision;
        if (array_key_exists('provider', $vv)) {
            $provider = trim((string) $vv['provider']);
            if ($provider !== '' && !in_array($provider, VideoVisionEngine::PROVIDERS, true)) {
                throw new UnprocessableEntityException('Choose a supported video vision provider.', 'video_vision.provider');
            }
            $vv['provider'] = $provider === '' ? null : $provider;
        }
        if (array_key_exists('model', $vv)) {
            $model = trim((string) $vv['model']);
            if (mb_strlen($model) > 120) {
                throw new UnprocessableEntityException('Model identifier is too long.', 'video_vision.model');
            }
            $vv['model'] = $model === '' ? null : $model;
        }
        if (array_key_exists('execution', $vv)) {
            $execution = trim((string) $vv['execution']);
            if ($execution !== '' && !in_array($execution, VideoVisionEngine::EXECUTIONS, true)) {
                throw new UnprocessableEntityException('Execution mode must be server or client.', 'video_vision.execution');
            }
            $vv['execution'] = $execution === '' ? null : $execution;
        }
        if (array_key_exists('persistent_mode', $vv)) {
            $pm = trim((string) $vv['persistent_mode']);
            if ($pm !== '' && !in_array($pm, VideoVisionEngine::PERSISTENT_MODES, true)) {
                throw new UnprocessableEntityException('Invalid persistent mode setting.', 'video_vision.persistent_mode');
            }
            $vv['persistent_mode'] = $pm === '' ? null : $pm;
        }
        if (array_key_exists('persistent_deadline', $vv)) {
            $dl = trim((string) $vv['persistent_deadline']);
            if ($dl !== '' && !in_array($dl, VideoVisionEngine::PERSISTENT_DEADLINES, true)) {
                throw new UnprocessableEntityException('Invalid persistent deadline.', 'video_vision.persistent_deadline');
            }
            $vv['persistent_deadline'] = $dl === '' ? null : $dl;
        }
        $payload->video_vision = $vv;
    }

    /** @return list<string> */
    private function modelsOf(string $module): array
    {
        return array_map(
            static fn(AiModelEntity $m): string => $m->getModelKey(),
            array_values(array_filter($this->aiModels?->all() ?? [], static fn(AiModelEntity $m): bool => ModuleModels::fits($module, $m))),
        );
    }

    /** @return list<string> */
    private function allowedLlmKeys(): array
    {
        $keys = \Assistant\Application\LearnerAssistant::MODELS;
        if ($this->aiModels !== null) {
            foreach ($this->aiModels->all() as $model) {
                if ($model->isEnabled() && $model->canConverse()) {
                    $keys[] = $model->getModelKey();
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * The assistant of the learners (lot 7, PR 2): an LLM model for the questions, a stronger one for those that
     * mix several courses, and how many questions a person may ask a day.
     */
    private function normalizeAssistantOptions(object $payload): void
    {
        if (!isset($payload->assistant)) {
            return;
        }
        $allowed = $this->allowedLlmKeys();
        $assistant = (array) $payload->assistant;
        foreach (['model', 'model_complex'] as $key) {
            if (array_key_exists($key, $assistant) && !in_array($assistant[$key], $allowed, true)) {
                throw new UnprocessableEntityException('Choose an enabled AI model of the list.', "assistant.{$key}");
            }
        }
        if (array_key_exists('embedding_model', $assistant) && !(is_string($assistant['embedding_model']) && isset(Embeddings::MODELS[$assistant['embedding_model']]) && $this->embeddings?->isConfigured($assistant['embedding_model']))) {
            throw new UnprocessableEntityException('Choisissez un modèle de la liste dont la clé est enregistrée.', 'assistant.embedding_model');
        }
        $this->normalizeEfforts($assistant, 'assistant', ['effort', 'effort_complex']);
        if (array_key_exists('daily_limit', $assistant)) {
            $limit = $assistant['daily_limit'];
            if (!is_numeric($limit) || (int) $limit != $limit || (int) $limit < 1 || (int) $limit > 500) {
                throw new UnprocessableEntityException('Give a value from 1 to 500.', 'assistant.daily_limit');
            }
            $assistant['daily_limit'] = (int) $limit;
        }
        $payload->assistant = $assistant;
    }

    /**
     * Settings moved out of .env into the admin (t03, lot 3). An empty field
     * clears the admin value, and the server's .env applies again.
     */
    private function normalizeServerSettings(object $payload): void
    {
        if (isset($payload->composio) && (is_array($payload->composio) || is_object($payload->composio))) {
            $composio = (array) $payload->composio;
            if (array_key_exists('api_key', $composio) && is_string($composio['api_key'])) {
                $composio['api_key'] = ComposioConnector::normalizeApiKey($composio['api_key']);
                $payload->composio = $composio;
            }
            // What a call costs us (05/12): empty means the default.
            foreach (['price_per_call_usd' => 1.0] as $key => $max) {
                if (!array_key_exists($key, $composio) || $composio[$key] === '' || $composio[$key] === null) {
                    continue;
                }
                $value = str_replace(',', '.', trim((string) $composio[$key]));
                if (!is_numeric($value) || (float) $value < 0 || (float) $value > $max) {
                    throw new UnprocessableEntityException("Give a number from 0 to {$max}.", "composio.{$key}");
                }
                $composio[$key] = (float) $value;
                $payload->composio = $composio;
            }
        }

        if (isset($payload->policies) && (is_array($payload->policies) || is_object($payload->policies))) {
            $policies = (array) $payload->policies;
            if (array_key_exists('retention_version', $policies)) {
                $version = trim((string) $policies['retention_version']);
                if ($version !== '' && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $version) !== 1) {
                    throw new UnprocessableEntityException('The retention policy version accepts letters, digits, dots, dashes and underscores (64 at most).', 'policies.retention_version');
                }
                $policies['retention_version'] = $version === '' ? null : $version;
                $payload->policies = $policies;
            }
        }
    }

    /**
     * @param array $files
     * @param string $prefix
     * @return array<string,UploadedFileInterface>
     */
    private function getFiles(array $files, $prefix = ''): array
    {
        $map = [];

        foreach ($files as $key => $value) {
            if ($value instanceof UploadedFileInterface) {
                $map[$prefix . '.' . $key] = $value;
                continue;
            }

            if (is_array($value)) {
                $map = array_merge(
                    $map,
                    $this->getFiles($value, $prefix ? "$prefix.$key" : $key)
                );
            }
        }

        return $map;
    }

    /**
     * @param UploadedFileInterface $file
     * @return string
     */
    private function saveFile(UploadedFileInterface $file): string
    {
        if ($this->helper === null) {
            throw new InvalidArgumentException('Image upload validation service is unavailable.');
        }

        try {
            // resolveType performs bounded byte sniffing, dimension checks and
            // rejects uploaded SVG. The extension never comes from the client
            // filename.
            $type = $this->helper->resolveType($file);
        } catch (InvalidArgumentException $e) {
            throw new UnprocessableEntityException(
                'Invalid image upload.',
                previous: $e,
            );
        }

        $id = new Id();
        $filename = $id->getValue()->toString() . '.' . $type['ext'];

        $path = $this->uploadDir . DIRECTORY_SEPARATOR . $filename;
        $file->moveTo($path);

        return DIRECTORY_SEPARATOR . "uploads" . DIRECTORY_SEPARATOR . $filename;
    }
}
