<?php

namespace App\Services\ZarcRisks;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class ZarcRiskDownload
{
    public function __construct(private ZarcRiskFiles $files) {}

    public function fetch(array $resource, string $extension, int $budget, ?int $expectedBytes, ?string $expectedSha256 = null): array
    {
        if (! ZarcRiskContract::validResourceUrl($resource['url'] ?? null, $resource['id'] ?? '', $extension)
            || $budget < 1 || $budget > ($extension === 'pdf' ? ZarcRiskContract::MAX_METADATA_BYTES : ZarcRiskContract::MAX_CSV_BYTES)
            || ($expectedBytes !== null && ($expectedBytes < 1 || $expectedBytes > $budget))
            || ($extension === 'csv' && $expectedBytes === null)
            || ($expectedSha256 !== null && ! ZarcRiskContract::validHash($expectedSha256))) {
            throw new ZarcRiskException('ZARC_ACQUISITION_NOT_APPROVED', 'Informe o recurso oficial, o tamanho integral esperado e um teto explícito dentro do orçamento permitido.');
        }
        $pending = $this->files->pending();
        $file = fopen($pending, 'x+b');
        if ($file === false) {
            throw new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'Não foi possível abrir o staging privado do download.');
        }
        $stream = Utils::streamFor($file);
        $written = 0;
        $hash = hash_init('sha256');
        $failure = null;
        $sink = FnStream::decorate($stream, [
            'write' => function (string $chunk) use ($stream, $budget, $expectedBytes, $hash, &$written, &$failure): int {
                if ($written + strlen($chunk) > min($budget, $expectedBytes ?? $budget)) {
                    $failure = new ZarcRiskException('ZARC_DOWNLOAD_BUDGET', 'A transferência excedeu o tamanho aprovado e foi interrompida.');
                    throw $failure;
                }
                $bytes = $stream->write($chunk);
                if ($bytes !== strlen($chunk)) {
                    $failure = new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'A gravação privada foi interrompida.');
                    throw $failure;
                }
                hash_update($hash, $chunk);
                $written += $bytes;

                return $bytes;
            },
        ]);
        $body = null;
        try {
            $response = Http::withHeaders([
                'Accept' => $extension === 'csv' ? 'text/csv' : 'application/pdf', 'Accept-Encoding' => 'identity',
            ])->connectTimeout(10)->timeout(600)->withOptions([
                'allow_redirects' => false,
                'sink' => $sink,
                'on_headers' => function (ResponseInterface $response) use ($extension, $budget, $expectedBytes, &$failure): void {
                    try {
                        $this->headers($response, $extension, $budget, $expectedBytes);
                    } catch (ZarcRiskException $error) {
                        $failure = $error;
                        throw $error;
                    }
                },
            ])->get($resource['url']);
            $this->headers($response->toPsrResponse(), $extension, $budget, $expectedBytes);
            if ($written === 0) {
                // Laravel HTTP fakes return their own stream instead of invoking Guzzle's sink.
                $body = $response->toPsrResponse()->getBody();
                if ($body->isSeekable()) {
                    $body->rewind();
                }
                while (! $body->eof()) {
                    $chunk = $body->read(8192);
                    if ($chunk === '' && ! $body->eof()) {
                        throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'A transferência foi interrompida antes do fim.');
                    }
                    $sink->write($chunk);
                }
            }
            $sha256 = hash_final($hash);
            if ($written === 0 || ($expectedBytes !== null && $written !== $expectedBytes)
                || ($expectedSha256 !== null && ! hash_equals($expectedSha256, $sha256))) {
                throw new ZarcRiskException('ZARC_FILE_INCOMPLETE', 'O arquivo recebido não corresponde ao tamanho integral ou ao SHA-256 esperado.');
            }
            $sink->close();
            $path = $this->files->retain($pending, $sha256, $extension);

            return ['bytes' => $written, 'sha256' => $sha256, 'path' => $path];
        } catch (Throwable $error) {
            if ($failure instanceof ZarcRiskException) {
                throw $failure;
            }
            if ($error instanceof ZarcRiskException) {
                throw $error;
            }
            throw new ZarcRiskException('ZARC_DOWNLOAD_FAILED', 'A aquisição pública foi interrompida. Nenhum arquivo parcial foi aceito.');
        } finally {
            $body?->close();
            $sink->close();
            if (is_file($pending)) {
                unlink($pending);
            }
        }
    }

    private function headers(ResponseInterface $response, string $extension, int $budget, ?int $expectedBytes): void
    {
        if ($response->getStatusCode() !== 200) {
            throw new ZarcRiskException('ZARC_DOWNLOAD_HTTP', 'A fonte não retornou um arquivo integral HTTP 200; não há repetição automática.');
        }
        $length = $response->getHeaderLine('Content-Length');
        $type = $response->getHeaderLine('Content-Type');
        $encoding = $response->getHeaderLine('Content-Encoding');
        $range = $response->getHeaderLine('Content-Range');
        // This CKAN serves HTTP 200 with a full-file Content-Range, even without a Range request.
        $fullRange = $expectedBytes === null ? null : 'bytes 0-'.($expectedBytes - 1).'/'.$expectedBytes;
        if (($encoding !== '' && strtolower($encoding) !== 'identity')
            || ! preg_match($extension === 'csv' ? '~\Atext/csv(?:;|$)~i' : '~\Aapplication/pdf(?:;|$)~i', $type)
            || ($range !== '' && $range !== $fullRange)) {
            throw new ZarcRiskException('ZARC_DOWNLOAD_CONTRACT', 'O formato HTTP do arquivo difere do contrato oficial verificado.');
        }
        if ($length !== '' && (! ctype_digit($length) || (float) $length > $budget
            || ($expectedBytes !== null && (string) $expectedBytes !== $length))) {
            throw new ZarcRiskException('ZARC_DOWNLOAD_BUDGET', 'O tamanho HTTP difere do tamanho integral aprovado.');
        }
    }
}
