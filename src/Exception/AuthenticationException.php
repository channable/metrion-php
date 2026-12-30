<?php

declare(strict_types=1);

namespace Metrion\Exception;

/** The secret key is missing, unknown or revoked (401), or the installation is not active (403). */
class AuthenticationException extends ApiException
{
}
