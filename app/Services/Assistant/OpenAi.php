<?php

namespace App\Services\Assistant;

use App\Exceptions\IntegrationException;
use App\Services\ProviderHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use JsonException;

class OpenAi
{
    public function __construct(private ProviderHttp $http) {}

    /** @return array<string, bool> Local checks only; does not list models or inspect billing. */
    public function configurationChecks(): array
    {
        $key = config('services.openai.key');
        $model = config('services.openai.model');
        $minute = filter_var(config('services.openai.per_minute'), FILTER_VALIDATE_INT);
        $day = filter_var(config('services.openai.per_day'), FILTER_VALIDATE_INT);

        return [
            'debugDisabled' => config('app.debug') === false,
            'keyPresent' => is_string($key) && trim($key) !== '',
            'keyFormatAcceptedByGate' => is_string($key) && preg_match('/\A[^\s]{8,512}\z/', $key) === 1,
            'modelPresentAndFormatValid' => is_string($model) && preg_match('/\A[a-zA-Z0-9._:-]{1,80}\z/', $model) === 1,
            'perMinuteValid' => $minute !== false && $minute >= 1 && $minute <= 60,
            'perDayValid' => $day !== false && $day >= 1 && $day <= 10000,
        ];
    }

    public function configuration(): array
    {
        $enabled = config('services.openai.enabled') === true;
        $valid = ! in_array(false, $this->configurationChecks(), true);
        $available = $enabled && $valid;

        return [
            'enabled' => $available, 'audioEnabled' => $available && config('services.openai.audio_enabled') === true,
            'availability' => 'not_checked',
            'message' => $available ? null : ($enabled
                ? 'A configuração privada da IA precisa ser conferida pelo administrador, com APP_DEBUG=false.'
                : 'As respostas de IA estão desabilitadas no servidor. As conversas salvas continuam disponíveis.'),
        ];
    }

    public function chat(array $messages): string
    {
        return $this->completion($messages)->content;
    }

    public function completion(array $messages, array $tools = [], bool $allowCalls = true, int $timeout = 25): ChatCompletion
    {
        $payload = [
            'model' => config('services.openai.model'), 'messages' => $messages, 'max_completion_tokens' => 2000,
            'store' => false,
        ];
        if ($tools !== []) {
            $payload += ['tools' => $tools, 'tool_choice' => $allowCalls ? 'auto' : 'none', 'parallel_tool_calls' => false];
        }
        $response = $this->request('/chat/completions', $payload, timeout: $timeout);

        return ChatCompletion::fromProvider($this->json($response['body']), $tools !== []);
    }

    public function transcribe(UploadedFile $audio): string
    {
        $response = $this->request('/audio/transcriptions', [
            'model' => 'whisper-1', 'language' => 'pt', 'response_format' => 'json',
        ], true, [[
            'name' => 'file', 'contents' => $audio->getContent(), 'filename' => 'audio.'.$audio->guessExtension(),
            'contentType' => $audio->getMimeType(),
        ]]);
        $data = $this->json($response['body']);
        if (! is_string($data['text'] ?? null) || trim($data['text']) === '' || mb_strlen($data['text']) > 10000) {
            throw new IntegrationException('A transcrição recebida não é válida.', 502);
        }

        return $data['text'];
    }

    public function speech(string $text): string
    {
        $response = $this->request('/audio/speech', [
            'model' => 'tts-1', 'input' => $text, 'voice' => 'nova', 'response_format' => 'mp3',
        ], true);
        $body = $response['body'];
        if (! str_starts_with(strtolower($response['contentType']), 'audio/mpeg') || strlen($body) < 3
            || (! str_starts_with($body, 'ID3') && ! (ord($body[0]) === 0xFF && (ord($body[1]) & 0xE0) === 0xE0))) {
            throw new IntegrationException('O áudio recebido não é válido.', 502);
        }

        return $body;
    }

    private function request(string $path, array $data, bool $audio = false, array $attachments = [], int $timeout = 25): array
    {
        $configuration = $this->configuration();
        if (! $configuration['enabled'] || ($audio && ! $configuration['audioEnabled'])) {
            throw new IntegrationException($configuration['message'] ?? 'Os serviços de áudio da IA estão desabilitados no servidor.');
        }
        $key = (string) config('services.openai.key');
        $prefix = 'assistant:openai:'.hash('sha256', $key);
        if (Cache::has($prefix.':pause')) {
            throw new IntegrationException('A IA está temporariamente pausada por limite do fornecedor.', 429, 60);
        }
        $lock = Cache::lock($prefix.':budget', 5);
        if (! $lock->get()) {
            throw new IntegrationException('O orçamento de IA está ocupado. Tente novamente.', 429, 5);
        }
        try {
            $minute = (int) config('services.openai.per_minute');
            $day = (int) config('services.openai.per_day');
            if (RateLimiter::tooManyAttempts($prefix.':minute', $minute) || RateLimiter::tooManyAttempts($prefix.':day', $day)) {
                throw new IntegrationException('A cota local de IA foi atingida.', 429, max(
                    RateLimiter::availableIn($prefix.':minute'), RateLimiter::availableIn($prefix.':day'),
                ));
            }
            RateLimiter::hit($prefix.':minute', 60);
            RateLimiter::hit($prefix.':day', 86400);
        } finally {
            $lock->release();
        }
        $response = $this->http->post('https://api.openai.com/v1'.$path, $data,
            ['Authorization' => 'Bearer '.$key], $audio ? 4 * 1024 * 1024 : 256 * 1024, max(1, min(25, $timeout)), attachments: $attachments);
        if ($response['status'] === 429) {
            Cache::put($prefix.':pause', true, 60);
            throw new IntegrationException('O fornecedor de IA atingiu um limite. Aguarde antes de tentar novamente.', 429, 60);
        }
        if ($response['status'] !== 200) {
            throw new IntegrationException('O fornecedor de IA recusou ou não concluiu a solicitação.', 502);
        }

        return $response;
    }

    private function json(string $body): array
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('A IA retornou uma resposta malformada.', 502);
        }
        if (! is_array($data) || array_is_list($data)) {
            throw new IntegrationException('A IA retornou uma resposta malformada.', 502);
        }

        return $data;
    }
}
