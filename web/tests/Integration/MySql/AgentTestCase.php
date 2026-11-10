<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\Voice\Voices;
use Ai\Infrastructure\Voice\ElevenLabsVoice;
use Ai\Infrastructure\Voice\OpenAiVoice;
use Ai\Infrastructure\Voice\PiperVoice;
use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\StreamFactory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;
use User\Domain\Entities\UserEntity;

/** A company, a paired workstation, requests through the real routes. */
abstract class AgentTestCase extends HttpTestCase
{
    protected Company $c;

    /** @var array{0:array<string,mixed>,1:?string}|null The voices of the platform, put back after a test. */
    private ?array $realVoices = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = $this->company('agent');

        // The audit trail reads its keyring on first use.
        $_ENV['AUDIT_LOG_HMAC_KEYS'] = json_encode(['1' => base64_encode(str_repeat('k', 32))]);
        $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION'] = '1';
    }

    protected function tearDown(): void
    {
        if ($this->realVoices !== null) {
            $voices = $this->service(Voices::class);
            (new ReflectionProperty(Voices::class, 'providers'))->setValue($voices, $this->realVoices[0]);
            (new ReflectionProperty(Voices::class, 'provider'))->setValue($voices, $this->realVoices[1]);
            $this->realVoices = null;
        }
        unset($_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        parent::tearDown();
    }

    /**
     * The voices of the whole platform for one test: OpenAI behind a fake
     * server (with a key, or none), the others without settings. Changed in
     * place, so every service that holds the voices sees the same ones.
     */
    protected function fakeVoices(FakeGuardedClient $openAi, bool $configured = true): void
    {
        $voices = $this->service(Voices::class);
        $providers = new ReflectionProperty(Voices::class, 'providers');
        $provider = new ReflectionProperty(Voices::class, 'provider');
        $this->realVoices ??= [$providers->getValue($voices), $provider->getValue($voices)];
        [$requests, $streams] = [new RequestFactory(), new StreamFactory()];
        $providers->setValue($voices, [
            'openai' => new OpenAiVoice($openAi, $requests, $streams, $configured ? 'sk-test-voice' : null, model: 'gpt-4o-mini-tts'),
            'elevenlabs' => new ElevenLabsVoice(new FakeGuardedClient([]), $requests, $streams),
            'piper' => new PiperVoice($this->service(ClientInterface::class), $requests, $streams),
        ]);
        $provider->setValue($voices, 'openai');
    }

    /** A code for the PC of `$by`, the creator of the company by default: the one who makes the requests. */
    protected function pairingCode(?Company $company = null, string $name = 'Poste compta', ?UserEntity $by = null): string
    {
        $company ??= $this->c;
        $response = $this->request('POST', "/api/workspaces/{$company->id()}/workstations/pairing-codes", $by ?? $company->creator, ['name' => $name]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['code'];
    }

    /** @return array{token:string,id:string} */
    protected function paired(?Company $company = null, string $name = 'Poste compta', ?UserEntity $by = null): array
    {
        $response = $this->request('POST', '/api/agent/pair', null, ['code' => $this->pairingCode($company, $name, $by)]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $answer = $this->json($response);

        return ['token' => $answer['token'], 'id' => $answer['workstation']['id']];
    }

    /** @param array<string,mixed> $body */
    protected function agent(string $method, string $path, string $token, array $body = []): ResponseInterface
    {
        return $this->request($method, $path, null, $body, ['Authorization' => "Bearer $token"]);
    }

    protected function trainingRequest(?Company $company = null): string
    {
        $company ??= $this->c;
        $response = $this->request('POST', "/api/workspaces/{$company->id()}/training-requests", $company->creator, ['prompt' => 'Saisir une facture', 'software' => 'excel']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['id'];
    }

    /** A running exploration of a new request. */
    protected function startRun(string $token): string
    {
        $response = $this->agent('POST', '/api/agent/runs', $token, ['request_id' => $this->trainingRequest()]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['id'];
    }

    /** @return array<string,mixed> */
    protected function runRow(string $id): array
    {
        return $this->connection()->fetchAssociative(
            'SELECT * FROM agent_run WHERE id = UNHEX(?)',
            [str_replace('-', '', $id)],
        );
    }

    /** @return list<string> Outcomes of an event type, oldest first. */
    protected function audited(string $event): array
    {
        return $this->connection()->fetchFirstColumn(
            'SELECT outcome FROM security_audit_log WHERE event_type = ? ORDER BY sequence_id',
            [$event],
            [ParameterType::STRING],
        );
    }
}
