<?php

namespace App\Services\Proagro;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use ZipArchive;

class Spreadsheet
{
    private const REQUIRED_HEADERS = [
        'nome_central', 'ref_bacen', 'cooperativa', 'valor_contratado', 'nome_associado',
        'cpf_cnpj', 'cultura', 'cidade', 'uf', 'data_final_plantio', 'data_de_vencimento',
        'area_financiada', 'data_inicio_de_plantio', 'nom_cooperativa', 'des_ciclo_cultivar',
        'num_gleba', 'geometry_wkt',
    ];

    private const MAX_EXPANDED_BYTES = 256 * 1024 * 1024;

    public function __construct(private Geometry $geometry) {}

    /**
     * @return array{rows: int, operations: array<string, array<string, mixed>>, plots: array<string, array<string, array<string, mixed>>>, errors: array, warnings: array, ignoredRows: int}
     */
    public function read(string $path): array
    {
        $this->validateArchive($path);
        $reader = new Xlsx;
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        try {
            $names = $reader->listWorksheetNames($path);
            if ($names === []) {
                throw new InvalidArgumentException('A planilha não contém abas.');
            }
            $reader->setLoadSheetsOnly($names[0]);
            $workbook = $reader->load($path);
        } catch (SpreadsheetException $exception) {
            throw new InvalidArgumentException(
                'Não foi possível abrir a planilha. Verifique se o arquivo é um .xlsx válido e não está corrompido ou protegido por senha.',
                previous: $exception,
            );
        }

        try {
            return $this->readWorksheet($workbook->getSheet(0), $workbook->getExcelCalendar());
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private function validateArchive(string $path): void
    {
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            throw new InvalidArgumentException('Não foi possível abrir a planilha. Verifique se o arquivo é um .xlsx válido.');
        }

        try {
            if ($archive->locateName('[Content_Types].xml') === false
                || $archive->locateName('xl/workbook.xml') === false
                || $archive->numFiles > 5000) {
                throw new InvalidArgumentException('O arquivo não é uma planilha .xlsx válida.');
            }
            $total = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if ($entry === false || ! isset($entry['size'])) {
                    throw new InvalidArgumentException('Não foi possível verificar o conteúdo da planilha.');
                }
                $total += $entry['size'];
                if ($total > self::MAX_EXPANDED_BYTES) {
                    throw new InvalidArgumentException('O conteúdo descompactado da planilha excede o limite de 256 MiB.');
                }
            }
        } finally {
            $archive->close();
        }
    }

