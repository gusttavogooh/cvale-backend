<?php

namespace App\Services\Integrations;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class PublicIntegrationHttp
{
    public const ZARC_CATALOG = 'https://dados.agricultura.gov.br/api/3/action/package_show';

    public const SICOR_CUSTEIO = 'https://olinda.bcb.gov.br/olinda/servico/SICOR/versao/v2/odata/CusteioMunicipioProduto';

    public const MAX_BYTES = 262_144;

    public function json(string $url, array $parameters): array
    {
        if (! in_array($url, [self::ZARC_CATALOG, self::SICOR_CUSTEIO], true)) {
            throw new \LogicException('Apenas contratos públicos fixos são permitidos.');
        }

        $sink = Utils::streamFor(fopen('php://memory', 'w+'));
        $written = 0;
        $exceeded = false;
        $limitedSink = FnStream::decorate($sink, [
            'write' => function (string $chunk) use ($sink, &$written, &$exceeded): int {
                if ($written + strlen($chunk) > self::MAX_BYTES) {
                    $exceeded = true;
                    throw new RuntimeException('Public integration response budget exceeded.');
                }
                $bytes = $sink->write($chunk);
                $written += $bytes;

                return $bytes;
            },
        ]);
        $bodyStream = null;
        try {
            $response = Http::acceptJson()
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->connectTimeout(5)->timeout(20)
                ->withOptions([
                    'allow_redirects' => false,
                    'sink' => $limitedSink,
                    'on_headers' => function (ResponseInterface $response) use (&$exceeded): void {
                        $length = $response->getHeaderLine('Content-Length');
                        if ($length !== '' && (! ctype_digit($length) || (float) $length > self::MAX_BYTES)) {
                            $exceeded = true;
                            throw new RuntimeException('Public integration response budget exceeded.');
                        }
                    },
                ])->get($url, $parameters);

            if (! $response->successful()) {
                $status = $response->status();
                $retry = $response->header('Retry-After');
                $seconds = ctype_digit($retry) ? min(300, max(5, (int) $retry)) : 30;
                throw new PublicProviderException(
                    in_array($status, [401, 403], true) ? 'PUBLIC_PROVIDER_RESTRICTED' : 'PUBLIC_PROVIDER_HTTP',
                    "A fonte pública respondeu HTTP {$status}. A consulta não produziu dados e não será repetida automaticamente.",
                    $seconds,
                );
            }
            if (! preg_match('~\Aapplication/(?:json|[^;\s]+\+json)(?:;|$)~i', $response->header('Content-Type'))) {
                throw PublicProviderException::contract();
            }

            $bodyStream = $response->toPsrResponse()->getBody();
            if ($bodyStream->isSeekable()) {
                $bodyStream->rewind();
            }
            $body = '';
            while (! $bodyStream->eof()) {
                $chunk = $bodyStream->read(min(8192, self::MAX_BYTES - strlen($body) + 1));
                if ($chunk === '' && ! $bodyStream->eof()) {
                    throw PublicProviderException::contract();
                }
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    $exceeded = true;
                    throw new RuntimeException('Public integration response budget exceeded.');
                }
            }
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($payload) || array_is_list($payload)) {
                throw PublicProviderException::contract();
            }

            return ['payload' => $payload, 'sha256' => hash('sha256', $body)];
        } catch (PublicProviderException $error) {
            throw $error;
        } catch (ConnectionException|RequestException|RuntimeException|JsonException $error) {
            if ($exceeded) {
                throw new PublicProviderException('PUBLIC_PROVIDER_BUDGET', 'A resposta excedeu o orçamento de 256 KiB. Nenhum download volumoso é permitido.');
            }
            if ($error instanceof JsonException) {
                throw PublicProviderException::contract();
            }
            throw new PublicProviderException('PUBLIC_PROVIDER_UNAVAILABLE', 'A consulta pública foi interrompida ou está indisponível. Tente novamente manualmente mais tarde.');
        } finally {
            $bodyStream?->close();
            $limitedSink->close();
        }
    }
}
