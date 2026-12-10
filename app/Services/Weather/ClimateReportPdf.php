<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\StoredFileStorage;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ClimateReportPdf
{
    public function __construct(private ClimateReports $reports, private StoredFileStorage $storage) {}

    public function archive(User $user, string $plotId, array $period, string $expected): array
    {
        $row = $this->reports->build($user, $plotId, $period);
        abort_unless($row->id === $expected, 409, 'Os dados do relatório foram atualizados. Atualize a tela antes de emitir o PDF.');
        $lock = Cache::lock('climate-report-pdf:'.$row->id, 120);
        if (! $lock->get()) {
            throw new IntegrationException('A emissão deste PDF já está em andamento. Confira os documentos arquivados antes de tentar novamente.', 409);
        }
        try {
            $row = $this->reports->record($user, $row->id);
            $this->reports->series($row);
            if ($row->file_id !== null) {
                $file = StoredFile::withTrashed()->where('user_id', $user->getKey())->find($row->file_id);
                abort_if($file === null, 503, 'O registro do PDF arquivado está inconsistente.');
                abort_if($file->trashed(), 409, 'Este PDF está na lixeira. Restaure-o no Gerenciador de arquivos ou exclua-o permanentemente antes de emitir novamente.');
                $this->verify($file, $row->pdf_hash);
                $this->reports->assertCurrent($user, $row);

                return $this->result($row, $file);
            }
            $payload = $this->reports->payload($row);
            $bytes = $this->render($payload);
            $name = 'Relatorio-climatico-'.Str::slug(mb_substr($payload['area']['name'], 0, 80)).'-'.$period['fromDate'].'-'.$period['toDate'].'.pdf';
            $file = new StoredFile([
                'name' => $name, 'type' => 'file', 'size' => strlen($bytes), 'mime' => 'application/pdf',
                'source' => 'report', 'tags' => ['relatorio', 'historico-climatico', 'indicios-modelados'],
            ]);
            $file->forceFill(['user_id' => $user->getKey(), 'owner_id' => $user->owner_id ?? $user->getKey()]);
            $this->storage->persist($file, $bytes, function (StoredFile $stored) use ($user, $row, $bytes): void {
                $this->reports->assertCurrent($user, $row, true);
                $updated = DB::table('climate_occurrence_reports')->where('id', $row->id)->where('user_id', $user->getKey())->whereNull('file_id')
                    ->update(['file_id' => $stored->getKey(), 'pdf_hash' => hash('sha256', $bytes), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
                abort_unless($updated === 1, 409, 'A emissão foi alterada. Consulte os documentos arquivados antes de tentar novamente.');
            });

            return $this->result($row, $file);
        } finally {
            $lock->release();
        }
    }

    public function render(array $report): string
    {
        $directory = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($directory, 0750);
        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsFontSubsettingEnabled(true);
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols([]);
        $options->setTempDir($directory);
        $options->setFontCache($directory);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.climate', ['report' => $report])->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $bytes = $pdf->output();
        if (! is_string($bytes) || ! str_starts_with($bytes, '%PDF-') || ! preg_match('/%%EOF\s*\z/', $bytes) || strlen($bytes) > 8388608) {
            throw new IntegrationException('A geração do PDF não produziu um documento válido dentro do limite de 8 MiB.');
        }

        return $bytes;
    }

    private function verify(StoredFile $file, ?string $expected): void
    {
        abort_unless($expected !== null && $file->storage_path !== null && Storage::disk('local')->exists($file->storage_path),
            503, 'O conteúdo do PDF arquivado está indisponível. Nenhum novo documento foi presumido ou emitido.');
        $stream = Storage::disk('local')->readStream($file->storage_path);
        if (! is_resource($stream)) {
            throw new IntegrationException('Não foi possível verificar o PDF arquivado.');
        }
        try {
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream);
            abort_unless($bytes === $file->size && hash_equals($expected, hash_final($hash)),
                503, 'A integridade do PDF arquivado está inconsistente.');
        } finally {
            fclose($stream);
        }
    }

    private function result(object $row, StoredFile $file): array
    {
        return ['status' => 'ok', 'file' => ['id' => $file->getKey(), 'name' => $file->name], 'reportId' => $row->id, 'plotLink' => 'linked'];
    }
}
