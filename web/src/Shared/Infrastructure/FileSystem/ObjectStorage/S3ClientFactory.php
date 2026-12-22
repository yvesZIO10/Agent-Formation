<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use Aws\CommandInterface;
use Aws\S3\S3Client;
use Psr\Http\Message\RequestInterface;

/**
 * Builds the S3 clients of the application (US-071).
 *
 * No access control list is ever sent with an object: the bucket is private
 * and its policy decides. Buckets with ACLs disabled, the default of most
 * providers, refuse any request that carries one.
 */
final class S3ClientFactory
{
    private const CONNECT_TIMEOUT = 5;
    private const ATTEMPTS = 2;

    /** Client used by the application to read and write objects. */
    public function internal(ObjectStorageConfiguration $configuration): S3Client
    {
        return $this->client($configuration, $configuration->endpoint);
    }

    /**
     * Client used to sign the URLs handed to browsers: the signature covers
     * the host name, which must be the one the browser reaches.
     */
    public function browser(ObjectStorageConfiguration $configuration): S3Client
    {
        return $this->client($configuration, $configuration->browserEndpoint());
    }

    private function client(ObjectStorageConfiguration $configuration, string $endpoint): S3Client
    {
        $arguments = [
            'version' => 'latest',
            'region' => $configuration->region,
            'use_path_style_endpoint' => $configuration->pathStyle,
            'credentials' => [
                'key' => $configuration->accessKeyId,
                'secret' => $configuration->secretAccessKey(),
            ],
            // An unreachable storage is reported quickly: a health probe or
            // a page never waits for the default timeouts of the network.
            'http' => ['connect_timeout' => self::CONNECT_TIMEOUT],
            'retries' => self::ATTEMPTS,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ];
        if ($endpoint !== '') {
            $arguments['endpoint'] = $endpoint;
        }

        $client = new S3Client($arguments);
        $client->getHandlerList()->appendInit(
            fn (callable $handler): callable => fn (
                CommandInterface $command,
                ?RequestInterface $request = null,
            ): mixed => $handler($this->withoutAcl($command), $request),
            'avatawork.without-acl',
        );

        return $client;
    }

    private function withoutAcl(CommandInterface $command): CommandInterface
    {
        if (isset($command['ACL'])) {
            unset($command['ACL']);
        }

        return $command;
    }
}
