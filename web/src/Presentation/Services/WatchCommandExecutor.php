<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use DomainException;
use Easy\Http\Message\StatusCode;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Throwable;
use Watch\Application\Services\WatchInvalidConfigurationException;
use Watch\Application\Services\WatchQuotaExceededException;

final class WatchCommandExecutor
{
    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function execute(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (WatchQuotaExceededException $error) {
            throw $this->quotaExceeded(
                $error,
                'The watch limit for this plan has been reached.',
            );
        } catch (InvalidArgumentException | DomainException $error) {
            throw $this->invalidConfiguration($error);
        } catch (WebResearchRequestException $error) {
            // The URL guard refuses unresolvable, private or redirected hosts
            // with a request exception. Left alone it surfaced as a 500 on
            // watch creation; it is the person's input that is wrong.
            throw new HttpException(
                strtr(
                    __('A watched URL is unreachable or not allowed: :error'),
                    [':error' => $error->getMessage()],
                ),
                StatusCode::UNPROCESSABLE_ENTITY,
                previous: $error,
                errorCode: 'watch_invalid_source_url',
            );
        }
    }

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function run(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (WatchQuotaExceededException $error) {
            throw $this->quotaExceeded(
                $error,
                'The monthly watch provider-credit cap has been reached.',
            );
        } catch (WatchInvalidConfigurationException $error) {
            throw $this->invalidConfiguration($error);
        }
    }

    /**
     * @template T
     * @param callable():T $operation
     * @return T
     */
    public function retry(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (WatchQuotaExceededException $error) {
            throw $this->quotaExceeded(
                $error,
                'The monthly watch provider-credit cap has been reached.',
            );
        } catch (WatchInvalidConfigurationException $error) {
            throw $this->invalidConfiguration($error);
        } catch (DomainException $error) {
            throw new HttpException(
                'This watch run cannot be retried.',
                StatusCode::UNPROCESSABLE_ENTITY,
                previous: $error,
                errorCode: 'watch_invalid_state',
            );
        }
    }

    private function quotaExceeded(
        WatchQuotaExceededException $error,
        string $message,
    ): HttpException {
        return new HttpException(
            $message,
            StatusCode::TOO_MANY_REQUESTS,
            previous: $error,
            errorCode: $error->quotaCode,
            details: $error->details(),
        );
    }

    private function invalidConfiguration(
        Throwable $error,
    ): HttpException {
        // Handlers phrase these for the person (« Une veille par URL exige au
        // moins une URL. ») ; hiding them behind a generic line left the form
        // without any usable explanation.
        return new HttpException(
            $error->getMessage() !== '' ? $error->getMessage() : 'The watch configuration is invalid.',
            StatusCode::UNPROCESSABLE_ENTITY,
            previous: $error,
            errorCode: 'watch_invalid_configuration',
        );
    }
}
