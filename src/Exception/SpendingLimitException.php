<?php

declare(strict_types=1);

namespace AudioTranscription\Exception;

use Throwable;

/**
 * The Apify account has reached its monthly usage or spending limit (HTTP 402). Never retried: raise the limit or
 * wait for the next billing cycle. The exception code is 402.
 */
final class SpendingLimitException extends ApiException
{
    /**
     * @param  string|null  $errorType  The Apify error `type` from the response body, e.g. `platform-feature-disabled`.
     */
    public function __construct(
        string $message = 'Apify usage or spending limit reached',
        public readonly ?string $errorType = null,
        ?Throwable $previous = null,
        ?string $runId = null,
    ) {
        parent::__construct($message, 402, $previous, $runId);
    }
}
