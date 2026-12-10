<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Services\ProviderHttp;
use Illuminate\Support\Facades\Cache;

class OfficialWeatherHistoryArchive
{
    public const SOURCE_URL = 'https://portal.inmet.gov.br/dadoshistoricos';

    private const MAX_DIRECTORY_BYTES = 524288;

    private const MAX_CSV_BYTES = 8388608;

    public function __construct(private ProviderHttp $http) {}

    /**
     * Último dia que o pacote anual publica, lido pelos nomes do diretório do ZIP (sem baixar CSV).
     * O INMET atualiza o arquivo com atraso; dias posteriores não têm medição oficial.
     */
    public function publishedThrough(int $year): ?string
    {
        $key = 'inmet-published-through:'.$year;
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }
        try {
            [$entries] = $this->index('https://portal.inmet.gov.br/uploads/dadoshistoricos/'.$year.'.zip');
        } catch (IntegrationException) {
            return null;
        }
        $through = null;
        foreach ($entries as $entry) {
            if (preg_match('/_A_([0-9]{2})-([0-9]{2})-'.$year.'\.CSV\z/i', $entry['name'], $match)
                && checkdate((int) $match[2], (int) $match[1], $year)) {
                $date = $year.'-'.$match[2].'-'.$match[1];
                $through = $through === null || $date > $through ? $date : $through;
            }
        }
        if ($through !== null) {
            Cache::put($key, $through, now()->addHours(6));
        }

