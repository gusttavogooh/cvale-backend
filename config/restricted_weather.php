<?php

return [
    'cemaden' => [
        // Enable only after institutional authorization and review of the provider's current terms.
        // This permits one manual station-catalogue request, never measurements or token issuance.
        'manual_stations_enabled' => env('CEMADEN_MANUAL_STATIONS_ENABLED', false) === true,
        'provider_access_confirmed' => env('CEMADEN_PROVIDER_ACCESS_CONFIRMED', false) === true,
        'terms_accepted' => env('CEMADEN_TERMS_ACCEPTED', false) === true,
        // A legitimately issued PED JWT stays on the backend; application accounts are not provider accounts.
        'token' => env('CEMADEN_PED_TOKEN', ''),
    ],
];
