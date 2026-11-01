<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Models;

use Ai\Domain\ValueObjects\ReasoningProfile;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateModelApi extends ModelsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ModelRegistry $registry
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = $this->normalizePayload($request->getParsedBody());
        $directory = $this->registry['directory'];
        $serviceKey = (string) ($payload->service ?? '');
        $key = (string) ($payload->key ?? '');
        $type = (string) ($payload->type ?? '');
        $providerName = $this->optionalString($payload->provider->name ?? null);

        $service = null;
        foreach ($directory as &$s) {
            if ($s['key'] !== $serviceKey) {
                continue;
            }

            foreach ($s['models'] as $model) {
                if ($model['key'] == $key) {
                    throw new HttpException(
                        message: 'Model already exists',
                        statusCode: StatusCode::CONFLICT,
                        param: 'key'
                    );
                }
            }

            $service = &$s;
            break;
        }

        if ($service === null) {
            throw new HttpException(
                message: 'Service not found',
                statusCode: StatusCode::NOT_FOUND,
                param: 'service'
            );
        }

        // Check type
        $allowed = $this->normalizeAllowedCustomTypes($service);
        if (!in_array($type, $allowed)) {
            throw new HttpException(
                message: 'Model type not allowed',
                statusCode: StatusCode::BAD_REQUEST,
                param: 'type'
            );
        }

        $model = [
            'custom' => true,
            'type' => $type,
            'key' => $key,
            'name' => $this->getModelName($payload, $key),
        ];


        if ($providerName !== null) {
            $model['provider'] = [
                'name' => $providerName
            ];
        }

        $specs = [];
        $attributes = [];

        if (property_exists($payload, 'description')) {
            $model['description'] = $payload->description;
        }

        if (property_exists($payload, 'enabled')) {
            $model['enabled'] = (bool) $payload->enabled;
        }

        if (isset($payload->specs->reasoning_level)) {
            $specs['reasoning_level'] = (int) $payload->specs->reasoning_level;
        }

        if (isset($payload->specs->speed)) {
            $specs['speed'] = (int) $payload->specs->speed;
        }

        if (isset($payload->specs->performance)) {
            $specs['performance'] = (int) $payload->specs->performance;
        }

        if (isset($payload->specs->intelligence)) {
            $specs['intelligence'] = (int) $payload->specs->intelligence;
        }

        if (isset($payload->specs->context_window)) {
            $specs['context_window'] = (int) $payload->specs->context_window;
        }

        if (isset($payload->specs->max_output_tokens)) {
            $specs['max_output_tokens'] = (int) $payload->specs->max_output_tokens;
        }

        if (isset($payload->specs->knowledge_cutoff)) {
            $specs['knowledge_cutoff'] = (int) $payload->specs->knowledge_cutoff;
        }

        if (isset($payload->attributes->deprecated)) {
            $attributes['deprecated'] = (bool) $payload->attributes->deprecated;
        }

        if (isset($payload->attributes->preview)) {
            $attributes['preview'] = (bool) $payload->attributes->preview;
        }

        if (isset($payload->attributes->turbo)) {
            $attributes['turbo'] = (bool) $payload->attributes->turbo;
        }

        if ($specs) {
            $model['specs'] = $specs;
        }

        if ($attributes) {
            $model['attributes'] = $attributes;
        }

        if ($type == 'llm') {
            $model['rates'] = [
                [
                    'key' => $payload->key . '-input',
                    'type' => 'input',
                    'unit' => 'token',
                ],
                [
                    'key' => $payload->key . '-output',
                    'type' => 'output',
                    'unit' => 'token',
                ],
            ];

            if ($providerName !== null) {
                $model['config']['provider'] = $providerName;
            }

            $modalities = [
                'input' => [
                    'text',
                ],
                'output' => [
                    'text',
                ],
            ];

            if (($payload->vision ?? false)) {
                $modalities['input'][] = 'image';
            }

            $model['modalities'] = $modalities;

            $capabilities = [];

            if (($payload->capabilities->streaming ?? false)) {
                $capabilities['streaming'] = true;
            }

            if (($payload->capabilities->function_calling ?? false)) {
                $capabilities['function_calling'] = true;
            }

            if (property_exists($payload->capabilities ?? new \stdClass(), 'reasoning')) {
                $reasoning = $payload->capabilities->reasoning;

                if ($reasoning !== null) {
                    $normalized = ReasoningProfile::normalize($reasoning);
                    if ($normalized === null) {
                        throw new HttpException(
                            message: 'Select a valid reasoning mode and at least one supported effort level.',
                            statusCode: StatusCode::BAD_REQUEST,
                            param: 'capabilities.reasoning'
                        );
                    }

                    $capabilities['reasoning'] = $normalized;
                }
            }

            if ($capabilities) {
                $model['capabilities'] = $capabilities;
            }
        } elseif ($type == 'embedding') {
            $model['rates'] = [
                [
                    'key' => $payload->key,
                    'type' => null,
                    'unit' => 'token',
                ],
            ];
        } elseif ($type == 'rerank') {
            $model['rates'] = [
                [
                    'key' => $key,
                    'type' => null,
                    'unit' => 'search',
                ],
            ];
        }

        $service['models'][] = $model;
        $this->registry['directory'] = $directory;
        $this->registry->save();

        return new JsonResponse($model);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'service' => 'string|required',
            'key' => 'string|required',
            'type' => 'string|required',
            'name' => 'string',
            'provider' => 'array',
            'provider.name' => 'sometimes|nullable|string',
            'description' => 'string',
            'capabilities' => 'array',
            'capabilities.function_calling' => 'boolean',
            'capabilities.reasoning' => 'sometimes|nullable|array',
            'capabilities.reasoning.mode' => 'sometimes|string|in:extended,adaptive,optional,intrinsic',
            'capabilities.reasoning.effort' => 'sometimes|array',
            'capabilities.reasoning.effort.options' => 'sometimes|array',
            'capabilities.streaming' => 'boolean',
            'vision' => 'boolean',
            'specs' => 'array',
            'specs.reasoning_level' => 'sometimes|nullable|integer|min:0',
            'specs.intelligence' => 'sometimes|nullable|integer|min:0',
            'specs.performance' => 'sometimes|nullable|integer|min:0',
            'specs.speed' => 'sometimes|nullable|integer|min:0',
            'specs.context_window' => 'sometimes|nullable|integer|min:0',
            'specs.max_output_tokens' => 'sometimes|nullable|integer|min:0',
            'specs.knowledge_cutoff' => 'sometimes|nullable|integer|min:0',
            'attributes' => 'array',
            'attributes.deprecated' => 'boolean',
            'attributes.preview' => 'boolean',
            'attributes.turbo' => 'boolean',
            'enabled' => 'boolean',
        ]);
    }

    private function normalizeAllowedCustomTypes(array $service): array
    {
        $allowed = $service['allowed_custom_types'] ?? [];

        if (($service['custom'] ?? false) && in_array('llm', $allowed, true)) {
            $allowed[] = 'rerank';
        }

        return array_values(array_unique($allowed));
    }

    private function normalizePayload(mixed $payload): object
    {
        return json_decode(json_encode($payload ?: [])) ?: (object) [];
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function getModelName(object $payload, string $key): string
    {
        $name = $this->optionalString($payload->name ?? null);

        if ($name !== null) {
            return $name;
        }

        $name = str_replace(['-', '_'], [' ', '.'], basename($key));
        $name = preg_replace('/(\d+(?:\.\d+)?)/', ' $1 ', $name) ?: $key;
        $name = preg_replace('/\s+/', ' ', $name) ?: $key;

        return trim(ucwords(strtolower($name))) ?: $key;
    }
}
