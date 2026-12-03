<?php

namespace App\Exceptions;

class AmazonApiException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $httpStatus = 503)
    {
        parent::__construct(match ($reason) {
            'NOT_CONFIGURED' => 'Amazon Creators API is not configured. Configure server credentials or explicitly enable mock mode.','RATE_LIMIT' => 'Amazon rate limit reached. Please try again shortly.',default => 'Amazon Creators API request failed. Check connection settings and logs.'
        });
    }
}
