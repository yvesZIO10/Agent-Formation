<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphResponse;
use Microsoft\Application\Graph\GraphSecurityContext;

/** @internal test double; never registered in production */
final class Gate3FakeGraphClient implements GraphClientInterface
{
    /** @param array<string, array<string, mixed>> $items */
    public function __construct(private array $items)
    {
    }

    public function request(
        GraphSecurityContext $context,
        GraphCapability $capability,
        GraphRequest $request,
    ): GraphResponse {
        if (preg_match('~/root(?:\\?|$)~', $request->pathOrNextLink) === 1) {
            $id = 'root';
        } elseif (preg_match('~/items/([^?]+)~', $request->pathOrNextLink, $match) === 1) {
            $id = rawurldecode($match[1]);
        } else {
            throw new GraphClientException('TEST_REQUEST_INVALID', 'Unexpected test request.');
        }
        if (!isset($this->items[$id])) {
            throw new GraphClientException('TEST_ITEM_MISSING', 'Test item is unavailable.');
        }

        return new GraphResponse(
            200,
            [],
            json_encode($this->items[$id], JSON_THROW_ON_ERROR),
            'test',
        );
    }

    public function paginate(
        GraphSecurityContext $context,
        GraphCapability $capability,
        GraphRequest $request,
        int $maxPages = 20,
        int $maxItems = 1000,
    ): array {
        return [];
    }
}
