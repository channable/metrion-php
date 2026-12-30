<?php

declare(strict_types=1);

namespace Metrion;

use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;

/** @internal */
final class HttpClient
{
    /**
     * The client the SDK uses when none is passed in. PSR-18 has no way to set a timeout or to
     * switch redirects off, so both are only certain with the one client the SDK knows how to
     * configure. Any other installed client is used as it comes.
     */
    public static function create(float $timeout): ClientInterface
    {
        if (is_subclass_of(\GuzzleHttp\Client::class, ClientInterface::class)) {
            return new \GuzzleHttp\Client([
                'timeout' => $timeout,
                'connect_timeout' => min($timeout, 5.0),
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
        }
        return Psr18ClientDiscovery::find();
    }
}
