<?php

namespace App\Services\Integrations;

use RuntimeException;

class PublicProviderException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $retryAfterSeconds = 30,
    ) {
        parent::__construct($message);
    }

    public static function contract(): self
    {
        return new self('PUBLIC_PROVIDER_CONTRACT', 'A fonte pública retornou um contrato incompatível. Nenhum dado foi aproveitado.');
    }
}
