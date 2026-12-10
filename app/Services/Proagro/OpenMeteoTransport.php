<?php

namespace App\Services\Proagro;

use CurlHandle;
use Illuminate\Support\Facades\Log;

class OpenMeteoTransport
{
    private const URL = 'https://customer-api.open-meteo.com/v1/forecast';

    private const MAX_BYTES = 262144;

    /**
     * @param  array{latitude: float, longitude: float}  $point
     * @return array{status: int, retryAfter: ?string, body: string}
     */
    public function forecast(string $key, array $point): array
    {
        if (! function_exists('curl_init')) {
            Log::error('Previsão meteorológica indisponível.', ['stage' => 'curl_unavailable']);
            throw new WeatherForecastException('A previsão meteorológica está indisponível neste ambiente.');
        }

        $query = http_build_query([
            'apikey' => $key,
            'latitude' => $point['latitude'],
            'longitude' => $point['longitude'],
            'timezone' => 'GMT',
            'forecast_days' => 7,
            'temperature_unit' => 'celsius',
            'wind_speed_unit' => 'kmh',
            'precipitation_unit' => 'mm',
            'daily' => 'weather_code,temperature_2m_min,temperature_2m_max,precipitation_sum,'
                .'precipitation_probability_max,wind_speed_10m_max,wind_gusts_10m_max,et0_fao_evapotranspiration',
        ], '', '&', PHP_QUERY_RFC3986);
        $handle = curl_init(self::URL.'?'.$query);
        if ($handle === false) {
            throw new WeatherForecastException('Não foi possível iniciar a consulta meteorológica.');
        }

        $body = '';
        $retryAfter = null;
        $tooLarge = false;
        try {
            $configured = curl_setopt_array($handle, [
                CURLOPT_PROXY => '',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_VERBOSE => false,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
                CURLOPT_WRITEFUNCTION => function (CurlHandle $curl, string $chunk) use (&$body, &$tooLarge): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        $tooLarge = true;

                        return 0;
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => function (CurlHandle $curl, string $header) use (&$retryAfter): int {
                    if (preg_match('/\ARetry-After:\s*([^\r\n]{1,64})\s*\r?\n\z/i', $header, $match)) {
                        $retryAfter = trim($match[1]);
                    }

                    return strlen($header);
                },
            ]);
            if (! $configured) {
                Log::error('Previsão meteorológica indisponível.', ['stage' => 'curl_configuration']);
                throw new WeatherForecastException('Não foi possível iniciar a consulta meteorológica.');
            }
            $success = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $errorCode = curl_errno($handle);
        } finally {
            curl_close($handle);
        }

        if ($tooLarge) {
            Log::warning('Previsão meteorológica indisponível.', ['stage' => 'response_limit']);
            throw new WeatherForecastException('A resposta meteorológica excedeu o limite permitido.');
        }
        if ($success === false) {
            Log::warning('Previsão meteorológica indisponível.', ['stage' => 'transport', 'curl_code' => $errorCode]);
            throw new WeatherForecastException('Não foi possível consultar a previsão meteorológica.');
        }

        return ['status' => $status, 'retryAfter' => $retryAfter, 'body' => $body];
    }
}
