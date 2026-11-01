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
     * Settings moved out of .env into the admin (t03, lot 3). An empty field
     * clears the admin value, and the server's .env applies again.
     */
    private function normalizeServerSettings(object $payload): void
    {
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
