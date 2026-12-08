<?php

return [
    // Must match the API_TOKEN used by Python when it calls Lumen.
    'worker_token' => env('THR_DISBURSEMENT_WORKER_TOKEN', ''),
    'mybank_company_id' => env('THR_MYBANK_COMPANY_ID'),
    'mybank_debit_account' => env('THR_MYBANK_DEBIT_ACCOUNT'),
];
