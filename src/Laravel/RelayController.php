<?php

declare(strict_types=1);

namespace Metrion\Laravel;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Metrion\Metrion;
use Metrion\Relay;

/** The same-origin endpoint as a Laravel route. What it does is in Metrion\Relay. */
class RelayController
{
    public function __invoke(Request $request, Metrion $metrion, string $any = ''): Response
    {
        $headers = ['cookie' => (string) $request->headers->get('Cookie')];
        foreach (Relay::REQUEST_HEADERS as $name) {
            $headers[strtolower($name)] = (string) $request->headers->get($name);
        }

        $answer = $metrion->relay()->forward(
            $request->getMethod(),
            $any,
            // As it arrived: Symfony's getQueryString() sorts the parameters.
            (string) $request->server->get('QUERY_STRING'),
            $headers,
            (string) $request->getContent(),
            // ip() and getHttpHost() honour the application's trusted proxies.
            (string) $request->ip(),
            $request->getHttpHost(),
        );

        $response = new Response($answer['body'], $answer['status']);
        foreach ($answer['headers'] as $name => $values) {
            $response->headers->set($name, $values);
        }
        return $response;
    }
}
