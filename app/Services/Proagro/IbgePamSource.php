<?php

namespace App\Services\Proagro;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;
use RuntimeException;

class IbgePamSource
{
    private const LOCALITIES = 'https://servicodados.ibge.gov.br/api/v1/localidades/municipios?orderBy=nome';

    private const METADATA = 'https://servicodados.ibge.gov.br/api/v3/agregados';

    private const VALUES = 'https://apisidra.ibge.gov.br/values';

    private const MAX_BYTES = 8388608;

    private const UNITS = ['112' => '33', '216' => '1006', '214' => '1017'];

    private float $lastRequest = 0;

    public function __construct(private IbgePamLocations $locations) {}

    /** @return array{index: array, sha256: string} */
    public function municipalities(): array
    {
        $result = $this->fetch(self::LOCALITIES);

        return ['index' => $this->locations->catalog($result['data']), 'sha256' => $result['sha256']];
    }

    /**
     * @param  list<array{key: string, table: string, classification: string, code: string, name: string, caveat: ?string}>  $products
     * @return array{firstYear: int, lastYear: int, sha256: string}
     */
    public function metadata(string $table, array $products): array
    {
        if (! in_array($table, ['1612', '1613'], true) || $products === []) {
            throw new IbgePamException('Tabela ou culturas inválidas para consultar o IBGE.');
        }
        $result = $this->fetch(self::METADATA.'/'.$table.'/metadados');
        $data = $result['data'];
        $period = $data['periodicidade'] ?? null;
        $classes = $data['classificacoes'] ?? null;
        if ((string) ($data['id'] ?? '') !== $table || ! is_array($period)
            || ($period['frequencia'] ?? null) !== 'anual'
            || ! is_int($period['inicio'] ?? null) || ! is_int($period['fim'] ?? null)
            || $period['inicio'] < 1974 || $period['fim'] > 2100 || $period['inicio'] > $period['fim']
            || ! is_array($classes) || ! array_is_list($classes)) {
            throw new IbgePamException('Os metadados da tabela do IBGE estão incompletos ou inválidos.');
        }
        foreach ($products as $product) {
            $classification = null;
            foreach ($classes as $candidate) {
                if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $product['classification']) {
                    if ($classification !== null) {
                        throw new IbgePamException('A classificação da tabela do IBGE está duplicada.');
                    }
                    $classification = $candidate;
                }
            }
            $categories = $classification['categorias'] ?? null;
            if ($product['table'] !== $table || ! is_array($categories) || ! array_is_list($categories)) {
                throw new IbgePamException('A classificação das culturas do IBGE está incompleta.');
            }
            $found = [];
            foreach ($categories as $category) {
                if (is_array($category) && (string) ($category['id'] ?? '') === $product['code']) {
                    $found[] = $category['nome'] ?? null;
                }
            }
            if (count($found) !== 1 || ! is_string($found[0])
                || $this->productKey($found[0]) !== $this->productKey($product['name'])) {
                throw new IbgePamException('O código ou nome de uma cultura não confere com os metadados do IBGE.');
            }
        }

