<?php

declare(strict_types=1);

namespace Metrion\Exception;

/** Metrion could not be reached: no connection, a timeout. Thrown after the retries are used up. */
class TransportException extends MetrionException
{
}
