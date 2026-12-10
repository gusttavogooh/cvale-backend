<?php

namespace App\Services\Inspections;

use App\Exceptions\IntegrationException;
use App\Models\FieldInspection;
use App\Models\FieldInspectionDocument;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\StoredFileStorage;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class FieldInspectionPdf
{
    public function __construct(private FieldInspections $inspections, private StoredFileStorage $storage) {}

    public function archive(User $user, string $id): array
    {
        $row = $this->inspections->record($user, $id);
        $lock = Cache::lock('field-inspection-pdf:'.$row->workspace_id.':'.$row->user_id.':'.$row->id, 180);
        if (! $lock->get()) {
            throw new IntegrationException('A emissão deste PDF já está em andamento. Consulte o registro e tente novamente com o mesmo identificador.', 409);
        }
        try {
            $row = $this->inspections->record($user, $id);
            $file = $this->inspections->document($row);
            if ($file !== null) {
                $this->bytes($file, $row->pdf_hash);

                return $this->result($user, $row, $file, true);
            }
            $this->inspections->assertCurrent($user, $row);
            $payload = $this->inspections->payload($row) + ['payloadHash' => $row->payload_hash];
            $bytes = $this->render($payload);
            $this->assertPdf($bytes);
            $file = new FieldInspectionDocument;
            $file->forceFill([
                'name' => 'Vistoria-declaratoria-gleba-'.Str::slug(mb_substr($payload['context']['plot']['number'], 0, 60)).'-'.$payload['declaration']['visitDate'].'-'.substr($row->id, 0, 8).'.pdf',
                'type' => 'file', 'size' => strlen($bytes), 'mime' => 'application/pdf',
                'source' => FieldInspectionInput::TYPE, 'tags' => ['vistoria', 'declaratorio', 'privado'],
                'user_id' => $row->user_id, 'owner_id' => $row->workspace_id,
            ]);
            $hash = hash('sha256', $bytes);
            $this->storage->persist($file, $bytes, function (StoredFile $stored) use ($user, $row, $hash): void {
                $current = $this->inspections->record($user, $row->id, true);
                $this->inspections->assertCurrent($user, $current);
                abort_unless($current->document_id === null && $current->pdf_hash === null
                    && hash_equals($current->payload_hash, $row->payload_hash), 409, 'O registro ou a emissão mudou. Consulte o documento salvo antes de tentar novamente.');
                abort_unless($stored instanceof FieldInspectionDocument, 503, 'O armazenamento não confirmou um documento privado de vistoria.');
                $this->bytes($stored, $hash);
                $updated = DB::table('field_inspections')->where('id', $row->id)->where('user_id', $row->user_id)
                    ->where('workspace_id', $row->workspace_id)->whereNull('document_id')->whereNull('pdf_hash')->update([
                        'document_id' => $stored->getKey(), 'pdf_hash' => $hash, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                    ]);
                abort_unless($updated === 1, 409, 'O banco não confirmou o vínculo do PDF. Consulte o registro antes de tentar novamente.');
            });
            $row = $this->inspections->record($user, $id);
            $this->bytes($file, $row->pdf_hash);

            return $this->result($user, $row, $file, false);
        } catch (Throwable $error) {
            $this->failure($error, 'inspection_pdf_archive');
        } finally {
            $lock->release();
        }
    }

    public function download(User $user, string $id): Response
    {
        try {
            $row = $this->inspections->record($user, $id);
            $file = $this->inspections->document($row);
            abort_if($file === null, 404, 'Esta vistoria ainda não possui um PDF arquivado.');
            $bytes = $this->bytes($file, $row->pdf_hash);
            $latest = $this->inspections->record($user, $id);
            $currentFile = $this->inspections->document($latest);
            abort_unless($currentFile?->id === $file->id && $latest->document_id === $file->id
                && hash_equals($row->pdf_hash, $latest->pdf_hash ?? ''), 409,
                'O vínculo do documento mudou. Consulte o registro novamente.');
            $disposition = HeaderUtils::makeDisposition(
                ResponseHeaderBag::DISPOSITION_ATTACHMENT,
                $file->name,
                preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '_', Str::ascii($file->name)) ?: 'vistoria-declaratoria.pdf',
            );

            return response($bytes, 200, [
                'Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes),
                'Content-Disposition' => $disposition, 'Cache-Control' => 'private, no-store',
                'Content-Security-Policy' => "sandbox; default-src 'none'", 'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
            ]);
        } catch (Throwable $error) {
            $this->failure($error, 'inspection_pdf_download');
        }
    }

    public function render(array $inspection): string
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
        $pdf->loadHtml(view('inspections.declaratory-field', compact('inspection'))->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $bytes = $pdf->output();
        $this->assertPdf($bytes);

        return $bytes;
    }

    private function bytes(FieldInspectionDocument $file, ?string $expected): string
    {
        $disk = Storage::disk('local');
        if ($expected === null || $file->storage_path !== 'user-files/'.$file->id
            || ! $disk->exists($file->storage_path) || $file->size < 1024 || $file->size > 8388608
            || $disk->size($file->storage_path) !== $file->size) {
            throw new IntegrationException('O conteúdo privado do PDF está ausente ou incompleto. Nenhum novo documento foi presumido ou emitido.');
        }
        $bytes = $disk->get($file->storage_path);
        if (! is_string($bytes) || strlen($bytes) !== $file->size || ! hash_equals($expected, hash('sha256', $bytes))) {
            throw new IntegrationException('A integridade do PDF arquivado está inconsistente. O download não foi liberado.');
        }
        $this->assertPdf($bytes);

        return $bytes;
    }

    private function assertPdf(string $bytes): void
    {
        if (strlen($bytes) < 1024 || strlen($bytes) > 8388608 || ! str_starts_with($bytes, '%PDF-')
            || ! preg_match('/%%EOF\s*\z/', $bytes) || ! preg_match('/\/Type\s*\/Page\b/', $bytes)) {
            throw new IntegrationException('A geração não produziu um PDF válido e não vazio dentro do limite de 8 MiB.');
        }
    }

    private function result(User $user, FieldInspection $row, FieldInspectionDocument $file, bool $replayed): array
    {
        $current = $this->inspections->record($user, $row->id);
        $currentFile = $this->inspections->document($current);
        abort_unless($currentFile?->id === $file->id && $current->document_id === $file->id
            && hash_equals($current->pdf_hash ?? '', $row->pdf_hash ?? ''), 409,
            'O banco não confirmou a identidade do documento arquivado.');

        return $this->inspections->envelope($this->inspections->actor($user)) + [
            'inspectionId' => $row->id, 'replayed' => $replayed,
            'document' => [
                'id' => $file->id, 'name' => $file->name, 'size' => $file->size, 'sha256' => $current->pdf_hash,
                'contentVerified' => true, 'visibility' => 'private', 'downloadRequiresSession' => true,
            ],
        ];
    }

    private function failure(Throwable $error, string $stage): never
    {
        if ($error instanceof HttpExceptionInterface || $error instanceof IntegrationException) {
            throw $error;
        }
        Log::error('Falha no documento privado de vistoria.', ['stage' => $stage, 'exception' => $error::class]);
        throw new IntegrationException('Não foi possível confirmar a gravação ou leitura do PDF privado. A vistoria permanece consultável; não presuma que um PDF foi emitido.');
    }
}