    private function readWorksheet(Worksheet $worksheet, int $calendar): array
    {
        $columnCount = Coordinate::columnIndexFromString($worksheet->getHighestDataColumn());
        if ($columnCount > 512) {
            throw new InvalidArgumentException('A primeira aba da planilha contém mais de 512 colunas.');
        }
        $headers = [];
        for ($column = 1; $column <= $columnCount; $column++) {
            $name = mb_strtolower($this->text($this->cellValue($worksheet->getCell([$column, 1]), 1)));
            if ($name === '') {
                continue;
            }
            if (in_array($name, $headers, true)) {
                throw new InvalidArgumentException('A planilha contém colunas repetidas: '.$name.'.');
            }
            $headers[$column] = $name;
        }
        $missing = array_diff(self::REQUIRED_HEADERS, $headers);
        if ($missing !== []) {
            throw new InvalidArgumentException('Colunas obrigatórias ausentes: '.implode(', ', $missing));
        }

        $operations = [];
        $plots = [];
        $errors = [];
        $warnings = [];
        $rows = 0;
        $ignoredRows = 0;
        for ($rowNumber = 2; $rowNumber <= $worksheet->getHighestDataRow(); $rowNumber++) {
            $row = [];
            $hasValue = false;
            foreach ($headers as $column => $name) {
                $value = $this->cellValue($worksheet->getCell([$column, $rowNumber]), $rowNumber);
                $row[$name] = $value;
                $hasValue = $hasValue || $this->text($value) !== '';
            }
            if (! $hasValue) {
                continue;
            }
            $rows++;
            $previousErrors = count($errors);
            $originValue = mb_strtolower($this->text($row['origem_registro'] ?? null));
            $origin = $originValue === 'risco_clim' ? 'risco_clim' : 'bacen';
            $reference = $this->reference($row['ref_bacen'] ?? null);
            $sourceId = $this->reference($row['id_operacao_origem'] ?? null);
            $name = $this->text($row['nome_associado'] ?? null);
            $document = $this->text($row['cpf_cnpj'] ?? null);
            $culture = $this->text($row['cultura'] ?? null);
            $plotNumber = $this->reference($row['num_gleba'] ?? null);
            $geometry = $this->text($row['geometry_wkt'] ?? null);
            $sourceRecordsText = $this->text($row['registros_origem'] ?? null);
            $operationId = $origin === 'risco_clim' ? $sourceId : $reference;

            if ($originValue !== '' && ! in_array($originValue, ['bacen', 'risco_clim'], true)) {
                $errors[] = $this->issue($rowNumber, 'origem_registro', 'Origem de operação desconhecida.', 'Use bacen ou risco_clim.');
            }
            $required = $origin === 'risco_clim'
                ? ['id_operacao_origem' => $sourceId, 'registros_origem' => $sourceRecordsText]
                : ['ref_bacen' => $reference, 'nome_associado' => $name, 'cpf_cnpj' => $document];
            $required += ['cultura' => $culture, 'num_gleba' => $plotNumber, 'geometry_wkt' => $geometry];
            foreach ($required as $field => $value) {
                if ($value === '') {
                    $errors[] = $this->issue($rowNumber, $field, 'Campo obrigatório não informado.', "Preencha a coluna {$field}.");
                }
            }
            foreach ([
                'ref_bacen' => 100, 'id_operacao_origem' => 100, 'num_gleba' => 100,
                'nome_central' => 255, 'cooperativa' => 100, 'nom_cooperativa' => 255,
                'nome_associado' => 255, 'cpf_cnpj' => 64, 'cultura' => 255,
                'cidade' => 255, 'uf' => 2, 'des_ciclo_cultivar' => 255,
            ] as $field => $limit) {
                if (mb_strlen($this->text($row[$field] ?? null)) > $limit) {
                    $errors[] = $this->issue($rowNumber, $field, 'O valor excede o tamanho permitido.', "Informe no máximo {$limit} caracteres.");
                }
            }
            if ($geometry !== '' && $this->geometry->parse($geometry) === null) {
                $errors[] = $this->issue($rowNumber, 'geometry_wkt', 'Estrutura ou coordenadas da geometria WKT inválidas.', 'Informe um POLYGON ou MULTIPOLYGON fechado, com coordenadas WGS84 (SRID 4326).');
            }

            $area = $this->number($row['area_financiada'] ?? null);
            $contracted = $this->number($row['valor_contratado'] ?? null);
            $released = $this->number($row['valor_liberado'] ?? null);
            if ($area === null) {
                $errors[] = $this->issue($rowNumber, 'area_financiada', 'Área financiada ausente ou inválida.', 'Informe um número não negativo.');
            }
            foreach (['valor_contratado' => $contracted, 'valor_liberado' => $released] as $field => $number) {
                if ($this->text($row[$field] ?? null) !== '' && $number === null) {
                    $errors[] = $this->issue($rowNumber, $field, 'Valor inválido.', 'Informe um número não negativo ou deixe o campo vazio.');
                }
            }

            $dates = [];
            $dateFields = ['data_inicio_de_plantio', 'data_final_plantio', 'data_de_vencimento'];
            if ($origin === 'risco_clim') {
                $dateFields[] = 'data_inicio_colheita';
                if ($reference !== '' || $name !== '' || $document !== '' || $this->text($row['valor_contratado'] ?? null) !== '') {
                    $errors[] = $this->issue($rowNumber, 'origem_registro', 'A origem risco_clim não deve preencher identidade Bacen ou valor contratado sem conciliação.', 'Mantenha esses campos vazios; o identificador e o valor liberado possuem colunas próprias.');
                }
            }
            foreach ($dateFields as $field) {
                $value = $row[$field] ?? null;
                $dates[$field] = $this->date($value, $calendar);
                if ($this->text($value) !== '' && $dates[$field] === null) {
                    $errors[] = $this->issue($rowNumber, $field, 'Data inválida.', 'Informe uma data válida ou deixe o campo vazio.');
                }
            }

            $sourceRecords = null;
            if ($sourceRecordsText !== '' && $operationId !== '' && $plotNumber !== '') {
                try {
                    $sourceRecords = $this->sourceRecords($sourceRecordsText, $origin, $operationId, $plotNumber);
                } catch (JsonException) {
                    $errors[] = $this->issue($rowNumber, 'registros_origem', 'Os registros de origem não contêm JSON válido.', 'Use os registros originais correspondentes à operação e gleba.');
                } catch (InvalidArgumentException $exception) {
                    $errors[] = $this->issue($rowNumber, 'registros_origem', $exception->getMessage(), 'Use os registros originais correspondentes à operação e gleba.');
                }
            }
            if (count($errors) > $previousErrors) {
                continue;
            }

            $key = $origin.':'.$operationId;
            $previous = $operations[$key] ?? null;
            if ($origin === 'bacen' && $previous !== null
                && $this->identity($previous['associado_nome'], $previous['cpf_cnpj']) !== $this->identity($name, $document)) {
                $errors[] = $this->issue($rowNumber, 'ref_bacen', "A referência Bacen {$reference} está vinculada a associados diferentes na planilha.", 'Confira o nome e o CPF/CNPJ das linhas com a mesma referência.');

                continue;
            }

            $sourceData = $origin === 'risco_clim' ? [
                'cod_mun_ibge' => $this->nullableText($this->reference($row['cod_mun_ibge'] ?? null)),
                'des_seguro_categoria' => $this->nullableText($this->text($row['des_seguro_categoria'] ?? null)),
                'ano_mes_liberacao' => $this->nullableText($this->reference($row['ano_mes_liberacao'] ?? null)),
                'data_inicio_colheita' => $dates['data_inicio_colheita'],
                'ciclo_producao' => $this->nullableText($this->text($row['ciclo_producao'] ?? null)),
            ] : null;
            $operation = [
                'ref_bacen' => $this->nullableText($reference),
                'central' => $this->nullableText($this->text($row['nome_central'] ?? null)),
                'cooperativa_codigo' => $this->nullableText($this->reference($row['cooperativa'] ?? null)),
                'cooperativa_nome' => $this->nullableText($this->text($row['nom_cooperativa'] ?? null)),
                'associado_nome' => $this->nullableText($name),
                'cpf_cnpj' => $this->nullableText($document),
                'cpf_cnpj_normalizado' => $this->nullableText(preg_replace('/\D+/', '', $document)),
                'cultura' => $culture,
                'cidade' => $this->nullableText($this->text($row['cidade'] ?? null)),
                'uf' => $this->nullableText(mb_strtoupper($this->text($row['uf'] ?? null))),
                'valor_contratado' => $origin === 'risco_clim' ? null : $contracted,
                'area_financiada' => $area,
                'data_inicio_plantio' => $dates['data_inicio_de_plantio'],
                'data_final_plantio' => $dates['data_final_plantio'],
                'data_vencimento' => $dates['data_de_vencimento'],
                'ciclo_cultivar' => $this->nullableText($this->text($row['des_ciclo_cultivar'] ?? null)),
                'origem_registro' => $origin === 'risco_clim' ? $origin : null,
                'id_operacao_origem' => $origin === 'risco_clim' ? $sourceId : null,
                'valor_liberado' => $origin === 'risco_clim' ? $released : null,
                'dados_origem' => $sourceData,
                'source_row' => $rowNumber,
            ];
            if ($origin === 'risco_clim' && $previous !== null) {
                foreach (['cultura', 'cidade', 'uf', 'area_financiada', 'valor_liberado', 'data_inicio_plantio', 'data_final_plantio', 'data_vencimento', 'dados_origem'] as $field) {
                    if ($previous[$field] !== $operation[$field]) {
                        $errors[] = $this->issue($rowNumber, 'id_operacao_origem', 'A mesma operação de origem possui dados operacionais divergentes.', 'Confira os dados compartilhados por todas as glebas da operação.');

                        continue 2;
                    }
                }
            }
            $operations[$key] ??= $operation;
            $previousPlot = $plots[$key][$plotNumber] ?? null;
            if ($previousPlot !== null) {
                if ($previousPlot['geometry_wkt'] !== $geometry || $previousPlot['registros_origem'] !== null
                    || $sourceRecords !== null || $origin === 'risco_clim') {
                    $errors[] = $this->issue($rowNumber, 'num_gleba', "A gleba {$plotNumber} possui mais de um registro que não pode ser descartado.", 'Consolide os vetores e preserve os registros originais antes de importar.');
                } else {
                    $ignoredRows++;
                    $warnings[] = $this->issue($rowNumber, 'num_gleba', "Linha ignorada: a gleba {$plotNumber} já possui um vetor para esta operação nesta planilha.", 'Foi mantido o primeiro vetor para evitar duplicidade de operação e gleba.');
                }

                continue;
            }
            $plots[$key][$plotNumber] = ['geometry_wkt' => $geometry, 'registros_origem' => $sourceRecords];
        }

        return compact('rows', 'operations', 'plots', 'errors', 'warnings', 'ignoredRows');
    }

