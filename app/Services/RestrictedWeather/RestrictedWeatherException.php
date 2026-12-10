<?php

namespace App\Services\RestrictedWeather;

use App\Exceptions\IntegrationException;

class RestrictedWeatherException extends IntegrationException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        int $status = 503,
        int $retryAfterSeconds = 30,
    ) {
        parent::__construct($message, $status, $retryAfterSeconds);
    }

    public static function contract(): self
    {
        return new self(
            'RESTRICTED_PROVIDER_CONTRACT',
            'A fonte retornou um contrato incompatível com o exemplo oficial de estações. Nenhum dado foi aproveitado.',
            502,
        );
    }
}
