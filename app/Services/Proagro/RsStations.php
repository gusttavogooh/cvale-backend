<?php

namespace App\Services\Proagro;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

class RsStations
{
    private const URL = 'https://redehidrometeorologica.defesacivil.rs.gov.br/graphql';

    private const SOURCE_URL = 'https://sistemas.defesacivil.rs.gov.br/api-redehidrometeorologica';

    private const CACHE_KEY = 'defesa-civil-rs:stations:v1';

    private const RETRY_KEY = 'defesa-civil-rs:retry-at';

    private const MAX_BYTES = 12_000_000;

    private const MAX_RETRY_SECONDS = 999_999_999;

    private const MEASUREMENTS = [
        'temperature' => ['°C', -100, 70],
        'humidity' => ['%', 0, 100],
        'rain1h' => ['mm', 0, INF],
        'rain24h' => ['mm', 0, INF],
        'windMean' => ['km/h', 0, INF],
        'windMax' => ['km/h', 0, INF],
        'riverLevel' => ['m', -INF, INF],
    ];

    private const QUERY = <<<'GRAPHQL'
query Tags_data {
  tags_data(clients: ["casa-militar-defesa-civil-rs"]) {
    qualle_meteorologia {
      codigo
      name { prefix general local }
      show
      timestamp
      position {
        bacia latitude longitude regiao altitude
        filtros { outros { crepdec { nome { value } codigo { value } } } }
      }
      data {
        rio {
          rio_alarmes { inundacao { ativo { value } status { value } } }
          rio_nome { value }
          rio_nivel { value }
          rio_nivel_tendencia { value }
          rio_area_drenagem { value }
          homologacao { relacao { valido { value } } }
        }
        chuva {
          acumulado {
            min005 { value } h001 { value } h003 { value } h006 { value }
            h012 { value } h024 { value } h048 { value } h168 { value }
          }
          homologacao { relacao { valido { value } } }
        }
        pressaoatmos {
          atual { value }
          historico { diaanterior { media { value } } diaatual { media { value } } }
          tendencia { value }
          homologacao { relacao { valido { value } } }
        }
        senstermica {
          atual { value }
          historico { diaatual { media { value } } diaanterior { media { value } } }
          tendencia { value }
          homologacao { relacao { valido { value } } }
        }
        radiacaosolar {
          atual { value }
          homologacao { relacao { valido { value } } }
        }
        temperatura {
          atual { value }
          historico {
            diaanterior { media { value } }
            diaatual { media { value } maxima { value } minima { value } }
          }
          tendencia { value }
          homologacao { relacao { valido { value } } }
        }
        umidade {
          atual { value }
          historico { diaanterior { media { value } } diaatual { media { value } } }
          tendencia { value }
          homologacao { relacao { valido { value } } }
        }
        vento {
          direcao { value }
          velocidade_maxima { value }
          velocidade_media { value }
          homologacao { relacao { valido { value } } }
        }
      }
      type
      filter {
        relacao {
          tem_chuva_acumulada tem_nivel_do_rio tem_pressao_atmosferica
          tem_sensacao_termica tem_umidade tem_vazao_do_rio tem_vento
        }
      }
      resource { estacao { estado { manutencao { value } } } }
    }
    proximaAtualizacaoEm
  }
}
GRAPHQL;

    public function __construct(private AreaValidation $geometry, private PortfolioAccess $access) {}

    public static function enabled(): bool
    {
        return config('services.defesa_civil_rs.enabled') === true;
    }

