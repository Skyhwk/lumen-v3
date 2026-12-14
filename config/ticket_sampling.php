<?php

return [
    // Tambahkan kategori yang perlu persetujuan, misalnya: perubahan_data,perubahan_jadwal.
    'approval_categories' => array_map(
        static fn ($category) => strtolower(str_replace(' ', '_', trim($category))),
        explode(',', (string) env('TICKET_SAMPLING_APPROVAL_CATEGORIES', 'perubahan_data'))
    ),
];
