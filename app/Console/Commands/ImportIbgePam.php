<?php

namespace App\Console\Commands;

use App\Services\Proagro\IbgePamException;
use App\Services\Proagro\IbgePamImport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ibge-pam:import
    {--portfolio : Usa municípios e culturas das carteiras locais}
    {--municipalities= : Códigos IBGE de 7 dígitos, separados por vírgula}
    {--crops= : Chaves de culturas, separadas por vírgula}
    {--years=10 : Quantidade de anos mais recentes, de 1 a 30}
    {--dry-run : Consulta e valida sem publicar uma nova versão}')]
#[Description('Importa uma versão local da Produção Agrícola Municipal do IBGE.')]
class ImportIbgePam extends Command
{
    public function handle(IbgePamImport $import): int
    {
        $years = (string) $this->option('years');
        $municipalities = $this->option('municipalities');
        $crops = $this->option('crops');
        if (! preg_match('/\A(?:[1-9]|[12][0-9]|30)\z/', $years)
            || ($municipalities !== null && ! is_string($municipalities))
            || ($crops !== null && ! is_string($crops))) {
            $this->error('Informe --years entre 1 e 30 e listas válidas de municípios e culturas.');

            return self::FAILURE;
        }
        try {
            $result = $import->run(
                $municipalities === null ? null : explode(',', $municipalities),
                $crops === null ? null : explode(',', $crops),
                (bool) $this->option('portfolio'),
                (int) $years,
                (bool) $this->option('dry-run'),
            );
        } catch (IbgePamException $error) {
            $this->error($error->getMessage().' A versão ativa não foi alterada.');

            return self::FAILURE;
        }
        $this->info(($result['datasetId'] === null ? 'Validação concluída, sem publicar' : 'Versão publicada')
            .": {$result['municipalities']} municípios, {$result['crops']} culturas e {$result['rows']} linhas.");
        if ($result['skipped'] > 0) {
            $this->warn("{$result['skipped']} operações tinham município ou alguma cultura não identificados e podem ter cobertura parcial.");
        }

        return self::SUCCESS;
    }
}
