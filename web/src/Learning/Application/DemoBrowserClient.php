<?php

declare(strict_types=1);

namespace Learning\Application;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Throwable;

/**
 * Internal bridge to the dedicated `demo-browser` Playwright/Chromium microservice.
 *
 * Manages isolated cloud browser sessions for real-time AI SaaS product demos and
 * encrypts optional sandbox demo credentials at rest with AES-256-GCM.
 */
final class DemoBrowserClient
{
    private string $baseUrl;
    private string $secret;

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        ?string $baseUrl = null,
        ?string $secret = null,
    ) {
        $this->baseUrl = rtrim($baseUrl ?? (string) env('DEMO_BROWSER_URL', 'http://demo-browser:3100'), '/');
        $this->secret = trim($secret ?? (string) env('DEMO_BROWSER_SECRET', ''));
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '';
    }

    /** @return array<string,mixed> */
    public function health(): array
    {
        return $this->call('GET', '/health');
    }

    /**
     * Spawns an isolated Chromium session at `target_url` with domain guardrails and optional sandbox login.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function startSession(array $payload): array
    {
        return $this->call('POST', '/sessions', $payload);
    }

    /**
     * Executes a guarded real-time action (`observe`, `navigate`, `click`, `type`, `scroll`, `highlight`, `back`, `press_key`).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function action(string $browserSessionId, array $payload): array
    {
        return $this->call('POST', '/sessions/' . rawurlencode($browserSessionId) . '/action', $payload);
    }

    /**
     * Lot 13, PR 13.3: Runs deterministic DOM verification (and optional JPEG capture
     * for hybrid vision fallback) on an active Mirror Niveau 2 sandbox session.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function verifyStep(string $browserSessionId, array $payload): array
    {
        return $this->call('POST', '/sessions/' . rawurlencode($browserSessionId) . '/verify-step', $payload);
    }

    public function closeSession(string $browserSessionId): void
    {
        try {
            $this->call('DELETE', '/sessions/' . rawurlencode($browserSessionId));
        } catch (Throwable) {
            // Best-effort cleanup when closing or replacing a live browser session.
        }
    }

    /**
     * Exports Playwright `storageState` (cookies & localStorage) from a live browser session
     * for encrypted storage (Lot 12, PR 12.1 — zero passwords stored).
     *
     * @return array<string,mixed>
     */
    public function exportStorageState(string $browserSessionId): array
    {
        return $this->call('GET', '/sessions/' . rawurlencode($browserSessionId) . '/storage-state');
    }

    /**
     * Fetches the current JPEG viewport snapshot from a live `demo-browser` session.
     */
    public function fetchFrame(string $browserSessionId, string $streamToken): string
    {
        $url = $this->baseUrl . '/frame/' . rawurlencode($browserSessionId) . '?t=' . rawurlencode($streamToken);
        $request = $this->requests->createRequest('GET', $url)->withHeader('Accept', 'image/jpeg');
        try {
            $response = $this->http->sendRequest($request);
        } catch (Throwable $e) {
            throw new RuntimeException('Aperçu du navigateur cloud indisponible.', 0, $e);
        }
        if ($response->getStatusCode() >= 400) {
            throw new RuntimeException('Aperçu du navigateur cloud non prêt.', $response->getStatusCode());
        }

        return (string) $response->getBody();
    }

    /**
     * Captures an ephemeral high-res PNG screenshot of a live web product URL (Chantier 3).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function captureScreenshot(array $payload): array
    {
        return $this->call('POST', '/capture/screenshot', $payload);
    }

    /**
     * Captures a short live web product clip (Playwright recordVideo -> H.264 MP4) with poster PNG (Chantier 3).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function captureClip(array $payload): array
    {
        return $this->call('POST', '/capture/clip', $payload);
    }

    /**
     * Lot 12, PR 12.2: Runs a Cloud Capture Web workflow (`explore`, `rehearse`, or `record`)
     * inside an isolated Chromium context with optional decrypted `storage_state`, synthetic
     * cursor overlay, canonical `guide.json` extraction, and optional presigned R2/S3 upload.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function runCloudCapture(array $payload): array
    {
        return $this->call('POST', '/cloud-capture/run', $payload);
    }

    /**
     * Renders self-contained editorial HTML (with optional Mermaid diagrams) into a vector PDF via headless Chromium.
     *
     * @param array<string,mixed> $payload
     */
    public function renderPdf(array $payload): string
    {
        $request = $this->requests->createRequest('POST', $this->baseUrl . '/render/pdf')
            ->withHeader('Accept', 'application/pdf')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));

        if ($this->secret !== '') {
            $request = $request->withHeader('X-Demo-Browser-Secret', $this->secret);
        }

        try {
            $response = $this->http->sendRequest($request);
        } catch (Throwable $e) {
            throw new RuntimeException('Moteur PDF Chromium indisponible : ' . $e->getMessage(), 0, $e);
        }

        $body = (string) $response->getBody();
        if ($response->getStatusCode() >= 400 || !str_starts_with($body, '%PDF-')) {
            $decoded = json_decode($body, true);
            $msg = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : ('HTTP ' . $response->getStatusCode());
            throw new RuntimeException('Échec du rendu PDF Chromium : ' . $msg);
        }

        return $body;
    }

    /**
     * Encrypts a sandbox demo password at rest using AES-256-GCM.
     */
    public static function encryptSecret(string $plaintext): string
    {
        $key = self::cryptoKey();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if (!is_string($ciphertext)) {
            throw new RuntimeException('Impossible de chiffrer l’identifiant démo.');
        }

        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypts a previously encrypted sandbox demo password for internal injection into `demo-browser`.
     */
    public static function decryptSecret(?string $encoded): ?string
    {
        if (!is_string($encoded) || !str_starts_with($encoded, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return null;
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        // A password saved while DEMO_BROWSER_SECRET still fell back to JWT_TOKEN stays readable.
        foreach (array_unique([self::cryptoKey(), self::cryptoKey(trim((string) env('JWT_TOKEN', '')))]) as $key) {
            $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            if (is_string($plain)) {
                return $plain;
            }
        }

        return null;
    }

    private static function cryptoKey(?string $seed = null): string
    {
        $seed ??= trim((string) env('DEMO_BROWSER_SECRET', (string) env('JWT_TOKEN', 'agent-formation-demo-fallback')));

        return hash('sha256', 'af-demo-browser-secret|' . $seed, true);
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function call(string $method, string $path, ?array $body = null): array
    {
        if ($this->baseUrl === '') {
            throw new RuntimeException('Le moteur de navigateur live n’est pas configuré sur cette plateforme.');
        }

        $req = $this->requests->createRequest($method, $this->baseUrl . $path)
            ->withHeader('Accept', 'application/json');
        if ($this->secret !== '') {
            $req = $req->withHeader('X-Demo-Browser-Secret', $this->secret);
        }
        if ($body !== null) {
            $req = $req
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        }

        try {
            $resp = $this->http->sendRequest($req);
        } catch (Throwable $e) {
            throw new RuntimeException('Le service de navigateur live est momentanément injoignable.', 0, $e);
        }

        $decoded = json_decode((string) $resp->getBody(), true);
        $status = $resp->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $msg = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : "Erreur du navigateur live (HTTP {$status}).";
            throw new RuntimeException($msg, $status);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
