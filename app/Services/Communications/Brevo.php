<?php

namespace App\Services\Communications;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class Brevo
{
    public const CHANNELS = ['email', 'sms'];

    public static function assertSupportedChannel(mixed $channel): void
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            throw new BrevoException(
                'Este canal foi desativado. Os registros históricos permanecem disponíveis.',
                'COMMUNICATION_CHANNEL_DISABLED', status: 409,
            );
        }
    }

    public function providers(): array
    {
        return ['providers' => [[
            'id' => 'brevo',
            'name' => 'Brevo',
            'enabled' => config('services.brevo.enabled') === true,
            'availability' => 'not_checked',
            'deliveryConfirmation' => 'not_available',
            'channels' => array_map(fn (string $channel): array => [
                'id' => $channel,
                'configured' => $this->configured($channel),
            ], self::CHANNELS),
        ]]];
    }

    public function send(array $message): string
    {
        self::assertSupportedChannel($message['channel'] ?? null);
        if (config('services.brevo.enabled') !== true) {
            throw new BrevoException('O envio pelo Brevo está desabilitado no backend.', 'BREVO_DISABLED');
        }

        $channel = $message['channel'];
        if (! $this->configured($channel)) {
            throw new BrevoException('O canal solicitado não está configurado no backend.', 'BREVO_NOT_CONFIGURED');
        }

        [$path, $payload] = match ($channel) {
            'email' => ['/smtp/email', [
                'sender' => [
                    'email' => $this->setting('sender_email'),
                    'name' => $this->setting('sender_name') ?: 'Cvale',
                ],
                'to' => [['email' => $message['recipient']]],
                'subject' => $message['subject'] ?? 'Cvale',
                'textContent' => $message['text'],
                'htmlContent' => $message['html'] ?? nl2br(e($message['text']), false),
            ]],
            'sms' => ['/transactionalSMS/sms', [
                'sender' => $this->setting('sms_sender'),
                'recipient' => preg_replace('/\D/', '', $message['recipient']),
                'content' => $message['text'],
                'type' => 'transactional',
            ]],
        };

        try {
            // A POST must not be retried: a timeout does not prove that no message was sent.
            $response = Http::acceptJson()->asJson()->withHeaders(['api-key' => $this->setting('key')])
                ->connectTimeout(3)->timeout(15)->withoutRedirecting()
                ->post('https://api.brevo.com/v3'.$path, $payload);
        } catch (ConnectionException) {
            throw $this->uncertain();
        }

        if ($response->status() === 429) {
            throw new BrevoException('O Brevo limitou os envios. Tente novamente mais tarde.', 'BREVO_RATE_LIMITED', attempted: true);
        }
        if ($response->serverError() || $response->redirect()) {
            throw $this->uncertain();
        }
        if (! $response->successful()) {
            throw new BrevoException(
                'O Brevo rejeitou a mensagem. Verifique a configuração e o destinatário no provedor.',
                'BREVO_REJECTED', attempted: true, status: 502,
            );
        }

        $body = $response->json(flags: JSON_BIGINT_AS_STRING);
        $id = is_array($body) ? ($body['messageId'] ?? $body['requestId'] ?? null) : null;
        if ((! is_string($id) && ! is_int($id)) || trim((string) $id) === ''
            || strlen((string) $id) > 512 || preg_match('/[\x00-\x1f\x7f]/', (string) $id)) {
            throw $this->uncertain();
        }

        return (string) $id;
    }

    private function uncertain(): BrevoException
    {
        return new BrevoException(
            'Não foi possível confirmar o resultado junto ao Brevo. Não reenvie antes de verificar no provedor.',
            'BREVO_DELIVERY_UNKNOWN', attempted: true, uncertain: true,
        );
    }

    private function configured(string $channel): bool
    {
        $key = $this->setting('key');
        if ($key === '' || preg_match('/[\x00-\x20\x7f]/', $key)) {
            return false;
        }

        return match ($channel) {
            'email' => filter_var($this->setting('sender_email'), FILTER_VALIDATE_EMAIL) !== false,
            'sms' => preg_match('/\A[A-Za-z0-9+]{1,15}\z/', $this->setting('sms_sender')) === 1,
            default => false,
        };
    }

    private function setting(string $key): string
    {
        $value = config('services.brevo.'.$key);

        return is_string($value) ? trim($value) : '';
    }
}
