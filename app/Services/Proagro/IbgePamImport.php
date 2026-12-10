<?php

namespace App\Services\Proagro;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class IbgePamImport
{
    private const MAX_MUNICIPALITIES = 6000;

    private const MAX_ROWS = 600000;

    private const MAX_REQUESTS = 200;

    public function __construct(
        private IbgePamSource $source,
        private IbgePamLocations $locations,
        private IbgePamCatalog $catalog,
        private ProductivityCrop $crops,
        private PlotCrops $plotCrops,
    ) {}

    /**
     * @param  list<string>|null  $codes
     * @param  list<string>|null  $cropKeys
     * @return array{datasetId: ?string, municipalities: int, crops: int, rows: int, skipped: int}
     */
    public function run(?array $codes, ?array $cropKeys, bool $portfolio, int $years, bool $dryRun): array
    {
        if ($years < 1 || $years > 30 || ($portfolio && ($codes !== null || $cropKeys !== null))
            || (! $portfolio && ($codes === null || $cropKeys === null))) {
            throw new IbgePamException('Escolha --portfolio ou informe --municipalities e --crops juntos; use --years de 1 a 30.');
        }
        if (! $portfolio) {
            if ($codes === [] || count($codes) > self::MAX_MUNICIPALITIES
                || count($codes) !== count(array_unique($codes))
                || $cropKeys === [] || count($cropKeys) !== count(array_unique($cropKeys))) {
                throw new IbgePamException('Municípios ou culturas inválidos, duplicados ou acima do limite.');
            }
            foreach ($codes as $code) {
                if (! is_string($code) || ! preg_match('/\A[0-9]{7}\z/', $code)) {
                    throw new IbgePamException('Informe códigos de município do IBGE com 7 dígitos.');
                }
            }
            foreach ($cropKeys as $key) {
                if (! is_string($key) || $this->catalog->product($key) === null) {
                    throw new IbgePamException('Uma cultura informada não está no dicionário da PAM.');
                }
            }
        }
        $national = $this->source->municipalities();
        $index = $national['index'];
        $skipped = 0;
        if ($portfolio) {
            $targets = DB::transaction(fn (): array => $this->portfolioTargets($index));
            $codes = $targets['codes'];
            $cropKeys = $targets['crops'];
            $skipped = $targets['skipped'];
        }
        if ($codes === [] || $cropKeys === []) {
            throw new IbgePamException('Nenhum município e cultura elegíveis foram encontrados para a importação.');
        }
        if (count($codes) > self::MAX_MUNICIPALITIES || count($codes) !== count(array_unique($codes))
            || count($cropKeys) !== count(array_unique($cropKeys))) {
            throw new IbgePamException('Municípios ou culturas duplicados, ou limite de municípios excedido.');
        }
        sort($codes, SORT_STRING);
        sort($cropKeys, SORT_STRING);
        $places = [];
        foreach ($codes as $code) {
            if (! preg_match('/\A[0-9]{7}\z/', $code) || ! isset($index['byCode'][$code])) {
                throw new IbgePamException('Um código de município informado não existe no catálogo do IBGE.');
            }
            $places[] = $index['byCode'][$code];
        }
        $products = [];
        $byTable = [];
        foreach ($cropKeys as $key) {
            $product = $this->catalog->product($key);
            if ($product === null) {
                throw new IbgePamException('Uma cultura informada não está no dicionário da PAM.');
            }
            $products[] = $product;
            $byTable[$product['table']][] = $product;
        }
        $requestCount = count($products) * (int) ceil(count($places) / 100) + count($byTable) + 1;
        if (count($places) * count($products) * $years > self::MAX_ROWS || $requestCount > self::MAX_REQUESTS) {
            throw new IbgePamException('A seleção excede o limite de 600.000 linhas ou 200 consultas; reduza municípios, culturas ou anos.');
        }
        ksort($byTable, SORT_STRING);
        $tableMetadata = [];
        foreach ($byTable as $table => $tableProducts) {
            $tableMetadata[$table] = $this->source->metadata((string) $table, $tableProducts);
        }

        $id = (string) Str::uuid();
        $created = false;
        $published = false;
        $rowsWritten = 0;
        $requests = [];
        $digest = hash_init('sha256');
        $from = 2100;
        $to = 1974;
        try {
            foreach ($places as $place) {
                hash_update($digest, json_encode(array_values($place), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
            }
            if (! $dryRun) {
                DB::table('ibge_pam_datasets')->insert(['id' => $id, 'created_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                $created = true;
                $this->insertPlaces($id, $places);
            }
            foreach ($products as $product) {
                $meta = $tableMetadata[$product['table']];
                $first = max($meta['firstYear'], $meta['lastYear'] - $years + 1);
                $last = $meta['lastYear'];
                $from = min($from, $first);
                $to = max($to, $last);
                $yearsForProduct = range($first, $last);
                $entry = [
                    'dataset_id' => $id,
                    'crop_key' => $product['key'],
                    'table_code' => $product['table'],
                    'product_code' => $product['code'],
                    'product_name' => $product['name'],
                    'year_from' => $first,
                    'year_to' => $last,
                    'caveat' => $product['caveat'],
                ];
                hash_update($digest, json_encode(array_values(array_slice($entry, 1)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
                if (! $dryRun) {
                    DB::table('ibge_pam_products')->insert($entry);
                }
                foreach (array_chunk($places, 100) as $chunk) {
                    $batch = $this->source->values($product, $chunk, $yearsForProduct);
                    $requests[] = [
                        'table' => $product['table'],
                        'product' => $product['code'],
                        'municipalities' => count($chunk),
                        'rows' => count($batch['rows']),
                        'bytes' => $batch['bytes'],
                        'sha256' => $batch['sha256'],
                    ];
                    foreach ($batch['rows'] as $row) {
                        hash_update($digest, json_encode(array_values($row), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
                    }
                    $rowsWritten += count($batch['rows']);
                    if (! $dryRun) {
                        foreach (array_chunk($batch['rows'], 100) as $rowChunk) {
                            DB::table('ibge_pam_values')->insert(array_map(
                                fn (array $row): array => ['dataset_id' => $id, ...$row],
                                $rowChunk,
                            ));
                        }
                    }
                }
            }
            $sha256 = hash_final($digest);
            if (! $dryRun) {
                $metadata = [
                    'source' => 'IBGE, Produção Agrícola Municipal (SIDRA)',
                    'catalogSha256' => $national['sha256'],
                    'tables' => $tableMetadata,
                    'requests' => $requests,
                    'rows' => $rowsWritten,
                ];
                DB::transaction(function () use ($id, $sha256, $from, $to, $byTable, $metadata): void {
                    $active = DB::table('ibge_pam_active')->where('id', 1)->lockForUpdate()->first();
                    if ($active === null) {
                        throw new IbgePamException('O apontamento da base ativa do IBGE não existe.');
                    }
                    DB::table('ibge_pam_datasets')->where('id', $id)->update([
                        'sha256' => $sha256,
                        'year_from' => $from,
                        'year_to' => $to,
                        'tables' => json_encode(array_map('strval', array_keys($byTable)), JSON_THROW_ON_ERROR),
                        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'collected_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                    ]);
                    DB::table('ibge_pam_active')->where('id', 1)->update(['dataset_id' => $id]);
                }, attempts: 3);
                $published = true;
            }

            return [
                'datasetId' => $dryRun ? null : $id,
                'municipalities' => count($places),
                'crops' => count($products),
                'rows' => $rowsWritten,
                'skipped' => $skipped,
            ];
        } finally {
            if ($created && ! $published) {
                DB::table('ibge_pam_datasets')->where('id', $id)->delete();
            }
        }
    }

    private function insertPlaces(string $id, array $places): void
    {
        foreach (array_chunk($places, 100) as $chunk) {
            DB::table('ibge_pam_municipalities')->insert(array_map(fn (array $place): array => [
                'dataset_id' => $id,
                'code' => $place['code'],
                'name' => $place['name'],
                'name_key' => $place['nameKey'],
                'state' => $place['state'],
                'ambiguous' => $place['ambiguous'],
            ], $chunk));
        }
    }

    /** @return array{codes: list<string>, crops: list<string>, skipped: int} */
    private function portfolioTargets(array $index): array
    {
        $codes = [];
        $crops = [];
        $skipped = 0;
        DB::table('proagro_operations')->orderBy('id')
            ->select(['id', 'cidade', 'uf', 'cultura', 'dados_origem'])
            ->chunk(200, function ($operations) use ($index, &$codes, &$crops, &$skipped): void {
                $ids = $operations->pluck('id')->all();
                $current = $this->plotCrops->currentForOperations($ids);
                foreach ($operations as $operation) {
                    $place = $this->locations->resolve($operation, $index)['place'];
                    $names = [$operation->cultura];
                    foreach ($current[$operation->id] ?? [] as $entry) {
                        $names[] = $entry['crop'];
                    }
                    $keys = [];
                    $unmapped = false;
                    foreach ($names as $name) {
                        $key = $this->crops->identity($name)['key'];
                        if ($this->catalog->product($key) !== null) {
                            $keys[$key] = true;
                        } else {
                            $unmapped = true;
                        }
                    }
                    if ($place === null || $keys === []) {
                        $skipped++;

                        continue;
                    }
                    if ($unmapped) {
                        $skipped++;
                    }
                    $codes[$place['code']] = true;
                    foreach (array_keys($keys) as $key) {
                        $crops[$key] = true;
                    }
                }
            });

        return [
            'codes' => array_map('strval', array_keys($codes)),
            'crops' => array_keys($crops),
            'skipped' => $skipped,
        ];
    }
}
