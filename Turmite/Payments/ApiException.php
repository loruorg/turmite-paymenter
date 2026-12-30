<?php

namespace Paymenter\Extensions\Gateways\Turmite\Payments;

use Exception;

final class ApiException extends Exception
{
    public function __construct(string $message, int $status = 0, public readonly string $errorCode = '')
    {
        parent::__construct($message, $status);
    }
}
