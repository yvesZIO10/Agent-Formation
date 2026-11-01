<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Options;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Presentation\Security\ModelRegistrySecretPolicy;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;

#[Route(path: '/llms/[ollama:id]', method: RequestMethod::POST)]
#[Route(path: '/llms/[uuid:id]', method: RequestMethod::POST)]
class LlmConfigApi extends OptionsApi implements RequestHandlerInterface
{
    public function __construct(
        private ModelRegistry $registry,
        private ModelRegistrySecretPolicy $secretPolicy,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = (string) $request->getAttribute('id');
        $config = json_decode(json_encode($request->getParsedBody()), true);
        if (!is_array($config)) {
            throw new UnprocessableEntityException(
                'Invalid model registry payload.'
            );
        }

        $registry = $this->registry;

        // Fetch directory, modify, then set back to avoid indirect modification notice
        $directory = $registry['directory'];

        // Find or create the LLM service
        $index = null;
        $current = null;
        foreach ($directory as $i => $service) {
            if ((string) ($service['key'] ?? '') === $id) {
                $index = $i;
                $current = $service;
                break;
            }
        }

        try {
            $config = $this->secretPolicy->preserveSubmission(
                $config,
                is_array($current) ? $current : null
            );
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityException(
                'Invalid model registry configuration.',
                previous: $exception
            );
        }

        $headers = is_array($config['headers'] ?? null)
            ? $config['headers']
            : [];
        $name = $id === 'ollama' ? 'Ollama' : ($config['name'] ?? $id);
        $apiKey = $config['api_key'] ?? null;
        $server = $config['server'];

        if ($index === null) {
            $index = count($directory);
            $service = [
                'key' => $id,
                'name' => $name,
                'custom' => true,
                'allowed_custom_types' => ['llm', 'rerank'],
                'models' => [],
            ];

            if ($id === 'ollama') {
                $service['custom'] = true;
                $service['allowed_custom_types'][] = 'embedding';
            }

            $directory[] = $service;
        }

        $directory[$index]['name'] = $name;
        $directory[$index]['allowed_custom_types'] = $this->normalizeAllowedCustomTypes(
            $directory[$index]['allowed_custom_types'] ?? ['llm'],
            $id
        );

        $directory[$index]['server'] = $server;

        unset($directory[$index]['api_key']);
        if (is_string($apiKey) && $apiKey !== '') {
            $directory[$index]['api_key'] = $apiKey;
        }

        $directory[$index]['headers'] = [];
        foreach ($headers as $header) {
            $directory[$index]['headers'][] = [
                'key' => $header['key'],
                'value' => $header['value'],
            ];
        }

        // Set the modified directory back to the registry
        $registry['directory'] = $directory;
        $this->registry->save();

        return new EmptyResponse();
    }

    private function normalizeAllowedCustomTypes(array $types, string $id): array
    {
        $types[] = 'llm';
        $types[] = 'rerank';

        if ($id === 'ollama') {
            $types[] = 'embedding';
        }

        return array_values(array_unique($types));
    }
}
