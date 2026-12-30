<?php

declare(strict_types=1);

namespace Metrion\Exception;

/**
 * Metrion answered with an error. Carries the API's error object:
 * `{ "error": { "code", "message", "details"? } }`.
 */
class ApiException extends MetrionException
{
    /**
     * @param string                                       $errorCode  stable, for programs: `validation_failed`, `unauthorized`, ...
     * @param list<array{path: string, message: string}>   $details    one entry per failing field
     * @param int|null                                     $retryAfter seconds, when the API named a wait
     */
    public function __construct(
        string $message,
        public readonly int $statusCode,
        public readonly string $errorCode,
        public readonly array $details = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $statusCode);
    }

    /** @internal */
    public static function fromResponse(int $status, string $body, ?int $retryAfter = null): self
    {
        $error = json_decode($body, true)['error'] ?? null;
        $error = is_array($error) ? $error : [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : 'http_' . $status;
        $details = array_values(array_filter(
            is_array($error['details'] ?? null) ? $error['details'] : [],
            static fn ($detail): bool => is_array($detail) && is_string($detail['path'] ?? null) && is_string($detail['message'] ?? null),
        ));

        $message = sprintf('Metrion API error %d (%s)', $status, $code);
        if (is_string($error['message'] ?? null)) {
            $message .= ': ' . $error['message'];
        }
        foreach (array_slice($details, 0, 5) as $detail) {
            $message .= sprintf(' [%s: %s]', $detail['path'], $detail['message']);
        }

        $class = match (true) {
            $status === 401, $status === 403 => AuthenticationException::class,
            $status === 429 => RateLimitException::class,
            $status === 400, $status === 409, $status === 413, $status === 422 => ValidationException::class,
            default => self::class,
        };
        return new $class($message, $status, $code, $details, $retryAfter);
    }
}
