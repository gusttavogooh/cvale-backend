<?php

namespace App\Services\Proagro;

use RuntimeException;

class RsStationsException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfterSeconds = 30)
    {
        parent::__construct($message);
    }
}