    public function nearest(User $user, string $plotId): array
    {
        $snapshot = $this->access->plotSnapshot($user, $plotId);
        abort_if($snapshot === null, 404, 'Gleba não encontrada para este perfil.');
        if (! self::enabled()) {
            throw new RsStationsException('A consulta à Defesa Civil RS não está habilitada neste ambiente.');
        }

        $point = $this->geometry->representativePoint($snapshot->geometry_wkt);
        $catalog = $this->catalog();
        $nearest = null;
        $distance = null;
        foreach ($catalog['stations'] as $station) {
            $candidate = $this->distance($point['latitude'], $point['longitude'], $station['latitude'], $station['longitude']);
            if ($distance === null || $candidate < $distance) {
                $nearest = $station;
                $distance = $candidate;
            }
        }
        if ($nearest === null || $distance === null) {
            throw new RsStationsException('Nenhuma estação da Defesa Civil RS tem coordenadas válidas.');
        }
        $withinRange = $distance <= 150;
        $result = [
            'source' => 'Defesa Civil RS - Rede Hidrometeorológica',
            'sourceUrl' => self::SOURCE_URL,
            'fetchedAt' => $catalog['fetchedAt'],
            'nextUpdateAt' => $catalog['nextUpdateAt'],
            'totalStations' => $catalog['totalStations'],
            'omittedStations' => $catalog['omittedStations'],
            'distanceLimitKm' => 150,
            'readingFreshnessMinutes' => 30,
            'futureToleranceMinutes' => 0,
            'nearestDistanceKm' => $distance,
            'status' => $withinRange ? 'available' : 'outside_limit',
            'station' => $withinRange ? [
                ...$nearest,
                'distanceKm' => $distance,
                'freshness' => $this->freshness($nearest['observedAt']),
            ] : null,
        ];

        return DB::transaction(function () use ($user, $plotId, $snapshot, $result): array {
            $owner = $this->access->lockImporter($user);
            $current = $this->access->plotSnapshot($owner, $plotId);
            if ($current === null || $current->geometry_wkt !== $snapshot->geometry_wkt) {
                abort(409, 'A gleba ou o acesso mudou durante a consulta. Atualize a operação e tente novamente.');
            }

            return $result;
        });
    }

    private function catalog(): array
    {
        $cached = $this->cachedCatalog();
        if ($cached !== null) {
            return $cached;
        }
        $this->ensureNotPaused();
        $lock = Cache::lock(self::CACHE_KEY.':lock', 75);
        if (! $lock->get()) {
            throw new RsStationsException('A consulta às estações já está em andamento. Tente novamente.', 5);
        }
        try {
            $cached = $this->cachedCatalog();
            if ($cached !== null) {
                return $cached;
            }
            $this->ensureNotPaused();
            try {
                $catalog = $this->parse($this->fetch());
                $next = $catalog['nextUpdateAt'] === null ? null : CarbonImmutable::parse($catalog['nextUpdateAt']);
                $untilNext = $next === null ? 30 : $next->timestamp - now('UTC')->timestamp;
                if (! Cache::put(self::CACHE_KEY, $catalog, max(30, min(300, $untilNext)))) {
                    throw new RsStationsException('Não foi possível salvar o catálogo da Defesa Civil RS.');
                }

                return $catalog;
            } catch (RsStationsException $error) {
                Cache::put(self::RETRY_KEY, now('UTC')->timestamp + $error->retryAfterSeconds, $error->retryAfterSeconds);
                throw $error;
            }
        } finally {
            $lock->release();
        }
    }

    private function cachedCatalog(): ?array
    {
        $value = Cache::get(self::CACHE_KEY);
        if ($value === null) {
            return null;
        }
        if (! $this->validCatalog($value)) {
            Cache::forget(self::CACHE_KEY);
            Log::error('Consulta à Defesa Civil RS indisponível.', ['stage' => 'invalid_cache']);
            throw new RsStationsException('O catálogo salvo da Defesa Civil RS está inconsistente. Tente novamente.');
        }

        return $value;
    }

