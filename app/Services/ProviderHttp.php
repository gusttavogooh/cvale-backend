<?php

namespace App\Services;

use App\Exceptions\IntegrationException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

class ProviderHttp
{
    public const TRANSPORT_FAILURE = 'Não foi possível consultar a fonte externa.';

    /** @return array{status: int, body: string, retryAfter: ?string, contentType: string} */
    public function post(
        string $url,
        array $data,
        array $headers = [],
        int $maxBytes = 1048576,
        int $timeout = 20,
        bool $form = false,
        array $attachments = [],
    ): array {
        $result = $this->many(['request' => [
            ...compact('url', 'data', 'headers', 'maxBytes', 'timeout', 'form', 'attachments'), 'method' => 'POST',
        ]])['request'];
        if ($result['error'] !== null) {
            throw new IntegrationException($result['error']);
        }

        return $result['response'];
    }

    /** @return array{status: int, body: string, retryAfter: ?string, contentType: string} */
    public function get(
        string $url,
        array|string $query = [],
        array $headers = [],
        int $maxBytes = 1048576,
        int $timeout = 8,
    ): array {
        $result = $this->many(['request' => compact('url', 'query', 'headers', 'maxBytes', 'timeout')])['request'];
        if ($result['error'] !== null) {
            throw new IntegrationException($result['error']);
        }

        return $result['response'];
    }

    /**
     * @param  array<string, array{url: string, query?: array|string, headers?: array, maxBytes?: int, timeout?: int, method?: string, data?: array, form?: bool, attachments?: array}>  $requests
     * @return array<string, array{response: ?array{status: int, body: string, retryAfter: ?string, contentType: string}, error: ?string}>
     */
    public function many(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $sinks = [];
        $states = [];
        try {
            foreach ($requests as $key => $request) {
                $resource = fopen('php://temp/maxmemory:262144', 'w+');
                if ($resource === false) {
                    throw new IntegrationException('Não foi possível preparar a consulta externa.');
                }
                $stream = Utils::streamFor($resource);
                $state = (object) ['written' => 0, 'tooLarge' => false];
                $states[$key] = $state;
                $limit = $request['maxBytes'] ?? 1048576;
                $sinks[$key] = FnStream::decorate($stream, [
                    'write' => function (string $chunk) use ($stream, $state, $limit): int {
                        if ($state->written + strlen($chunk) > $limit) {
                            $state->tooLarge = true;

                            return 0;
                        }
                        $bytes = $stream->write($chunk);
                        $state->written += $bytes;

                        return $bytes;
                    },
                ]);
            }
            $responses = Http::pool(function (Pool $pool) use ($requests, $sinks): void {
                foreach ($requests as $key => $request) {
                    $pending = $pool->as($key)->acceptJson()->withHeaders($request['headers'] ?? [])
                        ->withUserAgent('CvaleProagro/1.0')->connectTimeout(3)
                        ->timeout($request['timeout'] ?? 8)->withoutRedirecting()
                        ->withOptions(['sink' => $sinks[$key], 'proxy' => '', 'verify' => true, 'debug' => false]);
                    if ($request['form'] ?? false) {
                        $pending->asForm();
                    }
                    foreach ($request['attachments'] ?? [] as $attachment) {
                        $pending->attach($attachment['name'], $attachment['contents'], $attachment['filename'], [
                            'Content-Type' => $attachment['contentType'],
                        ]);
                    }
                    if (($request['method'] ?? 'GET') === 'POST') {
                        $pending->post($request['url'], $request['data'] ?? []);
                    } else {
                        $pending->get($request['url'], $request['query'] ?? []);
                    }
                }
            }, 6);
            $results = [];
            foreach ($requests as $key => $request) {
                $response = $responses[$key] ?? null;
                if (! $response instanceof Response && ! $response instanceof ConnectionException
                    && ! $response instanceof TransferException) {
                    if ($response instanceof Throwable) {
                        throw $response;
                    }
                    throw new LogicException('A consulta externa não produziu uma resposta válida.');
                }
                $body = $response instanceof Response ? $response->body() : null;
                $tooLarge = $states[$key]->tooLarge
                    || ($body !== null && strlen($body) > ($request['maxBytes'] ?? 1048576));
                if (! $response instanceof Response || $tooLarge) {
                    Log::warning('Consulta externa interrompida.', [
                        'stage' => $tooLarge ? 'response_limit' : 'transport',
                        'host' => parse_url($request['url'], PHP_URL_HOST),
                    ]);
                    $results[$key] = ['response' => null, 'error' => $tooLarge
                        ? 'A resposta da fonte excedeu o limite permitido.'
                        : self::TRANSPORT_FAILURE];

                    continue;
                }
                $results[$key] = [
                    'response' => [
                        'status' => $response->status(), 'body' => $body,
                        'retryAfter' => $response->header('Retry-After') ?: null,
                        'contentType' => $response->header('Content-Type'),
                    ],
                    'error' => null,
                ];
            }

            return $results;
        } finally {
            foreach ($sinks as $sink) {
                $sink->close();
            }
        }
    }
}
