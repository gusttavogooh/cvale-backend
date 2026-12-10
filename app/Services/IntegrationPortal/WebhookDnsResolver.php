<?php

namespace App\Services\IntegrationPortal;

use RuntimeException;

class WebhookDnsResolver
{
    /**
     * @return list<string>
     */
    public function publicAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->isPublic($host) ? [$host] : throw new RuntimeException('O destino do webhook não possui um endereço IP público.');
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if ($records === false) {
            throw new RuntimeException('Não foi possível consultar o DNS público do webhook.');
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }
        $addresses = array_values(array_unique($addresses));
        if ($addresses === []) {
            throw new RuntimeException('Não foi possível resolver o DNS público do webhook.');
        }
        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                throw new RuntimeException('O DNS do webhook retornou um endereço privado ou reservado.');
            }
        }

        usort($addresses, fn (string $left, string $right): int => substr_count($left, ':') <=> substr_count($right, ':'));

        return $addresses;
    }

    private function isPublic(string $address): bool
    {
        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }
}