        return $through;
    }

    public function acquire(int $year, array $area): array
    {
        $responses = $this->http->many([
            'publication' => [
                'url' => self::SOURCE_URL, 'headers' => ['Accept' => 'text/html'],
                'maxBytes' => 262144, 'timeout' => 10,
            ],
            'catalog' => [
                'url' => 'https://apitempo.inmet.gov.br/estacoes/T',
                'maxBytes' => 2097152, 'timeout' => 10,
            ],
        ]);
        foreach ($responses as $result) {
            if ($result['error'] !== null || ($result['response']['status'] ?? null) !== 200) {
                throw new IntegrationException('A publicação ou o catálogo público do INMET está indisponível. Nenhuma aquisição foi repetida.');
            }
        }
        $url = 'https://portal.inmet.gov.br/uploads/dadoshistoricos/'.$year.'.zip';
        $publication = $responses['publication']['response']['body'];
        if (! preg_match('~href\s*=\s*["\']https://portal\.inmet\.gov\.br/uploads/dadoshistoricos/20[0-9]{2}\.zip["\']~i', $publication)) {
            throw new IntegrationException('A página pública INMET não disponibilizou o catálogo anual esperado. A publicação pode estar indisponível ou bloqueada; nenhum bloqueio será contornado.');
        }
        if (! preg_match('~href\s*=\s*["\']'.preg_quote($url, '~').'["\']~i', $publication)) {
            throw new IntegrationException('O INMET não publicou um pacote anual para o ano solicitado nesta fonte.', 422);
        }
        $catalog = Inmet::catalog($responses['catalog']['response']);
        $candidates = WeatherValues::nearby($catalog['stations'], $area['latitude'], $area['longitude'], 60, 10);
        if ($candidates === []) {
            throw new IntegrationException('Nenhuma estação do catálogo automático atual do INMET foi localizada em até 60 km. Isso não informa ausência de chuva.', 422);
        }
        [$entries, $directoryOffset] = $this->index($url);
        foreach ($candidates as $station) {
            $matches = array_values(array_filter($entries, fn (array $entry): bool => preg_match(
                '~(?:^|/)INMET_[^/]+_'.preg_quote($station['code'], '~').'_[^/]+\.CSV\z~i', $entry['name']
            ) === 1));
            if (count($matches) !== 1) {
                continue;
            }
            $entry = $matches[0];
            $body = $this->entry($url, $entry, $directoryOffset);

            return [
                'body' => $body, 'stationCode' => $station['code'],
                'source' => [
                    'provider' => 'INMET', 'kind' => 'observed_station', 'contract' => 'inmet-annual-csv/1',
                    'sourceUrl' => self::SOURCE_URL, 'archiveUrl' => $url, 'archiveYear' => $year,
                    'fileName' => $entry['name'], 'sha256' => hash('sha256', $body),
                ],
            ];
        }

        throw new IntegrationException('As estações próximas do catálogo atual não possuem um CSV único no pacote anual publicado. Não há medição disponível nesta consulta.', 422);
    }

    private function range(string $url, string $range, int $maximum, ?int $expected = null): string
    {
        $response = null;
        for ($attempt = 1; $response === null; $attempt++) {
            try {
                $response = $this->http->get($url, headers: [
                    'Accept' => 'application/zip', 'Accept-Encoding' => 'identity', 'Range' => 'bytes='.$range,
                ], maxBytes: $maximum, timeout: 12);
            } catch (IntegrationException $error) {
                // O servidor do INMET interrompe conexões esporadicamente; reler o mesmo intervalo não tem efeito colateral.
                if ($attempt === 1 && $error->getMessage() === ProviderHttp::TRANSPORT_FAILURE) {
                    usleep(800000);

                    continue;
                }
                throw new IntegrationException('Falha ao ler o arquivo anual de medições oficiais do INMET. '.$error->getMessage(), $error->status, $error->retryAfterSeconds);
            }
        }
        if ($response['status'] !== 206 || ($expected !== null && strlen($response['body']) !== $expected)) {
            throw new IntegrationException('O arquivo público INMET não permitiu a leitura parcial íntegra (HTTP 206). O pacote completo não será baixado e não houve repetição.');
        }

        return $response['body'];
    }

    private function index(string $url): array
    {
        $tail = $this->range($url, '-65558', 65558);
        $position = strrpos($tail, "PK\x05\x06");
        if ($position === false || strlen($tail) - $position < 22) {
            throw new IntegrationException('O pacote INMET não contém um diretório ZIP reconhecível.');
        }
        $end = unpack('vdisk/vdirectoryDisk/vdiskEntries/ventries/Vsize/Voffset/vcomment', substr($tail, $position + 4, 18));
        if ($end['disk'] !== 0 || $end['directoryDisk'] !== 0 || $end['diskEntries'] !== $end['entries']
            || $end['entries'] < 1 || $end['entries'] > 2000 || $end['size'] < 46
            || $end['size'] > self::MAX_DIRECTORY_BYTES || $end['offset'] === 0xFFFFFFFF
            || strlen($tail) !== $position + 22 + $end['comment']) {
            throw new IntegrationException('O diretório ZIP do INMET excede o contrato suportado; ZIP64 e volumes múltiplos não são aceitos.');
        }
        $directory = $this->range($url, $end['offset'].'-'.($end['offset'] + $end['size'] - 1), $end['size'], $end['size']);
        $entries = [];
        $position = 0;
        while ($position + 46 <= strlen($directory)) {
            if (substr($directory, $position, 4) !== "PK\x01\x02") {
                throw new IntegrationException('O índice ZIP do INMET está inconsistente.');
            }
            $header = unpack('vflags/vmethod', substr($directory, $position + 8, 4));
            $sizes = unpack('Vcrc/Vcompressed/Vuncompressed/vname/vextra/vcomment/vdisk', substr($directory, $position + 16, 22));
            $offset = unpack('Voffset', substr($directory, $position + 42, 4))['offset'];
            $length = 46 + $sizes['name'] + $sizes['extra'] + $sizes['comment'];
            if ($sizes['name'] < 1 || $sizes['name'] > 512 || $position + $length > strlen($directory)
                || $sizes['disk'] !== 0 || $offset >= $end['offset']) {
                throw new IntegrationException('O índice ZIP do INMET contém uma entrada inválida.');
            }
            $rawName = substr($directory, $position + 46, $sizes['name']);
            if (($header['flags'] & 0x800) !== 0 && ! mb_check_encoding($rawName, 'UTF-8')) {
                throw new IntegrationException('O nome de uma entrada ZIP do INMET possui codificação inválida.');
            }
            $name = ($header['flags'] & 0x800) !== 0 ? $rawName : mb_convert_encoding($rawName, 'UTF-8', 'ISO-8859-1');
            $entries[] = [
                'name' => $name, 'offset' => $offset, 'method' => $header['method'], 'flags' => $header['flags'],
                'compressed' => $sizes['compressed'], 'uncompressed' => $sizes['uncompressed'], 'crc' => $sizes['crc'],
            ];
            $position += $length;
        }
        if ($position !== strlen($directory) || count($entries) !== $end['entries']) {
            throw new IntegrationException('O índice ZIP do INMET está incompleto.');
        }

        return [$entries, $end['offset']];
    }

    private function entry(string $url, array $entry, int $directoryOffset): string
    {
        if (($entry['flags'] & 1) !== 0 || ! in_array($entry['method'], [0, 8], true)
            || $entry['compressed'] < 1 || $entry['compressed'] > 2097152
            || $entry['uncompressed'] < 1 || $entry['uncompressed'] > self::MAX_CSV_BYTES) {
            throw new IntegrationException('O CSV INMET está criptografado ou excede os limites de leitura.');
        }
        $header = $this->range($url, $entry['offset'].'-'.($entry['offset'] + 29), 30, 30);
        if (substr($header, 0, 4) !== "PK\x03\x04") {
            throw new IntegrationException('O cabeçalho local do CSV INMET é inválido.');
        }
        $local = unpack('vflags/vmethod', substr($header, 6, 4));
        $lengths = unpack('vname/vextra', substr($header, 26, 4));
        $start = $entry['offset'] + 30 + $lengths['name'] + $lengths['extra'];
        if ($local['method'] !== $entry['method'] || ($local['flags'] & 1) !== 0
            || $start + $entry['compressed'] > $directoryOffset) {
            throw new IntegrationException('O CSV INMET foi alterado ou possui um intervalo inválido.');
        }
        $compressed = $this->range($url, $start.'-'.($start + $entry['compressed'] - 1), $entry['compressed'], $entry['compressed']);
        $body = $entry['method'] === 8 ? @gzinflate($compressed, self::MAX_CSV_BYTES) : $compressed;
        if (! is_string($body) || strlen($body) !== $entry['uncompressed']
            || hash('crc32b', $body) !== sprintf('%08x', $entry['crc'])) {
            throw new IntegrationException('O CSV INMET falhou na verificação de tamanho/CRC. O arquivo pode ter mudado; nenhum dado foi salvo e não houve repetição.');
        }

        return $body;
    }
}
