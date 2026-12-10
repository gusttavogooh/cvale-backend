<?php

namespace App\Services\ZarcRisks;

use App\Services\Integrations\PublicProviderException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Signature('zarc-risks:acquire
    {season? : Ano inicial da safra pública}
    {--approve-bytes= : Teto explicitamente aprovado, até 314572800 bytes}
    {--expected-bytes= : Tamanho integral previamente conferido na fonte pública}
    {--revision= : UUID da revisão do recurso CSV previamente conferido}
    {--sha256= : SHA-256 previamente conhecido, quando disponível}
    {--download-only : Preserva aquisição e manifesto; não importa tabelas ZARC nem publica}
    {--resume= : Revalida e importa um manifesto privado completo, sem rede}')]
#[Description('Adquire manualmente um CSV público limitado e publica um snapshot local integral do ZARC.')]
class ZarcRiskSnapshotCommand extends Command
{
    public function handle(ZarcRiskAcquisition $acquisition, ZarcRiskSnapshotImporter $importer): int
    {
        $previousMemory = ini_get('memory_limit');
        $previousTime = (int) ini_get('max_execution_time');
        try {
            if (ini_set('memory_limit', '256M') === false || ! set_time_limit(1800)) {
                throw new ZarcRiskException('ZARC_RUNTIME_BUDGET', 'Não foi possível aplicar os limites de memória e tempo da execução manual.');
            }
            $resume = $this->option('resume');
            if ($resume !== null) {
                if (! is_string($resume) || ! ZarcRiskContract::validHash($resume) || $this->argument('season') !== null
                    || $this->option('approve-bytes') !== null || $this->option('expected-bytes') !== null
                    || $this->option('revision') !== null || $this->option('sha256') !== null || $this->option('download-only')) {
                    throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'Use somente --resume=<SHA-256 do snapshot> para retomar sem rede.');
                }
                $result = $importer->resume($resume);
            } else {
                $season = $this->argument('season');
                $approved = $this->option('approve-bytes');
                $expected = $this->option('expected-bytes');
                $revision = $this->option('revision');
                $sha256 = $this->option('sha256');
                if (! is_string($season) || ! preg_match('/\A[0-9]{4}\z/', $season)
                    || ! is_string($approved) || ! preg_match('/\A[1-9][0-9]{0,8}\z/', $approved)
                    || ! is_string($expected) || ! preg_match('/\A[1-9][0-9]{0,8}\z/', $expected)
                    || ! is_string($revision) || ($sha256 !== null && ! is_string($sha256))) {
                    throw new ZarcRiskException('ZARC_ACQUISITION_NOT_APPROVED', 'Nenhuma rede foi acessada. Informe safra, --approve-bytes, --expected-bytes e --revision previamente aprovados.');
                }
                $result = $acquisition->run((int) $season, (int) $approved, (int) $expected, $revision, $sha256, (bool) $this->option('download-only'));
            }
            if ($result['downloadOnly'] ?? false) {
                $this->info("Fonte integral preservada, ainda sem parsing/publicação MySQL. Retome com --resume={$result['snapshotId']} após aprovação do schema.");

                return self::SUCCESS;
            }
            $this->info(($result['reused'] ? 'Snapshot já publicado, sem alterar o ponteiro ativo' : 'Snapshot integral publicado')
                .": {$result['snapshotId']} ({$result['rows']} linhas).");
            $this->warn('Códigos de decêndio literais, sem percentual inferido ou conclusão de elegibilidade Proagro.');

            return self::SUCCESS;
        } catch (ZarcRiskException $error) {
            $this->error($error->reason.': '.$error->getMessage());
        } catch (PublicProviderException|HttpExceptionInterface) {
            $this->error('ZARC_SOURCE_UNAVAILABLE: o catálogo público não forneceu o recurso esperado. Nenhum snapshot parcial foi publicado.');
        } catch (QueryException) {
            $this->error('ZARC_LOCAL_UNAVAILABLE: o schema ou banco local não está disponível. Nenhuma publicação parcial foi aceita.');
        } finally {
            ini_set('memory_limit', (string) $previousMemory);
            set_time_limit($previousTime);
        }

        return self::FAILURE;
    }
}
