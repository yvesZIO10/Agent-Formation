<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Adbar\Dot;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Menv\Env;
use JsonException;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Microsoft\Application\Security\MicrosoftApplicationRegistrationPolicy;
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
        #[Inject('config.dirs.root')]
        private string $rootDir,
        ?ImageUploadHelper $helper = null,
    ) {
        $this->helper = $helper;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $payloadValues = $this->secretPreserver->preserve(
                (array) $request->getParsedBody()
            );
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityException(
                'Invalid SMTP secret update request.',
                previous: $exception
            );
        }

        $payload = (object) $payloadValues;
        $this->normalizeBillingOptions($payload);
        $this->normalizeCoachOptions($payload);
        $this->normalizeMicrosoftOptions($payload);
        $this->normalizePineconeOptions($payload);
        $this->normalizeServerSettings($payload);
        $this->saveEnvOptions($payload);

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

    private function saveEnvOptions(object $payload): void
    {
        if (!isset($payload->env) || (!is_array($payload->env) && !is_object($payload->env))) {
            return;
        }

        $envPayload = (array) $payload->env;
        $updates = [];

        if (array_key_exists('DEBUG', $envPayload)) {
            $updates['DEBUG'] = $this->normalizeBooleanOption($envPayload['DEBUG']) ? 1 : 0;
        }

        if (array_key_exists('CACHE', $envPayload)) {
            $updates['CACHE'] = $this->normalizeBooleanOption($envPayload['CACHE']) ? 1 : 0;
        }

        if ($updates === []) {
            return;
        }

        $path = $this->rootDir . '/.env';
        $this->stripUtf8Bom($path);

        $menv = new Env($path);
        foreach ($updates as $key => $value) {
            $menv->set($key, $value);
        }

        $menv->save();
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

    private function normalizeCoachOptions(object $payload): void
    {
        if (!isset($payload->features) || (!is_array($payload->features) && !is_object($payload->features))) {
            return;
        }

        $features = (array) $payload->features;
        if (!isset($features['coach']) || (!is_array($features['coach']) && !is_object($features['coach']))) {
            return;
        }

        $coach = (array) $features['coach'];

        foreach (
            [
            'is_enabled',
            'runtime_assistant_enabled',
            'auto_prepare_on_create',
            'default_notifications_enabled',
            ] as $key
        ) {
            if (array_key_exists($key, $coach)) {
                $coach[$key] = $this->normalizeBooleanOption($coach[$key]);
            }
        }

        foreach (
            [
            'default_schedule_days',
            'default_allowed_source_types',
            ] as $key
        ) {
            if (array_key_exists($key, $coach)) {
                $coach[$key] = $this->normalizeArrayOption($coach[$key]);
            }
        }

        $features['coach'] = $coach;
        $payload->features = $features;
    }

    private function normalizeBillingOptions(object $payload): void
    {
        if (!isset($payload->billing)) {
            return;
        }

        if (!is_array($payload->billing) && !is_object($payload->billing)) {
            throw new UnprocessableEntityException(
                'Invalid billing configuration.',
                'billing'
            );
        }

        $billing = (array) $payload->billing;

        if (array_key_exists('usage_mode', $billing)) {
            $mode = is_string($billing['usage_mode'])
                ? trim($billing['usage_mode'])
                : '';

            if (!in_array($mode, ['unpaced', 'session'], true)) {
                throw new UnprocessableEntityException(
                    'Invalid billing usage mode.',
                    'billing.usage_mode'
                );
            }

            $billing['usage_mode'] = $mode;
        }

        if (array_key_exists('session_hours', $billing)) {
            $hours = filter_var(
                $billing['session_hours'],
                FILTER_VALIDATE_INT
            );

            if ($hours === false || $hours < 1 || $hours > 24) {
                throw new UnprocessableEntityException(
                    'Session hours must be between 1 and 24.',
                    'billing.session_hours'
                );
            }

            $billing['session_hours'] = $hours;
        }

        if (array_key_exists('credits_per_currency', $billing)) {
            $value = $billing['credits_per_currency'];
            $rate = is_numeric($value) ? (float) $value : 0.0;

            if (!is_finite($rate) || $rate <= 0) {
                throw new UnprocessableEntityException(
                    'Credits per currency must be greater than zero.',
                    'billing.credits_per_currency'
                );
            }

            $billing['credits_per_currency'] = $rate;
        }

        $payload->billing = $billing;
    }

    private function normalizeMicrosoftOptions(object $payload): void
    {
        if (!isset($payload->microsoft)) {
            return;
        }
        if (!is_array($payload->microsoft) && !is_object($payload->microsoft)) {
            throw new UnprocessableEntityException('Invalid Microsoft configuration.', 'microsoft');
        }
        $microsoft = (array) $payload->microsoft;
        $sso = isset($microsoft['sso']) ? (array) $microsoft['sso'] : [];
        $graph = isset($microsoft['graph']) ? (array) $microsoft['graph'] : [];
        $delegated = isset($graph['delegated']) ? (array) $graph['delegated'] : [];
        $service = isset($graph['service']) ? (array) $graph['service'] : [];
        try {
            (new MicrosoftApplicationRegistrationPolicy())->validate(
                trim((string) ($sso['client_id'] ?? '')),
                trim((string) ($delegated['client_id'] ?? '')),
                trim((string) ($service['client_id'] ?? '')),
            );
        } catch (\Throwable $exception) {
            throw new UnprocessableEntityException(
                'Three distinct Microsoft application client IDs are required.',
                'microsoft',
                $exception,
            );
        }
        $redirectUri = trim((string) ($delegated['redirect_uri'] ?? ''));
        $parts = parse_url($redirectUri);
        if (
            $parts === false
            || !isset($parts['scheme'], $parts['host'])
            || strtolower((string) $parts['scheme']) !== 'https'
            || ($parts['path'] ?? '') !== '/microsoft/graph/callback'
            || isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
        ) {
            throw new UnprocessableEntityException(
                'The Microsoft delegated redirect URI is invalid.',
                'microsoft.graph.delegated.redirect_uri',
            );
        }
        $sso['client_id'] = trim((string) $sso['client_id']);
        $sso['is_enabled'] = $this->normalizeBooleanOption($sso['is_enabled'] ?? false);
        $sso['login_v2_enabled'] = $this->normalizeBooleanOption($sso['login_v2_enabled'] ?? false);
        $sso['workspace_session_legacy'] = $this->normalizeBooleanOption($sso['workspace_session_legacy'] ?? true);
        $delegated['client_id'] = trim((string) $delegated['client_id']);
        $delegated['redirect_uri'] = $redirectUri;
        $service['client_id'] = trim((string) $service['client_id']);
        $graph['is_enabled'] = $this->normalizeBooleanOption($graph['is_enabled'] ?? false);
        $graph['delegated'] = $delegated;
        $graph['service'] = $service;
        $microsoft['sso'] = $sso;
        $microsoft['graph'] = $graph;
        $payload->microsoft = $microsoft;
    }

    /**
     * Settings moved out of .env into the admin (t03, lot 3). An empty field
     * clears the admin value, and the server's .env applies again.
     */
    private function normalizeServerSettings(object $payload): void
    {
        $group = function (string $name, array $allowed) use ($payload): ?array {
            if (!isset($payload->{$name})) { return null; }
            if (!is_array($payload->{$name}) && !is_object($payload->{$name})) { throw new UnprocessableEntityException('Invalid settings.', $name); }
            $values = (array) $payload->{$name};
            if (array_diff(array_keys($values), $allowed) !== []) { throw new UnprocessableEntityException('Unknown setting.', $name); }
            return $values;
        };
        $blank = fn (mixed $value): bool => $value === null || (is_string($value) && trim($value) === '');
        $list = function (mixed $value, string $field, ?string $pattern = null): ?array {
            $items = is_array($value) ? $value : preg_split('/[\s,]+/', (string) $value);
            $items = array_values(array_unique(array_filter(array_map(fn ($item) => trim((string) $item), $items), 'strlen')));
            foreach ($items as $item) {
                if (strlen($item) > 200 || ($pattern !== null && preg_match($pattern, $item) !== 1)) { throw new UnprocessableEntityException('Invalid list item.', $field); }
            }
            return $items === [] ? null : $items;
        };

        if (($knowledge = $group('knowledge', ['min_score', 'internal_models'])) !== null) {
            if (array_key_exists('min_score', $knowledge)) {
                $score = $knowledge['min_score'];
                if (!$blank($score) && (!is_numeric($score) || (float) $score < 0 || (float) $score > 1)) {
                    throw new UnprocessableEntityException('The minimum score must be between 0 and 1.', 'knowledge.min_score');
                }
                $knowledge['min_score'] = $blank($score) ? null : (string) (float) $score;
            }
            if (array_key_exists('internal_models', $knowledge)) {
                // « ~ » marks OpenRouter's rolling aliases, the chat's default
                // model among them (openrouter/~google/gemini-flash-latest).
                $knowledge['internal_models'] = $list($knowledge['internal_models'], 'knowledge.internal_models', '/\A[A-Za-z0-9._:\/~-]+\z/');
            }
            $payload->knowledge = $knowledge;
        }

        if (($sharepoint = $group('sharepoint', ['max_queue_workspace', 'max_queue_tenant', 'pilot_workspace_ids'])) !== null) {
            foreach (['max_queue_workspace', 'max_queue_tenant'] as $key) {
                if (!array_key_exists($key, $sharepoint)) { continue; }
                $value = $sharepoint[$key];
                if (!$blank($value) && (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1 || (int) $value > 1_000_000)) {
                    throw new UnprocessableEntityException('The queue limit must be a whole number from 1 to 1,000,000.', 'sharepoint.' . $key);
                }
                $sharepoint[$key] = $blank($value) ? null : (int) $value;
            }
            if (array_key_exists('pilot_workspace_ids', $sharepoint)) {
                $sharepoint['pilot_workspace_ids'] = $list($sharepoint['pilot_workspace_ids'], 'sharepoint.pilot_workspace_ids', '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i');
            }
            $payload->sharepoint = $sharepoint;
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

    private function normalizePineconeOptions(object $payload): void
    {
        if (!isset($payload->pinecone)) {
            return;
        }
        if (!is_array($payload->pinecone) && !is_object($payload->pinecone)) {
            throw new UnprocessableEntityException('Invalid Pinecone configuration.', 'pinecone');
        }
        $pinecone = (array) $payload->pinecone;
        $allowed = ['is_enabled'];
        if (array_diff(array_keys($pinecone), $allowed) !== []) {
            throw new UnprocessableEntityException(
                'Pinecone secrets cannot be configured through this endpoint.',
                'pinecone',
            );
        }
        $pinecone['is_enabled'] = $this->normalizeBooleanOption($pinecone['is_enabled'] ?? false);
        $payload->pinecone = $pinecone;
    }

    private function normalizeBooleanOption(mixed $value): bool
    {
        if (is_array($value)) {
            $value = end($value);
        }

        if (is_bool($value)) {
            return $value;
        }

        return in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * @return list<string>
     */
    private function normalizeArrayOption(mixed $value): array
    {
        if (!is_array($value)) {
            $value = [$value];
        }

        $normalized = [];
        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item === '' || $item === '__none') {
                continue;
            }

            $normalized[$item] = $item;
        }

        return array_values($normalized);
    }

    private function stripUtf8Bom(string $path): void
    {
        if (!is_file($path) || !is_readable($path) || !is_writable($path)) {
            return;
        }

        $contents = file_get_contents($path);
        if (!is_string($contents) || substr($contents, 0, 3) !== "\xEF\xBB\xBF") {
            return;
        }

        file_put_contents($path, substr($contents, 3));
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
