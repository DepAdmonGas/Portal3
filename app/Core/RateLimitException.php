<?php

declare(strict_types=1);

namespace App\Core;

final class RateLimitException extends \DomainException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(RateLimiter::waitMessage($retryAfter), 429);
    }
}
