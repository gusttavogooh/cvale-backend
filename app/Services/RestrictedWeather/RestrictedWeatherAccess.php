<?php

namespace App\Services\RestrictedWeather;

class RestrictedWeatherAccess
{
    public const CEMADEN_DOCUMENTATION = 'https://sws.cemaden.gov.br/PED/api/ui/';

    public const CEMADEN_SCHEMA = 'https://sws.cemaden.gov.br/PED/api/ui/swagger.json';

    public const CEMADEN_STATIONS = 'https://sws.cemaden.gov.br/PED/rest/pcds-cadastro/estacoes';

    public const EPAGRI_PORTAL = 'https://ciram.epagri.sc.gov.br/dadosambientaispublicos/index.jsp';

    public const EPAGRI_MANUAL = 'https://ciram.epagri.sc.gov.br/ciram_arquivos/site/manual_download_dados_ambientais.pdf';

    public const EPAGRI_REGISTRATION = 'https://ciram.epagri.sc.gov.br/dadosambientaispublicos/cad_pf.jsp';

    public const EPAGRI_DATA_REQUEST = 'https://ciram.epagri.sc.gov.br/index.php/solucoes/solicitacao-de-dados/';

    public const EPAGRI_REPORT_REQUEST = 'https://ciram.epagri.sc.gov.br/index.php/solucoes/solicitacao-de-laudo/';

    public const MAX_BYTES = 131_072;

    public const MAX_STATIONS = 100;

    public const TIMEOUT_SECONDS = 8;

    /**
     * Documentation was read publicly on 2026-11-19, without authenticating or acquiring data.
     * PED 2.0.2 declares string response schemas with JSON examples, not complete typed definitions.
     * The station example has codestacao, id_tipoestacao and nome, with no measurements or units.
     * Measurement examples have offset=null and unzoned datahora; no timezone is inferred here.
     * Epagri's public login/registration pages do not establish an anonymous API or a file schema.
     */
    public function describe(): array
    {
        $blockers = $this->cemadenBlockers();

        return [
            'schema' => 'restricted-weather/access/1',
            'checkedAt' => now()->utc()->toISOString(),
            'availability' => 'not_checked',
            'automaticAcquisition' => false,
            'automaticIngestion' => false,
            'cemaden' => [
                'documentationUrl' => self::CEMADEN_DOCUMENTATION,
                'schemaUrl' => self::CEMADEN_SCHEMA,
                'documentedVersion' => '2.0.2',
                'documentationCheckedOn' => '2026-11-19',
                'catalogue' => [
                    'state' => $blockers === [] ? 'ready_for_manual_request' : 'blocked',
                    'blockers' => $blockers,
                    'nature' => 'station_catalog_only',
                    'limits' => $this->limits(),
                ],
                'measurements' => [
                    'state' => 'blocked',
                    'blocker' => 'MEASUREMENT_TIMEZONE_AND_QUALITY_CONTRACT_REQUIRED',
                    'timezone' => null,
                    'normalizedUnits' => false,
                    'documentedRecentHours' => 3,
                    'documentedLegacyStationMaxDays' => 30,
                    'documentedLegacyNetworkMaxDays' => 1,
                    'documentedScrollSeconds' => 30,
                ],
            ],
            'epagri' => [
                'state' => 'blocked',
                'blockers' => ['PROVIDER_LOGIN_AND_TERMS_REQUIRED', 'DOCUMENTED_API_AND_FILE_SCHEMA_REQUIRED'],
                'portalUrl' => self::EPAGRI_PORTAL,
                'registrationUrl' => self::EPAGRI_REGISTRATION,
                'manualUrl' => self::EPAGRI_MANUAL,
                'dataRequestUrl' => self::EPAGRI_DATA_REQUEST,
                'reportRequestUrl' => self::EPAGRI_REPORT_REQUEST,
                'documentationCheckedOn' => '2026-11-19',
                'offeredHistoryMonths' => 24,
                'resolution' => 'hourly',
                'quality' => 'raw',
                'apiAvailable' => false,
                'importAvailable' => false,
            ],
        ];
    }

    public function limits(): array
    {
        // These are local safety budgets, not provider quotas or promises of complete coverage.
        return [
            'scope' => 'local_safety_budget',
            'municipalities' => 1,
            'requests' => 1,
            'maxBytes' => self::MAX_BYTES,
            'maxStations' => self::MAX_STATIONS,
            'timeoutSeconds' => self::TIMEOUT_SECONDS,
        ];
    }

    public function cemadenBlockers(): array
    {
        $blockers = [];
        foreach ([
            'manual_stations_enabled' => 'CEMADEN_MANUAL_DISABLED',
            'provider_access_confirmed' => 'PROVIDER_AUTHORIZATION_REQUIRED',
            'terms_accepted' => 'PROVIDER_TERMS_REQUIRED',
        ] as $setting => $blocker) {
            if (config('restricted_weather.cemaden.'.$setting) !== true) {
                $blockers[] = $blocker;
            }
        }
        $token = config('restricted_weather.cemaden.token');
        if ($token === null || $token === '') {
            $blockers[] = 'PROVIDER_TOKEN_REQUIRED';
        } elseif (! is_string($token) || strlen($token) > 8192
            || ! preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/', $token)) {
            $blockers[] = 'PROVIDER_TOKEN_INVALID';
        }

        return $blockers;
    }

    public function cemadenToken(): string
    {
        $blockers = $this->cemadenBlockers();
        if ($blockers !== []) {
            throw new RestrictedWeatherException(
                $blockers[0],
                'Aquisição bloqueada. A habilitação administrativa, a autorização do fornecedor, os termos e um JWT legítimo no backend são obrigatórios. Nenhuma consulta externa foi feita.',
                409,
            );
        }

        // Syntactic validation does not verify signature, expiration, entitlement or live availability.
        return config('restricted_weather.cemaden.token');
    }
}
