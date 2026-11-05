<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Psr\Http\Message\ResponseInterface;

/** A company, a paired workstation, requests through the real routes. */
abstract class AgentTestCase extends HttpTestCase
{
    protected Company $c;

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
        unset($_ENV['AUDIT_LOG_HMAC_KEYS'], $_ENV['AUDIT_LOG_HMAC_CURRENT_VERSION']);
        parent::tearDown();
    }

    protected function pairingCode(?Company $company = null, string $name = 'Poste compta'): string
    {
        $company ??= $this->c;
        $response = $this->request('POST', "/api/workspaces/{$company->id()}/workstations/pairing-codes", $company->admin, ['name' => $name]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['code'];
    }

    /** @return array{token:string,id:string} */
    protected function paired(?Company $company = null, string $name = 'Poste compta'): array
    {
        $response = $this->request('POST', '/api/agent/pair', null, ['code' => $this->pairingCode($company, $name)]);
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
