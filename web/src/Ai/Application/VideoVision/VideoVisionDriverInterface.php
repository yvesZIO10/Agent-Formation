<?php

declare(strict_types=1);

namespace Ai\Application\VideoVision;

/**
 * Provider-agnostic video watching contract.
 * Implementations can back this with OpenAI Responses (`gpt-6.3-astra` + `video_read`),
 * OpenRouter multimodal models, Anthropic Claude, or any future native video model.
 */
interface VideoVisionDriverInterface
{
    /** Provider identifier: `openai`, `openrouter`, `anthropic`, etc. */
    public function provider(): string;

    /** Whether the provider API key is configured on this platform. */
    public function isConfigured(): bool;

    /** Whether the provider processes the audio track natively without external Whisper transcription. */
    public function supportsNativeAudio(): bool;

    /** Whether the provider supports long-running background/persistent polling jobs. */
    public function supportsPersistentMode(): bool;

    /** Starts watching the video. May return `completed` immediately or `in_progress` for async polling. */
    public function start(VideoVisionRequest $request): VideoVisionResult;

    /** Polls a running background response (and services any pending client-side video_read tool calls). */
    public function poll(string $responseId, VideoVisionRequest $request): VideoVisionResult;

    /** Best-effort cleanup of any temporary uploaded provider file (e.g. OpenAI Files API `DELETE /v1/files/{id}`). */
    public function cleanup(?string $providerFileId): void;
}
