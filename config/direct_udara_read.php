<?php

return [
    // legacy = pembacaan lama, compare = bandingkan tanpa mengubah respons, direct = baca hasil_direct_udara.
    // Terpisah dari config/direct_udara.php yang mengatur penyimpanan.
    'menus' => [
        'LINGKUNGAN_HIDUP' => env('DIRECT_UDARA_READ_LINGKUNGAN_HIDUP', 'legacy'),
        'LINGKUNGAN_KERJA' => env('DIRECT_UDARA_READ_LINGKUNGAN_KERJA', 'legacy'),
        'DIRECT_LAIN' => env('DIRECT_UDARA_READ_DIRECT_LAIN', 'legacy'),
        'PARTIKULAT_METER' => env('DIRECT_UDARA_READ_PARTIKULAT_METER', 'legacy'),
        'IKLIM_PANAS' => env('DIRECT_UDARA_READ_IKLIM_PANAS', 'legacy'),
        'IKLIM_DINGIN' => env('DIRECT_UDARA_READ_IKLIM_DINGIN', 'legacy'),
        'PENCAHAYAAN' => env('DIRECT_UDARA_READ_PENCAHAYAAN', 'legacy'),
    ],
];
