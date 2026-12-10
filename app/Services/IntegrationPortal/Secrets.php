<?php

namespace App\Services\IntegrationPortal;

final class Secrets
{
    public const CREDENTIAL_PREFIX = 'cvale_sbx_';

    public const CREDENTIAL_RANDOM_BYTES = 32;

    public static function credential(): string
    {
        return self::CREDENTIAL_PREFIX.bin2hex(random_bytes(self::CREDENTIAL_RANDOM_BYTES));
    }

    public static function credentialPreview(string $secret): string
    {
        return substr($secret, 0, strlen(self::CREDENTIAL_PREFIX) + 8);
    }

    public static function webhook(): string
    {
        return 'whsec_'.bin2hex(random_bytes(32));
    }
}
