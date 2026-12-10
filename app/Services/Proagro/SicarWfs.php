<?php

namespace App\Services\Proagro;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;

class SicarWfs
{
    private const BASE_URL = 'https://geoserver.car.gov.br/geoserver/sicar/wfs';

    private const RETRY_KEY = 'sicar:opportunities:retry-at';

    public function ensureNotPaused(): void
    {
        $until = Cache::get(self::RETRY_KEY);
        if (is_int($until) && $until > now()->timestamp) {
            throw new SicarProviderException(
                'O SICAR pediu uma pausa nas consultas. Tente novamente mais tarde.',
                $until - now()->timestamp,
            );
        }
    }

    public function fetch(array $query, int $maxBytes = 1_000_000): array
    {
        $this->ensureNotPaused();
        $slot = $this->acquireSlot();
        $sink = Utils::streamFor();
        $bytesWritten = 0;
        $limitExceeded = false;
        $limitedSink = FnStream::decorate($sink, [
            'write' => function (string $chunk) use ($sink, $maxBytes, &$bytesWritten, &$limitExceeded): int {
                if ($bytesWritten + strlen($chunk) > $maxBytes) {
                    $limitExceeded = true;
                    throw new RuntimeException('SICAR response size limit exceeded.');
                }
                $written = $sink->write($chunk);
                $bytesWritten += $written;

                return $written;
            },
        ]);
        $stream = null;
        try {
            $response = Http::acceptJson()->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false, 'sink' => $limitedSink])
                ->get(self::BASE_URL, [
                    'service' => 'WFS', 'version' => '2.0.0', 'request' => 'GetFeature',
                    'outputFormat' => 'application/json', ...$query,
                ]);
            if (! $response->successful()) {
                throw $this->httpFailure($response);
            }
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(min(65536, $maxBytes - strlen($body) + 1));
                if ($chunk === '' && ! $stream->eof()) {
                    throw new SicarProviderException('A resposta do SICAR foi interrompida.');
                }
                $body .= $chunk;
                if (strlen($body) > $maxBytes) {
                    throw new SicarProviderException('A resposta do SICAR excedeu o limite de tamanho. Aproxime o mapa ou reduza o limite.');
                }
            }
            $value = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($value)) {
                throw new SicarProviderException('O SICAR retornou dados inválidos.');
            }

            return $value;
        } catch (SicarProviderException $error) {
            throw $error;
        } catch (RequestException $error) {
            if ($limitExceeded) {
                throw new SicarProviderException('A resposta do SICAR excedeu o limite de tamanho. Aproxime o mapa ou reduza o limite.');
            }
            if (! $error->response->successful()) {
                throw $this->httpFailure($error->response);
            }
            report($error);
            throw new SicarProviderException('Não foi possível consultar o SICAR. Tente novamente.');
        } catch (ConnectionException $error) {
            if ($limitExceeded) {
                throw new SicarProviderException('A resposta do SICAR excedeu o limite de tamanho. Aproxime o mapa ou reduza o limite.');
            }
            report($error);
            throw new SicarProviderException('Não foi possível consultar o SICAR. Tente novamente.');
        } catch (JsonException) {
            throw new SicarProviderException('O SICAR retornou dados inválidos.');
        } catch (RuntimeException $error) {
            if ($limitExceeded) {
                throw new SicarProviderException('A resposta do SICAR excedeu o limite de tamanho. Aproxime o mapa ou reduza o limite.');
            }
            report($error);
            throw new SicarProviderException('Não foi possível ler a resposta do SICAR. Tente novamente.');
        } finally {
            $stream?->close();
            $limitedSink->close();
            $slot->release();
        }
    }

    public function properties(array $properties): array
    {
        $code = $this->text($properties, 'cod_imovel');
        $status = $this->text($properties, 'status_imovel');
        $state = $this->text($properties, 'uf');
        if ($code === null || strlen($code) > 200 || ! in_array($state, BrazilianStates::ALL, true)
            || ! str_starts_with($code, "{$state}-") || $status === null) {
            throw new SicarProviderException('O SICAR retornou imóveis inconsistentes com a consulta.');
        }
        $municipality = $properties['cod_municipio_ibge'] ?? null;
        if ($municipality !== null) {
            $municipality = $this->countValue($municipality);
            if ($municipality === null || $municipality < 1_000_000 || $municipality > 9_999_999) {
                throw new SicarProviderException('O SICAR retornou um código de município inválido.');
            }
        }

        return [
            'cod_imovel' => $code, 'status_imovel' => $status, 'uf' => $state,
            'dat_criacao' => $this->text($properties, 'dat_criacao'),
            'area' => $this->number($properties, 'area'),
            'condicao' => $this->text($properties, 'condicao'),
            'municipio' => $this->text($properties, 'municipio'),
            'cod_municipio_ibge' => $municipality,
            'm_fiscal' => $this->number($properties, 'm_fiscal'),
            'tipo_imovel' => $this->text($properties, 'tipo_imovel'),
        ];
    }

    public function countValue(mixed $value): ?int
    {
        if ((! is_int($value) && ! is_string($value))
            || ! preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', (string) $value)
            || (float) $value > 2_147_483_647) {
            return null;
        }

        return (int) $value;
    }

    private function acquireSlot(): Lock
    {
        for ($index = 0; $index < 3; $index++) {
            $slot = Cache::lock("sicar:opportunities:slot:{$index}", 45);
            if ($slot->get()) {
                return $slot;
            }
        }

        throw new SicarProviderException('Há consultas ao SICAR em andamento. Aguarde antes de tentar novamente.');
    }

    private function httpFailure(Response $response): SicarProviderException
    {
        $retry = 5;
        if (in_array($response->status(), [429, 503], true)) {
            $header = trim($response->header('Retry-After'));
            $seconds = ctype_digit($header) && strlen($header) <= 9
                ? (int) $header
                : (($header !== '' ? strtotime($header) : false) ?: now()->timestamp + 30) - now()->timestamp;
            $retry = min(3600, max(30, $seconds));
            Cache::put(self::RETRY_KEY, now()->timestamp + $retry, $retry);
        }

        return new SicarProviderException("O SICAR respondeu com HTTP {$response->status()}.", $retry);
    }

    private function text(array $properties, string $key): ?string
    {
        $value = $properties[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || mb_strlen($value, 'UTF-8') > 500
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new SicarProviderException('O SICAR retornou uma propriedade de imóvel inválida.');
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function number(array $properties, string $key): ?float
    {
        $value = $properties[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || ! is_numeric($value) || ! is_finite((float) $value)
            || (float) $value < 0 || (float) $value > 1_000_000_000) {
            throw new SicarProviderException('O SICAR retornou um valor numérico inválido.');
        }

        return (float) $value;
    }
}
