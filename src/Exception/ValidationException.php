<?php

declare(strict_types=1);

namespace Metrion\Exception;

/** The request was refused as sent (400, 409, 413). `$details` names the failing fields. Sending it again does not help. */
class ValidationException extends ApiException
{
}
