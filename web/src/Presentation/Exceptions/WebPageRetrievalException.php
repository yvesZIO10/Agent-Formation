<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Easy\Http\Message\StatusCode;

/**
 * A URL the application was asked to read could not be read.
 *
 * Uncaught, these surfaced as a generic 500 inviting the user to try again —
 * advice that can never work for a page that refuses automated access. Like
 * AiProviderException, the remote text stays server-side: only the category
 * crosses the wire.
 */
final class WebPageRetrievalException extends HttpException
{
    /** Statuses that mean the host answered, and answered "no". */
    private const REFUSAL_STATUSES = [401, 402, 403, 405, 429, 451];

    public function __construct(WebResearchRequestException $previous)
    {
        $refused = in_array(
            $previous->statusCode,
            self::REFUSAL_STATUSES,
            true,
        );

        parent::__construct(
            message: $refused
                ? 'This page refuses automated access.'
                : 'This page could not be retrieved.',
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            previous: $previous,
            errorCode: $refused
                ? 'web_page_access_denied'
                : 'web_page_unreachable',
        );
    }
}
