<?php

namespace App\Services\Assistant;

use App\Exceptions\IntegrationException;

final readonly class ChatCompletion
{
    private function __construct(public ?string $content, public array $toolCalls) {}

    public static function fromProvider(array $data, bool $toolsAllowed): self
    {
        $choices = $data['choices'] ?? null;
        $choice = is_array($choices) && array_is_list($choices) && count($choices) === 1 ? $choices[0] : null;
        $message = is_array($choice) ? ($choice['message'] ?? null) : null;
        if (! is_array($message) || ($message['role'] ?? null) !== 'assistant') {
            self::invalid();
        }
        if (($message['refusal'] ?? null) !== null) {
            throw new IntegrationException('A IA recusou a solicitação. A conversa não recebeu um par de mensagens incompleto.', 502);
        }
        $reason = $choice['finish_reason'] ?? null;
        if ($reason === 'length') {
            throw new IntegrationException('A resposta da IA foi truncada. Reduza o escopo e tente novamente; nada foi salvo.', 502);
        }
        if ($reason === 'content_filter') {
            throw new IntegrationException('A resposta foi recusada pelo filtro do fornecedor. Nada foi salvo.', 502);
        }
        if (array_key_exists('function_call', $message)) {
            self::invalid();
        }
        $content = $message['content'] ?? null;
        $calls = $message['tool_calls'] ?? [];
        if (! is_array($calls) || ! array_is_list($calls)) {
            self::invalid();
        }
        if ($reason === 'stop' && $calls === [] && is_string($content) && trim($content) !== '' && mb_strlen($content) <= 16000) {
            return new self($content, []);
        }
        if ($reason !== 'tool_calls' || ! $toolsAllowed || count($calls) < 1 || count($calls) > count(ToolPolicy::NAMES)
            || ($content !== null && (! is_string($content) || mb_strlen($content) > 16000))) {
            self::invalid();
        }
        $parsed = array_map(fn (mixed $call): ToolCall => ToolCall::fromProvider($call), $calls);
        if (count(array_unique(array_map(fn (ToolCall $call): string => $call->id, $parsed))) !== count($parsed)) {
            self::invalid();
        }

        return new self(null, $parsed);
    }

    private static function invalid(): never
    {
        throw new IntegrationException('A IA não devolveu uma resposta completa e válida ou excedeu o limite de chamadas. Nada foi salvo.', 502);
    }
}
