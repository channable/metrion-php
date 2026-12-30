<?php

declare(strict_types=1);

namespace Metrion\Exception;

/** Too many requests (429), still after the retries. `$retryAfter` is the wait the API asked for, in seconds. */
class RateLimitException extends ApiException
{
}
