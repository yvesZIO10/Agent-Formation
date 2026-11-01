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

#[Route(path: '/', method: RequestMethod::PATCH)]
class UpdateModelApi extends ModelsApi implements
    RequestHandlerInterface
{
    private const OPTIONAL_INTEGER_SPECS = [
        'reasoning_level',
        'speed',
        'performance',
        'intelligence',
        'context_window',
        'max_output_tokens',
        'knowledge_cutoff',
    ];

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

        $service = null;
        $model = null;

        foreach ($directory as &$s) {
            if ($s['key'] !== $payload->service) {
                continue;
            }

            foreach ($s['models'] as &$m) {
                if ($m['key'] !== $payload->model) {
                    continue;
                }

                $service = &$s;
                $model = &$m;
                break;
            }

            break;
        }

        if ($service === null) {
            throw new HttpException(
                message: 'Service not found',
                statusCode: StatusCode::NOT_FOUND,
                param: 'service'
            );
        }

        if ($model === null) {
            throw new HttpException(
                message: 'Model not found',
                statusCode: StatusCode::NOT_FOUND,
                param: 'model'
            );
        }

        if (isset($payload->name)) {
            $model['name'] = $payload->name;
        }

        if (property_exists($payload, 'description')) {
            $model['description'] = $payload->description;
        }

        if (property_exists($payload, 'enabled')) {
            $model['enabled'] = (bool) $payload->enabled;
        }

        // « Bon pour » : what the Agents read to choose a model per shot (t19), kept by the installation.
        if (property_exists($payload, 'use_for')) {
            $model['use_for'] = trim((string) $payload->use_for);
        }

        // En retrait : reste utilisable, sort de « À la une » et du tri par défaut.
        if (isset($payload->attributes->deprecated)) {
            $model['attributes']['deprecated'] = (bool) $payload->attributes->deprecated;
        }

        if ($model['custom'] ?? false) {
            if (property_exists($payload->provider ?? new \stdClass(), 'name')) {
                $providerName = $this->optionalString($payload->provider->name);

                if ($providerName === null) {
                    unset($model['provider']);
                } else {
                    $model['provider'] = [
                        'name' => $providerName
                    ];
                }
            }

            $specs = $model['specs'] ?? [];
            $attributes = $model['attributes'] ?? [];
            $this->applyOptionalIntegerSpecs($specs, $payload->specs ?? new \stdClass());

            if (isset($payload->attributes->preview)) {
                $attributes['preview'] = (bool) $payload->attributes->preview;
            }

            if (isset($payload->attributes->turbo)) {
                $attributes['turbo'] = (bool) $payload->attributes->turbo;
            }

            if ($specs === []) {
                unset($model['specs']);
            } else {
                $model['specs'] = $specs;
            }

            if ($attributes) {
                $model['attributes'] = $attributes;
            }

            if ($model['type'] == 'llm') {
                if (property_exists($payload->provider ?? new \stdClass(), 'name')) {
                    $providerName = $this->optionalString($payload->provider->name);

                    if ($providerName === null) {
                        unset($model['config']['provider']);
                    } else {
                        $model['config']['provider'] = $providerName;
                    }
                }

                $this->applyFusionConfig($model, $payload);

                if (property_exists($payload, 'vision')) {
                    $modalities = [
                        'input' => [
                            'text',
                        ],
                        'output' => [
                            'text',
                        ],
                    ];

                    if ($payload->vision) {
                        $modalities['input'][] = 'image';
                    }

                    $model['modalities'] = $modalities;
                }

                $capabilities = $model['capabilities'] ?? [];

                if (isset($payload->capabilities->function_calling)) {
                    $capabilities['function_calling'] = (bool) $payload->capabilities->function_calling;
                }

                if (isset($payload->capabilities->streaming)) {
                    $capabilities['streaming'] = (bool) $payload->capabilities->streaming;
                }

                if (property_exists($payload->capabilities ?? new \stdClass(), 'reasoning')) {
                    $reasoning = $payload->capabilities->reasoning;
                    $normalized = ReasoningProfile::normalize($reasoning);

                    if ($reasoning === null) {
                        unset($capabilities['reasoning']);
                        unset($specs['reasoning_level']);

                        if ($specs === []) {
                            unset($model['specs']);
                        } else {
                            $model['specs'] = $specs;
                        }
                    }

                    if ($reasoning !== null && $normalized === null) {
                        throw new HttpException(
                            message: 'Select a valid reasoning mode and at least one supported effort level.',
                            statusCode: StatusCode::BAD_REQUEST,
                            param: 'capabilities.reasoning'
                        );
                    }

                    if ($reasoning !== null) {
                        $capabilities['reasoning'] = $normalized;
                    }
                }

                $model['capabilities'] = $capabilities;
            }
        }


        $this->registry['directory'] = $directory;
        $this->registry->save();

        return new JsonResponse($model);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'service' => 'string|required',
            'model' => 'string|required',

            'name' => 'string',
            'provider' => 'array',
            'provider.name' => 'sometimes|nullable|string',
            'description' => 'string',
            'use_for' => 'sometimes|nullable|string|max:300',
            'capabilities' => 'array',
            'capabilities.function_calling' => 'boolean',
            'capabilities.reasoning' => 'sometimes|nullable|array',
            'capabilities.reasoning.mode' => 'sometimes|string|in:extended,adaptive,optional,intrinsic',
            'capabilities.reasoning.effort' => 'sometimes|array',
            'capabilities.reasoning.effort.options' => 'sometimes|array',
            'capabilities.streaming' => 'boolean',
            'config' => 'array',
            'config.openrouter_model' => 'string',
            'config.fusion_mode' => 'string',
            'config.fusion_preset' => 'string',
            'config.fusion_analysis_models' => 'array',
            'config.fusion_judge_model' => 'string',
            'config.fusion_max_tool_calls' => 'numeric',
            'config.premium' => 'boolean',
            'vision' => 'boolean',
            'specs' => 'array',
            'specs.knowledge_cutoff' => 'sometimes|nullable|integer|min:0',
            'specs.reasoning_level' => 'sometimes|nullable|integer|min:0',
            'specs.intelligence' => 'sometimes|nullable|integer|min:0',
            'specs.performance' => 'sometimes|nullable|integer|min:0',
            'specs.speed' => 'sometimes|nullable|integer|min:0',
            'specs.context_window' => 'sometimes|nullable|integer|min:0',
            'specs.max_output_tokens' => 'sometimes|nullable|integer|min:0',
            'attributes' => 'array',
            'attributes.deprecated' => 'boolean',
            'attributes.preview' => 'boolean',
            'attributes.turbo' => 'boolean',
            'enabled' => 'boolean',
        ]);
    }

    private function normalizePayload(mixed $payload): object
    {
        return json_decode(json_encode($payload ?: [])) ?: (object) [];
    }

    private function applyOptionalIntegerSpecs(array &$specs, object $payload): void
    {
        foreach (self::OPTIONAL_INTEGER_SPECS as $field) {
            if (!property_exists($payload, $field)) {
                continue;
            }

            $value = $payload->{$field};
            if ($value === null || $value === '') {
                unset($specs[$field]);
                continue;
            }

            $specs[$field] = (int) $value;
        }
    }

    private function applyFusionConfig(array &$model, object $payload): void
    {
        if (!isset($payload->config) || !is_object($payload->config)) {
            return;
        }

        if (!$this->isFusionModel($model, $payload->config)) {
            return;
        }

        $config = $model['config'] ?? [];
        $config['openrouter_model'] = 'openrouter/fusion';
        $config['premium'] = true;

        $mode = $this->optionalString($payload->config->fusion_mode ?? null);
        if (!in_array($mode, ['preset', 'custom'], true)) {
            $mode = $this->hasCustomFusionConfig($payload->config) ? 'custom' : 'preset';
        }

        if ($mode === 'custom') {
            $config['fusion_mode'] = 'custom';

            $analysisModels = $this->modelList($payload->config->fusion_analysis_models ?? []);
            if ($analysisModels !== []) {
                $config['fusion_analysis_models'] = $analysisModels;
            } else {
                unset($config['fusion_analysis_models']);
            }

            $judgeModel = $this->optionalString($payload->config->fusion_judge_model ?? null);
            if ($judgeModel !== null) {
                $config['fusion_judge_model'] = $judgeModel;
            } else {
                unset($config['fusion_judge_model']);
            }

            $maxToolCalls = $this->maxToolCalls($payload->config->fusion_max_tool_calls ?? null);
            if ($maxToolCalls !== null) {
                $config['fusion_max_tool_calls'] = $maxToolCalls;
            } else {
                unset($config['fusion_max_tool_calls']);
            }

            unset($config['fusion_preset']);
        } else {
            $config['fusion_mode'] = 'preset';
            $preset = $this->optionalString($payload->config->fusion_preset ?? null);
            if (!in_array($preset, ['general-budget', 'general-high'], true)) {
                $preset = str_contains((string) ($model['key'] ?? ''), 'general-high')
                    ? 'general-high'
                    : 'general-budget';
            }

            $config['fusion_preset'] = $preset;
            unset(
                $config['fusion_analysis_models'],
                $config['fusion_judge_model'],
                $config['fusion_max_tool_calls']
            );
        }

        $model['config'] = $config;
    }

    private function isFusionModel(array $model, object $config): bool
    {
        $providerModel = $this->optionalString($config->openrouter_model ?? null)
            ?? $this->optionalString($model['config']['openrouter_model'] ?? null);

        return $providerModel === 'openrouter/fusion'
            || str_starts_with((string) ($model['key'] ?? ''), 'openrouter/fusion');
    }

    private function hasCustomFusionConfig(object $config): bool
    {
        return $this->modelList($config->fusion_analysis_models ?? []) !== []
            || $this->optionalString($config->fusion_judge_model ?? null) !== null;
    }

    private function optionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<int,string>
     */
    private function modelList(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\r\n,]+/', $value) ?: [];
        }

        if (!is_array($value)) {
            return [];
        }

        $models = [];
        foreach ($value as $model) {
            $model = $this->optionalString($model);
            if ($model !== null) {
                $models[$model] = $model;
            }
        }

        return array_slice(array_values($models), 0, 8);
    }

    private function maxToolCalls(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value)) {
            return null;
        }

        return max(1, min(16, (int) $value));
    }
}
