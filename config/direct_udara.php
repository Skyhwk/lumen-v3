<?php

return [
    // legacy = hanya jalur lama, dual = jalur lama dan salinan Direct dalam transaksi yang sama.
    'menus' => [
        'LINGKUNGAN_HIDUP' => env('DIRECT_UDARA_LINGKUNGAN_HIDUP', 'legacy'),
        'LINGKUNGAN_KERJA' => env('DIRECT_UDARA_LINGKUNGAN_KERJA', 'legacy'),
        'DIRECT_LAIN' => env('DIRECT_UDARA_DIRECT_LAIN', 'legacy'),
        'PARTIKULAT_METER' => env('DIRECT_UDARA_PARTIKULAT_METER', 'legacy'),
        'KEBISINGAN' => env('DIRECT_UDARA_KEBISINGAN', 'legacy'),
        'KEBISINGAN_PERSONAL' => env('DIRECT_UDARA_KEBISINGAN_PERSONAL', 'legacy'),
        'KEBISINGAN_SOUND_METER' => env('DIRECT_UDARA_KEBISINGAN_SOUND_METER', 'legacy'),
        'PENCAHAYAAN' => env('DIRECT_UDARA_PENCAHAYAAN', 'legacy'),
        'GETARAN' => env('DIRECT_UDARA_GETARAN', 'legacy'),
        'GETARAN_PERSONAL' => env('DIRECT_UDARA_GETARAN_PERSONAL', 'legacy'),
        'IKLIM_PANAS' => env('DIRECT_UDARA_IKLIM_PANAS', 'legacy'),
        'IKLIM_DINGIN' => env('DIRECT_UDARA_IKLIM_DINGIN', 'legacy'),
        'SINAR_UV' => env('DIRECT_UDARA_SINAR_UV', 'legacy'),
        'MEDAN_LM' => env('DIRECT_UDARA_MEDAN_LM', 'legacy'),
    ],
];