    private function cellValue(Cell $cell, int $row): mixed
    {
        if ($cell->getDataType() === DataType::TYPE_ERROR) {
            throw new InvalidArgumentException("A planilha contém uma célula com erro na linha {$row}.");
        }
        if ($cell->getDataType() === DataType::TYPE_FORMULA) {
            $value = $cell->getOldCalculatedValue();
            if ($value === null) {
                throw new InvalidArgumentException("A planilha contém uma fórmula sem resultado salvo na linha {$row}.");
            }

            return $value;
        }

        return $cell->getValue();
    }

    private function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof RichText) {
            return trim($value->getPlainText());
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return trim((string) $value);
        }

        throw new InvalidArgumentException('A planilha contém um tipo de célula não suportado.');
    }

    private function nullableText(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    private function reference(mixed $value): string
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            return sprintf('%.0F', $value);
        }

        return preg_replace('/\.0$/', '', $this->text($value));
    }

    private function number(mixed $value): ?float
    {
        $input = $this->text($value);
        if ($input === '') {
            return null;
        }
        $normalized = str_contains($input, ',')
            ? str_replace(',', '.', str_replace('.', '', $input))
            : $input;
        if (! is_numeric($normalized)) {
            return null;
        }
        $number = (float) $normalized;

        return is_finite($number) && $number >= 0 && $number < 1e20 ? $number : null;
    }

    private function date(mixed $value, int $calendar): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_int($value) || is_float($value)) {
            if (! is_finite((float) $value) || $value < 1 || $value > 2958465) {
                return null;
            }

            return Date::excelToDateTimeObject($value, 'UTC', $calendar)->format('Y-m-d');
        }
        $input = $this->text($value);
        if ($input === '') {
            return null;
        }
        if (preg_match('/\A(\d{2})\/(\d{2})\/(\d{4})\z/', $input, $match)) {
            return checkdate((int) $match[2], (int) $match[1], (int) $match[3])
                ? "{$match[3]}-{$match[2]}-{$match[1]}" : null;
        }
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:T.*)?\z/', $input, $match)
            || ! checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }
        if (strlen($input) === 10) {
            return $input;
        }
        try {
            return (new DateTimeImmutable($input, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        } catch (\DateMalformedStringException) {
            return null;
        }
    }

    private function identity(?string $name, ?string $document): string
    {
        $normalizedName = mb_strtolower(trim(preg_replace('/\s+/', ' ', Str::ascii($name ?? ''))));

        return $normalizedName.':'.preg_replace('/\D+/', '', $document ?? '');
    }

    private function sourceRecords(string $value, string $origin, string $operationId, string $plotNumber): string
    {
        $records = json_decode($value, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (! is_array($records) || ! array_is_list($records) || $records === []) {
            throw new InvalidArgumentException('Os registros de origem devem formar uma lista não vazia.');
        }
        foreach ($records as $record) {
            if (! is_array($record) || array_is_list($record)) {
                throw new InvalidArgumentException('Um registro de origem é inválido.');
            }
            $data = $record['dados'] ?? null;
            if (! is_array($data) || array_is_list($data)) {
                throw new InvalidArgumentException('Um registro de origem não contém seus dados originais.');
            }
            $id = $data[$origin === 'bacen' ? 'ref_bacen' : 'id_operacao'] ?? null;
            $plot = $data['num_gleba'] ?? null;
            if ((! is_string($id) && ! is_int($id) && ! is_float($id))
                || (! is_string($plot) && ! is_int($plot) && ! is_float($plot))
                || $this->reference($id) !== $operationId
                || $this->reference($plot) !== $plotNumber
                || ! is_string($data['geometry_wkt'] ?? null)
                || $this->geometry->parse($data['geometry_wkt']) === null) {
                throw new InvalidArgumentException('Os registros de origem não correspondem à operação e à gleba informadas.');
            }
        }

        return $value;
    }

    private function issue(int $row, string $field, string $message, string $suggestion): array
    {
        return compact('row', 'field', 'message', 'suggestion');
    }
}