    private function validCatalog(mixed $catalog): bool
    {
        if (! is_array($catalog) || ! $this->cachedTime($catalog['fetchedAt'] ?? null)
            || ! array_key_exists('nextUpdateAt', $catalog)
            || ($catalog['nextUpdateAt'] !== null && ! $this->cachedTime($catalog['nextUpdateAt']))
            || ! is_int($catalog['totalStations'] ?? null) || $catalog['totalStations'] < 1 || $catalog['totalStations'] > 10000
            || ! is_int($catalog['omittedStations'] ?? null) || $catalog['omittedStations'] < 0
            || ! is_array($catalog['stations'] ?? null) || ! array_is_list($catalog['stations'])
            || count($catalog['stations']) === 0
            || count($catalog['stations']) + $catalog['omittedStations'] !== $catalog['totalStations']) {
            return false;
        }
        $codes = [];
        foreach ($catalog['stations'] as $station) {
            if (! is_array($station) || ! is_string($station['code'] ?? null)
                || $this->text($station['code']) !== $station['code']
                || ! is_string($station['name'] ?? null) || trim($station['name']) === ''
                || mb_strlen($station['name']) > 403 || preg_match('/[\x00-\x1f\x7f]/', $station['name'])
                || (! is_int($station['latitude'] ?? null) && ! is_float($station['latitude'] ?? null))
                || (! is_int($station['longitude'] ?? null) && ! is_float($station['longitude'] ?? null))
                || $this->coordinate($station['latitude'] ?? null, -90, 90) === null
                || $this->coordinate($station['longitude'] ?? null, -180, 180) === null
                || ! array_key_exists('observedAt', $station)
                || ($station['observedAt'] !== null && ! $this->cachedTime($station['observedAt']))
                || ! array_key_exists('maintenance', $station)
                || ($station['maintenance'] !== null && ! is_bool($station['maintenance']))
                || ! array_key_exists('riverName', $station)
                || ($station['riverName'] !== null && $this->text($station['riverName']) !== $station['riverName'])
                || ! in_array($station['riverSituation'] ?? null, ['normal', 'attention', 'alert', 'flood', 'no_reading', 'no_threshold', 'unknown'], true)
                || ! is_array($station['measurements'] ?? null)) {
                return false;
            }
            if (isset($codes[$station['code']])) {
                return false;
            }
            $codes[$station['code']] = true;
            foreach (self::MEASUREMENTS as $key => [$unit, $minimum, $maximum]) {
                $reading = $station['measurements'][$key] ?? null;
                if (! is_array($reading) || ($reading['unit'] ?? null) !== $unit
                    || ! array_key_exists('value', $reading) || ! array_key_exists('homologated', $reading)
                    || ($reading['homologated'] !== null && ! is_bool($reading['homologated']))) {
                    return false;
                }
                $number = $reading['value'];
                if (($reading['state'] ?? null) === 'available') {
                    if ((! is_int($number) && ! is_float($number)) || ! is_finite((float) $number)
                        || $number < $minimum || $number > $maximum) {
                        return false;
                    }
                } elseif (! in_array($reading['state'] ?? null, ['invalid', 'missing'], true) || $number !== null) {
                    return false;
                }
            }
        }

        return true;
    }

    private function cachedTime(mixed $value): bool
    {
        if (! is_string($value)
            || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $value)) {
            return false;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.u\Z', $value, new DateTimeZone('UTC'));

        return $time !== false && $time->format('Y-m-d\TH:i:s.u\Z') === $value;
    }

    private function ensureNotPaused(): void
    {
        $until = Cache::get(self::RETRY_KEY);
        if ($until !== null && (! is_int($until) || $until < 0)) {
            Log::error('Consulta à Defesa Civil RS indisponível.', ['stage' => 'invalid_retry_cache']);
            throw new RsStationsException('A pausa da Defesa Civil RS está inconsistente. Tente novamente.');
        }
        if ($until !== null && $until > now('UTC')->timestamp) {
            throw new RsStationsException('Consulta à Defesa Civil RS temporariamente pausada.', $until - now('UTC')->timestamp);
        }
    }

