<?php

namespace App\Services;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use XMLReader;

class AnaTelemetry
{
    private const BASE_URL = 'https://telemetriaws1.ana.gov.br/ServiceANA.asmx';

    private const NAMESPACE_MRCS = 'http://MRCS/';

    private const NAMESPACE_DIFFGRAM = 'urn:schemas-microsoft-com:xml-diffgram-v1';

    private const STATES = [
        'AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT',
        'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO',
    ];

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('services.ana.enabled') === true;
    }

    public function catalog(): array
    {
        return $this->cached('catalog', 'catalog', 600, function (): array {
            $xml = $this->fetchXml('ListaEstacoesTelemetricas', [
                'statusEstacoes' => '', 'origem' => '',
            ], 12_000_000);

            return $this->parseCatalog($xml);
        });
    }

    public function readings(array $selection): array
    {
        $catalog = $this->catalog();
        if (! collect($catalog['stations'])->contains('code', $selection['code'])) {
            abort(404, 'A estação não consta no catálogo ANA disponível.');
        }

        $cacheKey = hash('sha256', implode('|', $selection));

        return $this->cached('readings', $cacheKey, 60, function () use ($selection): array {
            $xml = $this->fetchXml('DadosHidrometeorologicos', [
                'codEstacao' => $selection['code'],
                'dataInicio' => $this->anaDate($selection['start']),
                'dataFim' => $this->anaDate($selection['end']),
            ], 8_000_000, true);

            return $this->parseReadings($xml, $selection);
        });
    }

    private function cached(string $scope, string $key, int $ttl, callable $fetch): array
    {
        $cacheKey = "ana:{$scope}:{$key}";
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $retryKey = "ana:{$scope}:retry-at";
        $this->ensureNotPaused($retryKey);
        $lock = Cache::lock("{$cacheKey}:lock", 75);
        if (! $lock->get()) {
            throw new AnaProviderException('Esta consulta ANA já está em andamento. Tente novamente.', 5);
        }

        $slot = null;
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
            $this->ensureNotPaused($retryKey);
            if ($scope === 'readings') {
                $slot = $this->acquireReadingSlot();
            }
            try {
                $value = $fetch();
                Cache::put($cacheKey, $value, $ttl);

                return $value;
            } catch (AnaProviderException $error) {
                Cache::put($retryKey, now()->timestamp + $error->retryAfterSeconds, $error->retryAfterSeconds);
                throw $error;
            }
        } finally {
            $slot?->release();
            $lock->release();
        }
    }

    private function acquireReadingSlot(): Lock
    {
        for ($index = 0; $index < 3; $index++) {
            $slot = Cache::lock("ana:readings:slot:{$index}", 75);
            if ($slot->get()) {
                return $slot;
            }
        }

        throw new AnaProviderException('Há consultas ANA em andamento. Aguarde antes de tentar novamente.', 5);
    }

    private function ensureNotPaused(string $key): void
    {
        $until = Cache::get($key);
        if (is_int($until) && $until > now()->timestamp) {
            throw new AnaProviderException(
                'A consulta à ANA está temporariamente pausada após uma falha.',
                $until - now()->timestamp,
            );
        }
    }

    private function fetchXml(string $operation, array $parameters, int $limit, bool $post = false): string
    {
        $sink = Utils::streamFor();
        $bytesWritten = 0;
        $limitExceeded = false;
        $limitedSink = FnStream::decorate($sink, [
            'write' => function (string $chunk) use ($sink, $limit, &$bytesWritten, &$limitExceeded): int {
                if ($bytesWritten + strlen($chunk) > $limit) {
                    $limitExceeded = true;
                    throw new RuntimeException('ANA response size limit exceeded.');
                }
                $written = $sink->write($chunk);
                $bytesWritten += $written;

                return $written;
            },
        ]);
        $stream = null;
        try {
            $client = Http::accept('text/xml')->connectTimeout(10)->timeout(30)
                ->withOptions(['allow_redirects' => false, 'sink' => $limitedSink]);
            $url = self::BASE_URL.'/'.$operation;
            $response = $post
                ? $client->asForm()->post($url, $parameters)
                : $client->get($url, $parameters);

            if (! $response->successful()) {
                throw new AnaProviderException(
                    "A ANA respondeu com HTTP {$response->status()}.",
                    $this->retryAfter($response),
                );
            }
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(min(65536, $limit - strlen($body) + 1));
                if ($chunk === '' && ! $stream->eof()) {
                    throw new AnaProviderException('A resposta da ANA foi interrompida.');
                }
                $body .= $chunk;
                if (strlen($body) > $limit) {
                    throw new AnaProviderException('A resposta da ANA excedeu o limite de tamanho. Escolha um período menor.');
                }
            }
            if ($body === '' || ! mb_check_encoding($body, 'UTF-8')) {
                throw new AnaProviderException('A ANA não retornou uma resposta UTF-8 válida.');
            }

            return $body;
        } catch (AnaProviderException $error) {
            throw $error;
        } catch (RequestException $error) {
            if (! $error->response->successful()) {
                throw new AnaProviderException(
                    "A ANA respondeu com HTTP {$error->response->status()}.",
                    $this->retryAfter($error->response),
                );
            }
            report($error);
            throw new AnaProviderException('Não foi possível consultar a ANA; tente novamente.');
        } catch (ConnectionException $error) {
            if ($limitExceeded) {
                throw new AnaProviderException('A resposta da ANA excedeu o limite de tamanho. Escolha um período menor.');
            }
            report($error);
            throw new AnaProviderException('Não foi possível consultar a ANA; tente novamente.');
        } catch (RuntimeException $error) {
            if ($limitExceeded) {
                throw new AnaProviderException('A resposta da ANA excedeu o limite de tamanho. Escolha um período menor.');
            }
            report($error);
            throw new AnaProviderException('Não foi possível ler a resposta da ANA; tente novamente.');
        } finally {
            $stream?->close();
            $limitedSink->close();
        }
    }

    private function retryAfter(Response $response): int
    {
        $value = trim($response->header('Retry-After'));
        if ($value !== '' && ctype_digit($value) && strlen($value) <= 9) {
            return max(30, (int) $value);
        }
        $date = $value === '' ? false : strtotime($value);

        return $date === false ? 30 : max(30, $date - now()->timestamp);
    }

    private function parseCatalog(string $xml): array
    {
        $rows = $this->parseRows($xml, true);
        $groups = [];
        $omitted = 0;
        foreach ($rows as $row) {
            if ($row['kind'] === 'error') {
                throw new AnaProviderException($this->providerMessage($row['fields']));
            }
            $fields = $row['fields'];
            $code = $this->optional($fields, 'CodEstacao');
            if ($code === null || ! preg_match('/\A[0-9]{8}\z/', $code)) {
                $omitted++;

                continue;
            }
            $locality = $this->optional($fields, 'Municipio-UF');
            $state = null;
            if ($locality !== null && preg_match('/-([A-Z]{2})\z/', $locality, $match)
                && in_array($match[1], self::STATES, true)) {
                $state = $match[1];
            }
            $groups[$code][] = [
                'code' => $code,
                'name' => $this->optional($fields, 'NomeEstacao'),
                'locality' => $locality,
                'state' => $state,
                'status' => $this->optional($fields, 'StatusEstacao'),
                'river' => $this->optional($fields, 'NomeRio'),
            ];
        }

        $stations = [];
        $merged = 0;
        foreach ($groups as $group) {
            $first = $group[0];
            if (count(array_filter($group, fn (array $item): bool => $item !== $first)) === 0) {
                $stations[] = $first;
                $merged += count($group) - 1;
            } else {
                $omitted += count($group);
            }
        }
        if ($stations === []) {
            throw new AnaProviderException('A ANA não retornou estações com códigos únicos válidos.');
        }

        return [
            'sourceUrl' => self::BASE_URL.'?op=ListaEstacoesTelemetricas',
            'fetchedAt' => now()->utc()->toISOString(),
            'totalRows' => count($rows),
            'mergedRows' => $merged,
            'omittedRows' => $omitted,
            'stations' => $stations,
        ];
    }

    private function parseReadings(string $xml, array $selection): array
    {
        $rows = $this->parseRows($xml, false);
        $errors = array_values(array_filter($rows, fn (array $row): bool => $row['kind'] === 'error'));
        $readings = [];
        $status = 'records';
        if ($errors !== []) {
            if (count($errors) !== 1 || count($rows) !== 1) {
                throw new AnaProviderException('A ANA retornou medições e erros inconsistentes.');
            }
            $message = $this->optional($errors[0]['fields'], 'Error') ?? '';
            if (preg_match('/\ASem dados para esta estação \(Código:\s*([0-9]{1,8})\) no período solicitado!\z/u', $message, $match)
                && str_pad($match[1], 8, '0', STR_PAD_LEFT) === $selection['code']) {
                $status = 'no_data';
            } else {
                throw new AnaProviderException($this->providerMessage($errors[0]['fields']));
            }
        } else {
            foreach ($rows as $row) {
                $fields = $row['fields'];
                $code = $this->optional($fields, 'CodEstacao');
                if ($code === null || ! preg_match('/\A[0-9]{1,8}\z/', $code)
                    || str_pad($code, 8, '0', STR_PAD_LEFT) !== $selection['code']) {
                    throw new AnaProviderException('A ANA retornou medições de uma estação diferente ou sem código.');
                }
                $readings[] = [
                    'observedAt' => $this->optional($fields, 'DataHora'),
                    'discharge' => $this->optional($fields, 'Vazao'),
                    'level' => $this->optional($fields, 'Nivel'),
                    'rainfall' => $this->optional($fields, 'Chuva'),
                ];
            }
        }

        return [
            ...$selection,
            'sourceUrl' => self::BASE_URL.'?op=DadosHidrometeorologicos',
            'fetchedAt' => now()->utc()->toISOString(),
            'status' => $status,
            'readings' => $readings,
        ];
    }

    private function parseRows(string $xml, bool $catalog): array
    {
        $root = $catalog ? 'DataSet' : 'DataTable';
        $container = $catalog ? 'Estacoes' : 'DocumentElement';
        $rowName = $catalog ? 'Table' : 'DadosHidrometereologicos';
        $allowed = $catalog
            ? ['NomeEstacao', 'CodEstacao', 'Municipio-UF', 'StatusEstacao', 'NomeRio', 'Error']
            : ['CodEstacao', 'DataHora', 'Vazao', 'Nivel', 'Chuva', 'Error'];
        $rowLimit = $catalog ? 15000 : 20000;
        $invalid = fn () => new AnaProviderException('A ANA retornou XML incompleto ou em formato não reconhecido.');
        $path = [];
        $rows = [];
        $row = null;
        $field = null;
        $text = '';
        $rootSeen = false;
        $containerSeen = false;
        $inside = function () use (&$path, $root, $container): bool {
            return count($path) >= 3
                && $path[0] === [$root, self::NAMESPACE_MRCS]
                && $path[1] === ['diffgram', self::NAMESPACE_DIFFGRAM]
                && $path[2] === [$container, ''];
        };
        $close = function () use (&$path, &$row, &$field, &$text, &$rows, $rowLimit, $invalid, $inside): void {
            if ($inside() && count($path) === 5 && $row !== null && $field !== null) {
                $row['fields'][$field] = trim($text);
                $field = null;
            }
            if ($inside() && count($path) === 4 && $row !== null) {
                $rows[] = $row;
                if (count($rows) > $rowLimit) {
                    throw new AnaProviderException('A resposta da ANA excedeu o limite de registros suportado.');
                }
                $row = null;
            }
            if ($path === []) {
                throw $invalid();
            }
            array_pop($path);
        };

        $previousErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;
        try {
            if (! $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw $invalid();
            }
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw $invalid();
                }
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    $path[] = [$reader->localName, $reader->namespaceURI];
                    $depth = count($path);
                    if ($depth > 64 || ($depth === 1 && $path[0] !== [$root, self::NAMESPACE_MRCS])) {
                        throw $invalid();
                    }
                    if ($depth === 1) {
                        $rootSeen = true;
                    }
                    if ($depth === 3 && $inside()) {
                        if ($containerSeen) {
                            throw $invalid();
                        }
                        $containerSeen = true;
                    }
                    if ($inside()) {
                        if ($depth === 4) {
                            if ($reader->namespaceURI !== '' || ! in_array($reader->localName, [$rowName, 'ErrorTable'], true)) {
                                throw $invalid();
                            }
                            $row = ['kind' => $reader->localName === 'ErrorTable' ? 'error' : 'item', 'fields' => []];
                        } elseif ($depth === 5 && $row !== null) {
                            if ($reader->namespaceURI !== '') {
                                throw $invalid();
                            }
                            $field = in_array($reader->localName, $allowed, true) ? $reader->localName : null;
                            if ($field !== null && array_key_exists($field, $row['fields'])) {
                                throw $invalid();
                            }
                            $text = '';
                        } elseif ($depth > 5 && $row !== null) {
                            throw $invalid();
                        }
                    }
                    if ($reader->isEmptyElement) {
                        $close();
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    $close();
                } elseif ($field !== null && in_array($reader->nodeType, [
                    XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::WHITESPACE,
                ], true)) {
                    $text .= $reader->value;
                    if (mb_strlen($text) > 2000) {
                        throw $invalid();
                    }
                }
            }
            if (libxml_get_errors() !== [] || ! $rootSeen || ! $containerSeen || $path !== [] || $rows === []) {
                throw $invalid();
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }

        return $rows;
    }

    private function optional(array $fields, string $key): ?string
    {
        $value = $fields[$key] ?? '';

        return $value === '' ? null : $value;
    }

    private function providerMessage(array $fields): string
    {
        $message = $this->optional($fields, 'Error');
        if ($message === null || mb_strlen($message) > 500 || preg_match('/[\x00-\x1f\x7f]/', $message)) {
            return 'A ANA retornou um erro sem descrição válida.';
        }

        return "A ANA informou: {$message}";
    }

    private function anaDate(string $date): string
    {
        return substr($date, 8, 2).'/'.substr($date, 5, 2).'/'.substr($date, 0, 4);
    }
}
