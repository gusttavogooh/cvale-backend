<?php

namespace App\Services\Proagro;

use stdClass;
use UnexpectedValueException;

class IbgePamLocations
{
    /**
     * @return array{byCode: array<string, array>, byName: array<string, list<string>>}
     */
    public function catalog(array $payload): array
    {
        if (! array_is_list($payload) || count($payload) < 5000 || count($payload) > 10000) {
            throw new IbgePamException('O catálogo nacional de municípios do IBGE está incompleto ou inválido.');
        }
        $records = [];
        $names = [];
        foreach ($payload as $item) {
            $code = is_array($item) && (is_int($item['id'] ?? null) || is_string($item['id'] ?? null))
                ? (string) $item['id'] : '';
            $name = is_array($item) && is_string($item['nome'] ?? null) ? trim($item['nome']) : '';
            $state = is_array($item) ? ($item['regiao-imediata']['regiao-intermediaria']['UF']['sigla'] ?? null) : null;
            $key = NormalizedText::key($name);
            if (! preg_match('/\A[0-9]{7}\z/', $code) || $name === '' || mb_strlen($name) > 200
                || $key === '' || strlen($key) > 200 || ! is_string($state)
                || ! in_array($state, BrazilianStates::ALL, true) || isset($records[$code])) {
                throw new IbgePamException('O catálogo nacional do IBGE contém um município inválido ou duplicado.');
            }
            $records[$code] = ['code' => $code, 'name' => $name, 'state' => $state, 'nameKey' => $key];
            $names[$state.'|'.$key][] = $code;
        }
        foreach ($records as &$record) {
            $record['ambiguous'] = count($names[$record['state'].'|'.$record['nameKey']]) > 1;
        }
        unset($record);

        return ['byCode' => $records, 'byName' => $names];
    }

    /**
     * @param  list<array{code: string, name: string, state: string, nameKey: string, ambiguous: bool}>  $records
     * @return array{byCode: array<string, array>, byName: array<string, list<string>>}
     */
    public function index(array $records): array
    {
        $byCode = [];
        $byName = [];
        foreach ($records as $record) {
            $byCode[$record['code']] = $record;
            $byName[$record['state'].'|'.$record['nameKey']][] = $record['code'];
        }

        return compact('byCode', 'byName');
    }

    /**
     * @param  array{byCode: array<string, array>, byName: array<string, list<string>>}  $index
     * @return array{place: ?array, reason: ?string}
     */
    public function resolve(stdClass $operation, array $index): array
    {
        $source = $operation->dados_origem === null
            ? [] : json_decode($operation->dados_origem, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($source)) {
            throw new UnexpectedValueException('Os dados de origem da operação são inválidos.');
        }
        $rawCode = $source['cod_mun_ibge'] ?? null;
        $code = is_string($rawCode) || is_int($rawCode) ? trim((string) $rawCode) : '';
        $city = is_string($operation->cidade) ? trim($operation->cidade) : '';
        $state = is_string($operation->uf) ? mb_strtoupper(trim($operation->uf)) : '';
        $cityKey = NormalizedText::key($city);
        if ($city !== '' && $cityKey === '') {
            return ['place' => null, 'reason' => 'Município inválido na operação.'];
        }
        if ($rawCode !== null && $code === '' && $rawCode !== '') {
            return ['place' => null, 'reason' => 'Código IBGE do município inválido na operação.'];
        }
        if ($code !== '') {
            if (! preg_match('/\A[0-9]{7}\z/', $code)) {
                return ['place' => null, 'reason' => 'Código IBGE do município inválido na operação.'];
            }
            $place = $index['byCode'][$code] ?? null;
            if ($place === null) {
                return ['place' => null, 'reason' => 'Município fora da base do IBGE importada.'];
            }
            if (($state !== '' && $state !== $place['state'])
                || ($cityKey !== '' && $cityKey !== $place['nameKey'])) {
                return ['place' => null, 'reason' => 'Código IBGE, município e UF da operação não conferem.'];
            }

            return ['place' => $place, 'reason' => null];
        }
        if ($cityKey === '' || ! in_array($state, BrazilianStates::ALL, true)) {
            return ['place' => null, 'reason' => 'Informe município e UF, ou o código IBGE, na operação.'];
        }
        $codes = $index['byName'][$state.'|'.$cityKey] ?? [];
        if (count($codes) !== 1 || ($index['byCode'][$codes[0]]['ambiguous'] ?? false)) {
            $reason = $codes === []
                ? 'Município não identificado na base do IBGE importada.'
                : 'Nome do município ambíguo; informe o código IBGE na operação.';

            return ['place' => null, 'reason' => $reason];
        }

        return ['place' => $index['byCode'][$codes[0]], 'reason' => null];
    }
}