    private function fetch(): array
    {
        $sink = Utils::streamFor();
        $bytesWritten = 0;
        $limitExceeded = false;
        $limitedSink = FnStream::decorate($sink, [
            'write' => function (string $chunk) use ($sink, &$bytesWritten, &$limitExceeded): int {
                if ($bytesWritten + strlen($chunk) > self::MAX_BYTES) {
                    $limitExceeded = true;
                    throw new RuntimeException('Station response size limit exceeded.');
                }
                $written = $sink->write($chunk);
                $bytesWritten += $written;

                return $written;
            },
        ]);
        $stream = null;
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false, 'proxy' => '', 'sink' => $limitedSink])
                ->post(self::URL, ['query' => self::QUERY]);
            if (! $response->successful()) {
                $retry = $response->status() === 429 ? $this->retryAfter($response) : 30;
                throw new RsStationsException("A Defesa Civil RS respondeu com HTTP {$response->status()}.", $retry);
            }
            $stream = $response->toPsrResponse()->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $body = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(min(65536, self::MAX_BYTES - strlen($body) + 1));
                if ($chunk === '' && ! $stream->eof()) {
                    throw new RsStationsException('A resposta da Defesa Civil RS foi interrompida.');
                }
                $body .= $chunk;
                if (strlen($body) > self::MAX_BYTES) {
                    throw new RsStationsException('A resposta da Defesa Civil RS excedeu o limite de tamanho.');
                }
            }
            $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($payload)) {
                throw new RsStationsException('A Defesa Civil RS retornou uma resposta inválida.');
            }

            return $payload;
        } catch (RsStationsException $error) {
            throw $error;
        } catch (JsonException) {
            throw new RsStationsException('A Defesa Civil RS retornou uma resposta inválida.');
        } catch (RequestException|ConnectionException|RuntimeException $error) {
            if ($limitExceeded) {
                throw new RsStationsException('A resposta da Defesa Civil RS excedeu o limite de tamanho.');
            }
            Log::warning('Consulta à Defesa Civil RS indisponível.', ['stage' => 'transport', 'type' => class_basename($error)]);
            throw new RsStationsException('Não foi possível consultar as estações da Defesa Civil RS.');
        } finally {
            $stream?->close();
            $limitedSink->close();
        }
    }

    private function retryAfter(Response $response): int
    {
        $value = trim($response->header('Retry-After'));
        if (ctype_digit($value)) {
            $digits = ltrim($value, '0');
            $seconds = strlen($digits) > 9 ? self::MAX_RETRY_SECONDS : (int) $digits;

            return max(60, $seconds);
        }
        $date = $value === '' ? false : strtotime($value);

        return $date === false ? 60 : max(60, min(self::MAX_RETRY_SECONDS, $date - now('UTC')->timestamp));
    }

    private function parse(array $payload): array
    {
        $errors = $payload['errors'] ?? null;
        if (array_key_exists('errors', $payload) && (! is_array($errors) || count($errors) > 0)) {
            throw new RsStationsException('A Defesa Civil RS recusou a consulta de estações.');
        }
        $items = data_get($payload, 'data.tags_data.qualle_meteorologia');
        if (! is_array($items) || ! array_is_list($items) || count($items) === 0 || count($items) > 10000) {
            throw new RsStationsException('A Defesa Civil RS não retornou uma lista válida de estações.');
        }
        $codes = [];
        $stations = [];
        $omitted = 0;
        foreach ($items as $item) {
            $code = $this->text(data_get($item, 'codigo'));
            $latitude = $this->coordinate(data_get($item, 'position.latitude'), -90, 90);
            $longitude = $this->coordinate(data_get($item, 'position.longitude'), -180, 180);
            if ($code === null || $latitude === null || $longitude === null) {
                $omitted++;

                continue;
            }
            if (isset($codes[$code])) {
                throw new RsStationsException('A Defesa Civil RS retornou códigos de estação duplicados.');
            }
            $codes[$code] = true;
            $data = data_get($item, 'data');
            $general = $this->text(data_get($item, 'name.general'));
            $local = $this->text(data_get($item, 'name.local'));
            $name = implode(' - ', array_filter([$general, $local], fn ($value): bool => $value !== null));
            $river = data_get($data, 'rio');
            $stations[] = [
                'code' => $code,
                'name' => $name !== '' ? $name : $code,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'observedAt' => $this->time(data_get($item, 'timestamp'), true)?->toISOString(),
                'maintenance' => $this->boolean(data_get($item, 'resource.estacao.estado.manutencao.value')),
                'riverName' => $this->text(data_get($river, 'rio_nome.value')),
                'riverSituation' => $this->riverSituation($river),
                'measurements' => [
                    'temperature' => $this->measurement(data_get($data, 'temperatura'), 'atual', 'temperature'),
                    'humidity' => $this->measurement(data_get($data, 'umidade'), 'atual', 'humidity'),
                    'rain1h' => $this->measurement(data_get($data, 'chuva'), 'acumulado.h001', 'rain1h'),
                    'rain24h' => $this->measurement(data_get($data, 'chuva'), 'acumulado.h024', 'rain24h'),
                    'windMean' => $this->measurement(data_get($data, 'vento'), 'velocidade_media', 'windMean'),
                    'windMax' => $this->measurement(data_get($data, 'vento'), 'velocidade_maxima', 'windMax'),
                    'riverLevel' => $this->measurement($river, 'rio_nivel', 'riverLevel'),
                ],
            ];
        }
        if (count($stations) === 0) {
            throw new RsStationsException('Nenhuma estação da Defesa Civil RS tem coordenadas válidas.');
        }

        return [
            'fetchedAt' => now('UTC')->toISOString(),
            'nextUpdateAt' => $this->time(data_get($payload, 'data.tags_data.proximaAtualizacaoEm'), false)?->toISOString(),
            'totalStations' => count($items),
            'omittedStations' => $omitted,
            'stations' => $stations,
        ];
    }

    private function measurement(mixed $root, string $path, string $key): array
    {
        [$unit, $minimum, $maximum] = self::MEASUREMENTS[$key];
        $value = data_get($root, $path.'.value');
        $homologated = $this->boolean(data_get($root, 'homologacao.relacao.valido.value'));
        if ($value === null) {
            return ['value' => null, 'unit' => $unit, 'state' => 'missing', 'homologated' => $homologated];
        }
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)
            || $value < $minimum || $value > $maximum) {
            return ['value' => null, 'unit' => $unit, 'state' => 'invalid', 'homologated' => $homologated];
        }

        return ['value' => $value, 'unit' => $unit, 'state' => 'available', 'homologated' => $homologated];
    }

    private function riverSituation(mixed $river): string
    {
        $active = $this->boolean(data_get($river, 'rio_alarmes.inundacao.ativo.value'));
        $value = data_get($river, 'rio_alarmes.inundacao.status.value');
        if ($active === false) {
            return 'no_threshold';
        }
        if ($active !== true) {
            return 'unknown';
        }
        if ($value === null) {
            return 'no_reading';
        }
        if (! is_int($value) && ! is_float($value)) {
            return 'unknown';
        }

        return match ((float) $value) {
            0.0 => 'normal', 1.0 => 'attention', 2.0 => 'alert', 3.0 => 'flood', default => 'unknown',
        };
    }

    private function coordinate(mixed $value, float $minimum, float $maximum): ?float
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || (is_string($value) && (trim($value) === '' || ! is_numeric($value)))) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) && $number >= $minimum && $number <= $maximum ? $number : null;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value !== '' && mb_strlen($value) <= 200 && ! preg_match('/[\x00-\x1f\x7f]/', $value) ? $value : null;
    }

    private function boolean(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private function time(mixed $value, bool $local): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,3})?(Z|[+-]\d{2}:\d{2})?\z/i',
            $value,
            $parts,
        )) {
            return null;
        }
        $zone = $parts[7] ?? '';
        if (($local && $zone !== '') || (! $local && $zone === '')
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59
            || ($zone !== '' && strtoupper($zone) !== 'Z'
                && ((int) substr($zone, 1, 2) > 23 || (int) substr($zone, 4, 2) > 59))) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('America/Sao_Paulo'));
        } catch (DateMalformedStringException) {
            return null;
        }
        if ($local && $date->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            return null;
        }

        return CarbonImmutable::instance($date)->utc();
    }

    private function freshness(?string $observedAt): string
    {
        if ($observedAt === null) {
            return 'unknown';
        }
        $observed = CarbonImmutable::parse($observedAt);
        $now = CarbonImmutable::now('UTC');
        if ($observed->greaterThan($now)) {
            return 'future';
        }

        return $observed->lessThan($now->subMinutes(30)) ? 'stale' : 'recent';
    }

    private function distance(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
    {
        $latitudeDelta = deg2rad($latitudeB - $latitudeA);
        $longitudeDelta = deg2rad($longitudeB - $longitudeA);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitudeA)) * cos(deg2rad($latitudeB)) * sin($longitudeDelta / 2) ** 2;

        return 6371.0088 * 2 * asin(sqrt(min(1, max(0, $a))));
    }
}
