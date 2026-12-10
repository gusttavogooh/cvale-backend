<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;

class SupportRequestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $body = $request->getContent();

        if (strlen($body) > 12000) {
            return response()->json(['message' => 'Solicitação excede o tamanho permitido.'], 413);
        }

        try {
            $input = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Dados da solicitação inválidos.'], 400);
        }

        if (! is_array($input)) {
            return response()->json(['message' => 'Dados da solicitação inválidos.'], 400);
        }

        $name = $this->text($input['name'] ?? null);
        $email = $this->text($input['email'] ?? null);
        $subject = $this->text($input['subject'] ?? null);
        $message = $this->text($input['message'] ?? null);
        $source = $this->text($input['source'] ?? null);
        $source = $source !== '' ? $source : 'unknown';

        if ($email === '' || $message === '') {
            return response()->json(['message' => 'E-mail e descrição do problema são obrigatórios.'], 400);
        }

        if ($this->length($name) > 120 || $this->length($email) > 254
            || $this->length($subject) > 180 || $this->length($message) > 5000
            || $this->length($source) > 80 || ! preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $email)) {
            return response()->json(['message' => 'Dados de suporte inválidos ou excedem o limite permitido.'], 400);
        }

        // Atrás do proxy do frontend o IP é compartilhado: o limite vale por e-mail, com um teto amplo por IP.
        $ipKey = 'support-ip:'.hash('sha256', $request->ip() ?? 'unknown');
        if (RateLimiter::tooManyAttempts($ipKey, 60)) {
            return response()->json(['message' => 'Limite de solicitações atingido. Tente novamente mais tarde.'], 429);
        }
        RateLimiter::hit($ipKey, 3600);

        $accepted = RateLimiter::attempt(
            'support:'.hash('sha256', mb_strtolower($email)),
            5,
            function () use ($request, $name, $email, $subject, $message, $source): void {
                $stored = DB::table('support_requests')->insert([
                    'id' => (string) Str::uuid(),
                    'name' => $name !== '' ? $name : null,
                    'email' => $email,
                    'subject' => $subject !== '' ? $subject : 'Relato sem assunto',
                    'message' => $message,
                    'source' => $source,
                    'status' => 'new',
                    'user_agent' => $request->userAgent(),
                    'metadata' => '{}',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if (! $stored) {
                    throw new RuntimeException('Não foi possível registrar a solicitação de suporte.');
                }
            },
            3600,
        );

        if (! $accepted) {
            return response()->json(['message' => 'Limite de solicitações atingido. Tente novamente mais tarde.'], 429);
        }

        return response()->json(['ok' => true, 'persisted' => true]);
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function length(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }
}
