<?php

namespace App\Services\Proagro;

use RuntimeException;

class WeatherForecastException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 503,
        public readonly int $retryAfterSeconds = 30,
    ) {
        parent::__construct($message);
    }
}
