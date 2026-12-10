<?php

namespace App\Services\ZarcRisks;

use App\Services\Integrations\PublicIntegrationHttp;
use App\Services\Integrations\ZarcPublicCatalog;

class ZarcRiskContract
{
    public const VERSION = 'mapa-zarc-tabua-2026/1';

    public const DICTIONARY_ID = 'bebb0ebb-bc75-460c-b900-a7a1ebd87bee';

    public const DICTIONARY_REVISION = '57aca15c-84a7-4050-97f1-9ca0d5372afe';

    public const DICTIONARY_SHA256 = '2143127cd635744e54b496a876e80be3e53bc0d1508b8885e321b2bc35d4917c';

    public const MAX_CSV_BYTES = 314_572_800;

    public const MAX_METADATA_BYTES = 1_048_576;

    public const MAX_LINE_BYTES = 16_384;

    public const MAX_PAGE_SIZE = 100;

    public const MAX_ROWS = 3_000_000;

    public const MAX_IMPORT_SECONDS = 900;

    public const HEADER = [
        'Nome_cultura', 'SafraIni', 'SafraFin', 'Cod_Cultura', 'Cod_Ciclo', 'Cod_Solo',
        'geocodigo', 'UF', 'municipio', 'Cod_Clima', 'Nome_Clima',
        'Cod_Outros_Manejos', 'Nome_Outros_Manejos', 'Produtividade', 'Cod_NM',
        'Cod_Munic', 'Cod_Meso', 'Cod_Micro', 'Portaria',
        'dec1', 'dec2', 'dec3', 'dec4', 'dec5', 'dec6', 'dec7', 'dec8', 'dec9',
        'dec10', 'dec11', 'dec12', 'dec13', 'dec14', 'dec15', 'dec16', 'dec17', 'dec18',
        'dec19', 'dec20', 'dec21', 'dec22', 'dec23', 'dec24', 'dec25', 'dec26', 'dec27',
        'dec28', 'dec29', 'dec30', 'dec31', 'dec32', 'dec33', 'dec34', 'dec35', 'dec36',
    ];

    public const SOILS = [
        '1' => 'Arenoso', '2' => 'Textura Média', '3' => 'Argiloso',
        '11' => 'AD1', '12' => 'AD2', '13' => 'AD3', '14' => 'AD4', '15' => 'AD5', '16' => 'AD6',
    ];

    public const CYCLES = [
        '13' => 'Perene', '19' => 'Semiperene', '20' => 'Grupo I', '21' => 'Grupo II',
        '22' => 'Grupo III', '24' => 'Grupo IV', '25' => 'Grupo V', '26' => 'Grupo VI',
    ];

    public const CLIMATES = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '11'];

    public const MANAGEMENTS = ['1', '2', '3'];

    public const MANAGEMENT_LEVELS = ['0', '1', '2', '3', '4'];

    public const PERIOD_VALUES = ['0', '20', '30', '40'];

    public const STATES = [
        'RO', 'AC', 'AM', 'RR', 'PA', 'AP', 'TO', 'MA', 'PI', 'CE', 'RN', 'PB', 'PE', 'AL',
        'SE', 'BA', 'MG', 'ES', 'RJ', 'SP', 'PR', 'SC', 'RS', 'MS', 'MT', 'GO', 'DF',
    ];

    public static function validHash(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[a-f0-9]{64}\z/', $value);
    }

    public static function validUuid(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $value);
    }

    public static function validMunicipality(mixed $value): bool
    {
        return is_string($value)
            && (bool) preg_match('/\A(?:1[1-7]|2[1-9]|3[1235]|4[1-3]|5[0-3])[0-9]{5}\z/', $value);
    }

    public static function validCode(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[0-9]{1,20}\z/', $value);
    }

    public static function validResourceUrl(mixed $url, string $id, string $extension): bool
    {
        return self::validUuid($id) && in_array($extension, ['csv', 'pdf'], true) && is_string($url) && strlen($url) <= 2048
            && (bool) preg_match('~\Ahttps://dados\.agricultura\.gov\.br/dataset/'
                .ZarcPublicCatalog::DATASET_ID.'/resource/'.preg_quote($id, '~')
                .'/download/[a-z0-9._-]+\.'.$extension.'\z~', $url);
    }

    public static function catalogUrl(): string
    {
        return PublicIntegrationHttp::ZARC_CATALOG.'?id='.ZarcPublicCatalog::DATASET_ID;
    }

    public static function limitations(): array
    {
        // The verified PDF names dec1..dec36 but does not define the numeric legend or a percentage unit.
        return [
            'periodValueUnit' => 'official_source_code',
            'periodValueMeaning' => 'not_defined_in_verified_dictionary',
            'interpretedRiskPercent' => null,
            'zeroMeansNoRisk' => false,
            'productivityUnit' => null,
            'productivityMeaning' => 'classification_not_yield',
            'managementLevelZeroMeaning' => 'not_defined_in_verified_dictionary',
            'calendarYearInferred' => false,
            'insuranceEligibilityAssessed' => false,
            'message' => 'Valores de decêndio reproduzidos literalmente. O dicionário verificado não define a legenda numérica; zero não significa risco zero. Classificação de produtividade não é rendimento. Cod_NM 0 ocorre na fonte, mas não possui legenda no dicionário. Consulte também a portaria; estes dados não atestam elegibilidade, enquadramento ou cobertura Proagro.',
        ];
    }

    public static function period(int $number): array
    {
        $position = ($number - 1) % 3;

        return [
            'number' => $number,
            'month' => intdiv($number - 1, 3) + 1,
            'startDay' => $position * 10 + 1,
            'endDay' => $position === 2 ? 'last_day_of_month' : ($position + 1) * 10,
            'calendarYear' => null,
        ];
    }
}
