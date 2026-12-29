<?php

return [
    // legacy: hanya WS lama. dual: tambahkan salinan pada transaksi submit yang sama.
    'mode' => env('INPUT_ANALYST_UDARA_WRITE_MODE', 'legacy'),
    // Daftar metode dipisahkan koma, misalnya spektro_uv_vis,icp,gravimetri.
    'methods' => array_map('trim', explode(',', (string) env('INPUT_ANALYST_UDARA_METHODS', ''))),
];