        return ['firstYear' => $period['inicio'], 'lastYear' => $period['fim'], 'sha256' => $result['sha256']];
    }

    /**
     * @param  array{key: string, table: string, classification: string, code: string, name: string, caveat: ?string}  $product
     * @param  list<array{code: string, name: string, state: string, nameKey: string, ambiguous: bool}>  $places
     * @param  list<int>  $years
     * @return array{rows: list<array>, sha256: string, bytes: int}
     */
    public function values(array $product, array $places, array $years): array
    {
        if ($places === [] || count($places) > 100 || $years === [] || count($years) > 30
            || ! in_array($product['table'], ['1612', '1613'], true)
            || ! preg_match('/\A[0-9]{1,8}\z/', $product['code'])
            || ! in_array($product['classification'], ['81', '82'], true)) {
            throw new IbgePamException('Consulta de valores do IBGE fora dos limites permitidos.');
        }
        $byCode = [];
        foreach ($places as $place) {
            if (! preg_match('/\A[0-9]{7}\z/', $place['code']) || isset($byCode[$place['code']])) {
                throw new IbgePamException('Municípios inválidos ou duplicados na consulta ao IBGE.');
            }
            $byCode[$place['code']] = $place;
        }
        foreach ($years as $year) {
            if (! is_int($year) || $year < 1974 || $year > 2100) {
                throw new IbgePamException('Ano inválido na consulta ao IBGE.');
            }
        }
        if (count(array_unique($years)) !== count($years)) {
            throw new IbgePamException('Anos duplicados na consulta ao IBGE.');
        }
        $url = self::VALUES.'/t/'.$product['table'].'/n6/'.implode(',', array_keys($byCode))
            .'/v/112,216,214/p/'.implode(',', $years)
            .'/c'.$product['classification'].'/'.$product['code'].'?formato=json';
        $result = $this->fetch($url);
        $data = $result['data'];
        $expected = count($places) * count($years) * count(self::UNITS);
        $header = $data[0] ?? null;
        if (! array_is_list($data) || count($data) !== $expected + 1 || ! is_array($header)
            || ($header['D1C'] ?? null) !== 'Município (Código)'
            || ($header['D2C'] ?? null) !== 'Variável (Código)'
            || ($header['D3C'] ?? null) !== 'Ano (Código)') {
            throw new IbgePamException('A resposta de valores do IBGE está incompleta ou inválida.');
        }
        $cells = [];
        foreach (array_slice($data, 1) as $row) {
            $code = is_array($row) && is_string($row['D1C'] ?? null) ? $row['D1C'] : '';
            $variable = is_array($row) && is_string($row['D2C'] ?? null) ? $row['D2C'] : '';
            $yearText = is_array($row) && is_string($row['D3C'] ?? null) ? $row['D3C'] : '';
            $place = $byCode[$code] ?? null;
            $placeName = is_array($row) && is_string($row['D1N'] ?? null) ? $row['D1N'] : '';
            if ($place === null || ! preg_match('/\A(.+) \(([A-Z]{2})\)\z/u', $placeName, $match)
                || NormalizedText::key($match[1]) !== $place['nameKey'] || $match[2] !== $place['state']
                || ($row['NC'] ?? null) !== '6' || ! isset(self::UNITS[$variable])
                || ($row['MC'] ?? null) !== self::UNITS[$variable]
                || ! preg_match('/\A[0-9]{4}\z/', $yearText) || ! in_array((int) $yearText, $years, true)
                || ($row['D4C'] ?? null) !== $product['code'] || ! is_string($row['D4N'] ?? null)
                || $this->productKey($row['D4N']) !== $this->productKey($product['name'])
                || isset($cells[$code][$yearText][$variable])) {
                throw new IbgePamException('Uma linha do IBGE contém município, cultura, ano, unidade ou variável inválidos.');
            }
            $cells[$code][$yearText][$variable] = $this->value($row['V'] ?? null);
        }

        $rows = [];
        sort($years, SORT_NUMERIC);
        ksort($byCode, SORT_STRING);
        foreach ($byCode as $code => $place) {
            foreach ($years as $year) {
                $values = $cells[$code][(string) $year] ?? [];
                if (count($values) !== count(self::UNITS)) {
                    throw new IbgePamException('Uma safra do IBGE não contém todas as variáveis esperadas.');
                }
                $yield = $values['112'];
                $rows[] = [
                    'municipality_code' => (string) $code,
                    'crop_key' => $product['key'],
                    'year' => $year,
                    'yield_kg_ha' => $yield['number'] !== null && $yield['number'] > 0 ? $yield['number'] : null,
                    'harvested_area_ha' => $values['216']['number'],
                    'production_t' => $values['214']['number'],
                    'yield_symbol' => $yield['number'] !== null && $yield['number'] > 0 ? null : ($yield['symbol'] ?? '-'),
                ];
            }
        }

        return ['rows' => $rows, 'sha256' => $result['sha256'], 'bytes' => $result['bytes']];
    }

    /** @return array{number: ?float, symbol: ?string} */
    private function value(mixed $raw): array
    {
        if (! is_string($raw)) {
            throw new IbgePamException('O IBGE retornou um valor inválido.');
        }
        $text = trim($raw);
        if (in_array($text, ['-', '..', '...', 'X'], true)) {
            return ['number' => null, 'symbol' => $text];
        }
        if (! preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $text)
            || ! is_finite((float) $text) || (float) $text > 1000000000000) {
            throw new IbgePamException('O IBGE retornou um valor numérico inválido.');
        }

        return ['number' => (float) $text, 'symbol' => null];
    }

    private function productKey(string $name): string
    {
        return NormalizedText::key(str_replace('*', '', $name));
    }

    /** @return array{data: array, sha256: string, bytes: int} */
    private function fetch(string $url): array
    {
        $delay = 0.2 - (microtime(true) - $this->lastRequest);
        if ($delay > 0) {
            usleep((int) ($delay * 1000000));
        }
        $this->lastRequest = microtime(true);
        $sink = Utils::streamFor();
        $bytesWritten = 0;
        $limitExceeded = false;
        $limitedSink = FnStream::decorate($sink, [
            'write' => function (string $chunk) use ($sink, &$bytesWritten, &$limitExceeded): int {
                if ($bytesWritten + strlen($chunk) > self::MAX_BYTES) {
                    $limitExceeded = true;
                    throw new RuntimeException('IBGE response size limit exceeded.');
                }
                $written = $sink->write($chunk);
                $bytesWritten += $written;

                return $written;
            },
        ]);
        $stream = null;
        try {
            $response = Http::acceptJson()->connectTimeout(8)->timeout(45)
                ->withOptions(['allow_redirects' => false, 'sink' => $limitedSink])->get($url);
            if (! $response->successful()) {
                throw new IbgePamException('O IBGE respondeu com HTTP '.$response->status().'.');
            }
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(min(65536, self::MAX_BYTES - strlen($body) + 1));
                if ($chunk === '' && ! $stream->eof()) {
                    throw new IbgePamException('A resposta do IBGE foi interrompida.');
                }
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    throw new IbgePamException('A resposta do IBGE excedeu o limite de tamanho.');
                }
            }
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new IbgePamException('O IBGE retornou JSON em formato inválido.');
            }

            return ['data' => $data, 'sha256' => hash('sha256', $body), 'bytes' => strlen($body)];
        } catch (IbgePamException $error) {
            throw $error;
        } catch (RequestException|ConnectionException $error) {
            throw new IbgePamException(
                $limitExceeded ? 'A resposta do IBGE excedeu o limite de tamanho.' : 'Não foi possível consultar o IBGE.',
                previous: $error,
            );
        } catch (JsonException $error) {
            throw new IbgePamException('O IBGE retornou JSON inválido.', previous: $error);
        } catch (RuntimeException $error) {
            throw new IbgePamException(
                $limitExceeded ? 'A resposta do IBGE excedeu o limite de tamanho.' : 'Não foi possível ler a resposta do IBGE.',
                previous: $error,
            );
        } finally {
            $stream?->close();
            $limitedSink->close();
        }
    }
}
