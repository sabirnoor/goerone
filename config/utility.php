<?php

return [
    'uat_bbps' => env('SCRIZAPAY_UAT_BBPS_PAYMENT', false),
    'enabled' => env('SCRIZAPAY_ENABLED', false),
    'environment' => env('SCRIZAPAY_ENVIRONMENT'),
    'token' => env('SCRIZAPAY_TOKEN'),
    'balance_agency_ids' => env('SCRIZAPAY_BALANCE_AGENCY_IDS', env('SCRIZAPAY_BALANCE_AGENCY_ID', '')),
];
