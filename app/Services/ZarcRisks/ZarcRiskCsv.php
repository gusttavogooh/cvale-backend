<?php

namespace App\Services\ZarcRisks;

use Generator;

class ZarcRiskCsv
{
    public function rows(string $path, array $manifest): Generator
    {
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new ZarcRiskException('ZARC_FILE_MISSING', 'O CSV privado não está disponível.');
        }
        $bytes = 0;
        $count = 0;
        $started = hrtime(true);
        $hash = hash_init('sha256');
        try {
            if (! flock($handle, LOCK_SH) || fstat($handle)['size'] !== $manifest['csvBytes']) {
                throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'O tamanho do CSV não corresponde à aquisição completa esperada.');
            }
            $header = $this->line($handle, $hash, $bytes, $manifest['csvBytes']);
            if ($header === null || ! str_starts_with($header, "\xEF\xBB\xBF")
                || $this->fields(substr($header, 3)) !== ZarcRiskContract::HEADER) {
                throw new ZarcRiskException('ZARC_HEADER_CHANGED', 'Os cabeçalhos, a ordem ou a codificação do CSV diferem do contrato verificado.');
            }
            while (($line = $this->line($handle, $hash, $bytes, $manifest['csvBytes'])) !== null) {
                $fields = $this->fields($line);
                if (count($fields) !== count(ZarcRiskContract::HEADER)) {
                    throw new ZarcRiskException('ZARC_ROW_INVALID', 'Uma linha não contém todos os 55 campos oficiais.');
                }
                $row = array_combine(ZarcRiskContract::HEADER, $fields);
                $count++;
                if ($count > ZarcRiskContract::MAX_ROWS
                    || ($count % 500 === 0 && (hrtime(true) - $started) / 1_000_000_000 > ZarcRiskContract::MAX_IMPORT_SECONDS)) {
                    throw new ZarcRiskException('ZARC_IMPORT_BUDGET', 'O limite de três milhões de linhas ou quinze minutos foi atingido; a versão publicada não foi alterada.');
                }
                yield $this->record($row, $count, $manifest['seasonStart']);
            }
            $sha256 = hash_final($hash);
            if ($count === 0 || $bytes !== $manifest['csvBytes'] || ! hash_equals($manifest['csvSha256'], $sha256)
                || fstat($handle)['size'] !== $bytes) {
                throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'O CSV não passou pela verificação integral de tamanho, linhas e SHA-256.');
            }

            return ['rows' => $count, 'bytes' => $bytes, 'sha256' => $sha256];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function line($handle, $hash, int &$bytes, int $expectedBytes): ?string
    {
        $line = fgets($handle, ZarcRiskContract::MAX_LINE_BYTES + 1);
        if ($line === false) {
            if (! feof($handle)) {
                throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'A leitura do CSV foi interrompida.');
            }

            return null;
        }
        $bytes += strlen($line);
        hash_update($hash, $line);
        if ($bytes > $expectedBytes || strlen($line) >= ZarcRiskContract::MAX_LINE_BYTES || ! str_ends_with($line, "\n")) {
            throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'Linha excessiva ou final de arquivo truncado; nenhum snapshot foi publicado.');
        }
        $line = str_ends_with($line, "\r\n") ? substr($line, 0, -2) : substr($line, 0, -1);
        if ($line === '' || ! mb_check_encoding($line, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $line)) {
            throw new ZarcRiskException('ZARC_ROW_INVALID', 'Linha vazia, codificação inválida ou caractere de controle no CSV.');
        }

        return $line;
    }

    private function fields(string $line): array
    {
        $state = 'start';
        for ($index = 0, $length = strlen($line); $index < $length; $index++) {
            $character = $line[$index];
            if ($state === 'quoted') {
                if ($character === '"') {
                    $state = 'closed';
                }
            } elseif ($state === 'closed') {
                if ($character === '"') {
                    $state = 'quoted';
                } elseif ($character === ';') {
                    $state = 'start';
                } else {
                    throw new ZarcRiskException('ZARC_ROW_INVALID', 'Aspas ou separadores inválidos no CSV.');
                }
            } elseif ($character === ';') {
                $state = 'start';
            } elseif ($character === '"' && $state === 'start') {
                $state = 'quoted';
            } elseif ($character === '"') {
                throw new ZarcRiskException('ZARC_ROW_INVALID', 'Aspas não escapadas no CSV.');
            } else {
                $state = 'unquoted';
            }
        }
        if ($state === 'quoted') {
            throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'Uma linha do CSV termina com aspas abertas.');
        }

        return str_getcsv($line, ';', '"', '');
    }

    private function record(array $row, int $ordinal, int $season): array
    {
        if ($row['SafraIni'] !== (string) $season || $row['SafraFin'] !== (string) ($season + 1)
            || ! ZarcRiskContract::validCode($row['Cod_Cultura'])
            || ! array_key_exists($row['Cod_Ciclo'], ZarcRiskContract::CYCLES)
            || ! array_key_exists($row['Cod_Solo'], ZarcRiskContract::SOILS)
            || ! ZarcRiskContract::validMunicipality($row['geocodigo'])
            || ! in_array($row['UF'], ZarcRiskContract::STATES, true)
            || ! in_array($row['Cod_Clima'], ZarcRiskContract::CLIMATES, true)
            || ! in_array($row['Cod_Outros_Manejos'], ZarcRiskContract::MANAGEMENTS, true)
            || ($row['Cod_NM'] !== '' && ! in_array($row['Cod_NM'], ZarcRiskContract::MANAGEMENT_LEVELS, true))) {
            throw new ZarcRiskException('ZARC_ROW_INVALID', 'Safra, localidade ou códigos de uma linha não correspondem ao contrato verificado.');
        }
        $periods = [];
        for ($period = 1; $period <= 36; $period++) {
            $value = $row['dec'.$period];
            if (! in_array($value, ZarcRiskContract::PERIOD_VALUES, true)) {
                throw new ZarcRiskException('ZARC_PERIOD_VALUE_UNVERIFIED', 'A fonte contém um valor de decêndio ainda não verificado; a versão publicada não foi alterada.');
            }
            $periods[] = $value;
        }

        return [
            'source_row' => $ordinal,
            'crop_code' => $row['Cod_Cultura'],
            'crop_name' => $this->text($row['Nome_cultura'], 200),
            'cycle_code' => $row['Cod_Ciclo'],
            'soil_code' => $row['Cod_Solo'],
            'municipality_code' => $row['geocodigo'],
            'state' => $row['UF'],
            'municipality_name' => $this->text($row['municipio'], 200, true),
            'climate_code' => $row['Cod_Clima'],
            'climate_name' => $this->text($row['Nome_Clima'], 200),
            'management_code' => $row['Cod_Outros_Manejos'],
            'management_name' => $this->text($row['Nome_Outros_Manejos'], 200),
            'productivity_classification' => $this->text($row['Produtividade'], 100, true),
            'management_level_code' => $row['Cod_NM'] === '' ? null : $row['Cod_NM'],
            'sicor_municipality_code' => $this->optionalCode($row['Cod_Munic'], 1, 6),
            'mesoregion_code' => $this->optionalCode($row['Cod_Meso'], 2, 2),
            'microregion_code' => $this->optionalCode($row['Cod_Micro'], 3, 3),
            'ordinance' => $this->text($row['Portaria'], 200),
            'period_values' => json_encode($periods, JSON_THROW_ON_ERROR),
        ];
    }

    private function text(string $value, int $limit, bool $nullable = false): ?string
    {
        if ($nullable && $value === '') {
            return null;
        }
        if (trim($value) === '' || mb_strlen($value) > $limit || str_contains($value, "\xEF\xBB\xBF")) {
            throw new ZarcRiskException('ZARC_ROW_INVALID', 'Um campo textual está vazio ou fora dos limites verificados.');
        }

        return $value;
    }

    private function optionalCode(string $value, int $minimum, int $maximum): ?string
    {
        if ($value === '') {
            return null;
        }
        if (! preg_match('/\A[0-9]{'.$minimum.','.$maximum.'}\z/', $value)) {
            throw new ZarcRiskException('ZARC_ROW_INVALID', 'Um código regional ou SICOR não mantém o formato textual esperado.');
        }

        return $value;
    }
}
