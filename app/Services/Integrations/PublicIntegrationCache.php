<?php

namespace App\Services\Integrations;

use Illuminate\Support\Facades\Cache;

class PublicIntegrationCache
{
    public function remember(string $provider, array $selection, int $ttl, callable $fetch): array
    {
        if (! in_array($provider, ['zarc', 'sicor'], true)) {
            throw new \LogicException('Fonte pública não permitida.');
        }
        $prefix = "public-integrations:v1:{$provider}";
        $key = $prefix.':'.hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $this->ensureNotPaused($prefix);
        $lock = Cache::lock($prefix.':slot', 30);
        if (! $lock->get()) {
            throw new PublicProviderException('PUBLIC_PROVIDER_BUSY', 'Há uma consulta em andamento nesta fonte. Aguarde e tente manualmente.', 3);
        }

        try {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
            $this->ensureNotPaused($prefix);
            try {
                $data = $fetch();
            } catch (PublicProviderException $error) {
                Cache::put($prefix.':retry-at', now()->timestamp + $error->retryAfterSeconds, $error->retryAfterSeconds);
                throw $error;
            }
            $fetchedAt = now()->utc();
            $data['fetchedAt'] = $fetchedAt->toISOString();
            $data['expiresAt'] = $fetchedAt->copy()->addSeconds($ttl)->toISOString();
            Cache::put($key, $data, $ttl);

            return $data;
        } finally {
            $lock->release();
        }
    }

    private function ensureNotPaused(string $prefix): void
    {
        $until = Cache::get($prefix.':retry-at');
        if (is_int($until) && $until > now()->timestamp) {
            throw new PublicProviderException('PUBLIC_PROVIDER_PAUSED', 'Esta fonte está temporariamente pausada após uma falha. Não há retentativa automática.', $until - now()->timestamp);
        }
    }
}
