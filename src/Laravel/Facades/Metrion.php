<?php

declare(strict_types=1);

namespace Metrion\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array trackOrder(array $order)
 * @method static array updateOrderStatus(string|int $orderId, array $change)
 * @method static array syncOrders(iterable $orders)
 * @method static array track(array $event)
 * @method static array config()
 * @method static string|null identity(\Psr\Http\Message\ServerRequestInterface|\Symfony\Component\HttpFoundation\Request $request)
 * @method static string|null identityFromGlobals(?array $cookies = null, ?array $server = null)
 * @method static \Metrion\Relay relay()
 *
 * @see \Metrion\Metrion
 */
class Metrion extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Metrion\Metrion::class;
    }
}
