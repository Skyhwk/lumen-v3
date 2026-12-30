<?php

return [
    // legacy: hanya WS lama. dual: tambahkan salinan pada transaksi submit yang sama.
    'mode' => env('INPUT_ANALYST_UDARA_WRITE_MODE', 'legacy'),
    // Pembacaan WS Final Analyst: legacy sampai sumber baru dialihkan.
    'read_mode' => env('INPUT_ANALYST_UDARA_READ_MODE', 'legacy'),
    // Daftar eksplisit, termasuk swab_test bila integrasi controller sudah tersedia.
    'methods' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('INPUT_ANALYST_UDARA_METHODS', ''))
    ))),
    'supported_methods' => [
        'spektro_uv_vis' => 'SPEKTRO UV-VIS',
        'icp' => 'ICP',
        'gravimetri' => 'GRAVIMETRI',
        'debu_personal' => 'DEBU PERSONAL',
        'dust_fall' => 'DUSTFALL',
        'mikrobiologi' => 'MIKROBIOLOGI UDARA',
        'swab_test' => 'SWAB TEST',
        'other' => 'OTHER',
    ],
];
