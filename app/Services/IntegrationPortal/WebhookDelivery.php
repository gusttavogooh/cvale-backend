<?php

namespace App\Services\IntegrationPortal;

use App\Models\IntegrationWebhook;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class WebhookDelivery
{
    public function __construct(private readonly WebhookDnsResolver $dnsResolver) {}

    /**
     * @return array{status: 'delivered'|'failed', httpStatus: int|null, durationMs: int, testedAt: string, error: string|null}
     */
    public function test(IntegrationWebhook $webhook): array
    {
        $testedAt = now();
        $started = hrtime(true);
        $payload = [
            'id' => (string) Str::uuid(),
            'event' => 'sandbox.status.checked',
            'createdAt' => $testedAt->toISOString(),
            'data' => [
                'environment' => 'sandbox',
                'status' => 'operational',
                'test' => true,
            ],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = 'v1='.hash_hmac('sha256', $body, $webhook->secret);

        try {
            $options = $this->transportOptions($webhook->url);
            $response = Http::acceptJson()
                ->withHeaders([
                    'User-Agent' => 'AgroHorizon-Webhooks/1.0',
                    'X-AgroHorizon-Delivery' => $payload['id'],
                    'X-AgroHorizon-Event' => $payload['event'],
                    'X-AgroHorizon-Timestamp' => $payload['createdAt'],
                    'X-AgroHorizon-Signature' => $signature,
                ])
                ->withOptions($options)
                ->withBody($body, 'application/json')
                ->post($webhook->url);

            $httpStatus = $response->status();
            $delivered = $response->successful();

            return [
                'status' => $delivered ? 'delivered' : 'failed',
                'httpStatus' => $httpStatus,
                'durationMs' => $this->duration($started),
                'testedAt' => $testedAt->toISOString(),
                'error' => $delivered ? null : "O endpoint respondeu com HTTP {$httpStatus}.",
            ];
        } catch (ConnectionException|RuntimeException $error) {
            return [
                'status' => 'failed',
                'httpStatus' => null,
                'durationMs' => $this->duration($started),
                'testedAt' => $testedAt->toISOString(),
                'error' => $error->getMessage(),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function transportOptions(string $url): array
    {
        if (! defined('CURLOPT_RESOLVE') || ! defined('CURLOPT_PROTOCOLS') || ! defined('CURLPROTO_HTTPS')) {
            throw new RuntimeException('O transporte seguro de webhooks não está disponível neste servidor.');
        }

        $parts = parse_url($url);
        $host = is_array($parts) ? ($parts['host'] ?? null) : null;
        if (! is_string($host)) {
            throw new RuntimeException('A URL do webhook é inválida.');
        }
        $port = (int) ($parts['port'] ?? 443);
        $addresses = $this->dnsResolver->publicAddresses($host);
        $curl = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            $curl[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$addresses[0]}"];
        }

        return [
            'allow_redirects' => false,
            'connect_timeout' => 3,
            'timeout' => 8,
            'curl' => $curl,
        ];
    }

    private function duration(int $started): int
    {
        return max(0, (int) round((hrtime(true) - $started) / 1_000_000));
    }
}
