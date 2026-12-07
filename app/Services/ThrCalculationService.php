<?php

namespace App\Services;

use Carbon\Carbon;

class ThrCalculationService
{
    public const JENIS_HARI_RAYA = 'hari_raya';
    public const JENIS_BULAN_LAHIR = 'bulan_lahir';

    /** Status yang dikecualikan dari THR. */
    public const EXCLUDED_STATUS = ['Training', 'Magang/Intern'];

    public const HARI_RAYA_OPTIONS = [
        'Idul Fitri',
        'Idul Adha',
        'Natal',
        'Nyepi',
        'Waisak',
        'Imlek',
    ];

    public const BULAN_OPTIONS = [
        'Januari',
        'Februari',
        'Maret',
        'April',
        'Mei',
        'Juni',
        'Juli',
        'Agustus',
        'September',
        'Oktober',
        'November',
        'Desember',
    ];

    public function validateHeaderInput(string $jenisThr, ?string $pilihan): array
    {
        $errors = [];
        $jenis = trim($jenisThr);
        $choice = trim((string) $pilihan);

        if (!in_array($jenis, [self::JENIS_HARI_RAYA, self::JENIS_BULAN_LAHIR], true)) {
            $errors['jenis_thr'] = 'Jenis THR wajib dipilih: Hari Raya atau Bulan Lahir.';
        }

        if ($jenis === self::JENIS_HARI_RAYA) {
            if ($choice === '' || !in_array($choice, self::HARI_RAYA_OPTIONS, true)) {
                $errors['pilihan'] = 'Pilihan hari raya wajib diisi dan harus sesuai Master Gaji.';
            }
        }

        if ($jenis === self::JENIS_BULAN_LAHIR) {
            if ($choice === '' || !in_array($choice, self::BULAN_OPTIONS, true)) {
                $errors['pilihan'] = 'Pilihan bulan wajib diisi (Januari–Desember).';
            }
        }

        return $errors;
    }

    public function resolveReferenceDate(int $tahun, string $jenisThr, string $pilihan): Carbon
    {
        if ($jenisThr === self::JENIS_BULAN_LAHIR) {
            $monthIndex = array_search($pilihan, self::BULAN_OPTIONS, true);
            $month = $monthIndex === false ? 12 : ((int) $monthIndex + 1);
            return Carbon::create($tahun, $month, 1)->endOfMonth()->startOfDay();
        }

        return Carbon::create($tahun, 12, 31)->startOfDay();
    }

    public function calculateMasaKerja(?string $tglMulaiKerja, Carbon $referenceDate): array
    {
        if (!$tglMulaiKerja) {
            return [
                'bulan' => 0,
                'label' => '-',
            ];
        }

        try {
            $start = Carbon::parse($tglMulaiKerja)->startOfDay();
        } catch (\Throwable $e) {
            return [
                'bulan' => 0,
                'label' => '-',
            ];
        }

        if ($start->greaterThan($referenceDate)) {
            return [
                'bulan' => 0,
                'label' => '0 bulan',
            ];
        }

        $bulan = $start->diffInMonths($referenceDate);
        $sisaHari = $start->copy()->addMonths($bulan)->diffInDays($referenceDate);
        $tahun = intdiv($bulan, 12);
        $sisaBulan = $bulan % 12;

        if ($tahun > 0 && $sisaBulan > 0) {
            $label = "{$tahun} tahun {$sisaBulan} bulan";
        } elseif ($tahun > 0) {
            $label = "{$tahun} tahun";
        } elseif ($bulan > 0) {
            $label = "{$bulan} bulan";
        } elseif ($sisaHari > 0) {
            $label = "{$sisaHari} hari";
        } else {
            $label = '0 bulan';
        }

        return [
            'bulan' => (int) $bulan,
            'label' => $label,
        ];
    }

    /**
     * Aturan THR:
     * - >= 12 bulan: 1 x gaji pokok
     * - 1..11 bulan: (masa kerja / 12) x gaji pokok
     * - < 1 bulan: 0
     */
    public function calculateThrSebelumPotongan(float $gajiPokok, int $masaKerjaBulan): float
    {
        $gaji = max(0, round($gajiPokok, 0));
        if ($masaKerjaBulan >= 12) {
            return $gaji;
        }
        if ($masaKerjaBulan < 1) {
            return 0;
        }

        return round(($gaji * $masaKerjaBulan) / 12, 0);
    }

    public function calculateJumlahThr(float $thrSebelumPotongan, $potongan): array
    {
        if ($potongan === null || $potongan === '') {
            return [
                'ok' => false,
                'error' => 'Potongan harus berupa angka.',
                'potongan' => null,
                'jumlah_thr' => null,
            ];
        }

        if (!is_numeric($potongan)) {
            return [
                'ok' => false,
                'error' => 'Potongan harus berupa angka.',
                'potongan' => null,
                'jumlah_thr' => null,
            ];
        }

        $potonganValue = round((float) $potongan, 0);
        if ($potonganValue < 0) {
            return [
                'ok' => false,
                'error' => 'Potongan tidak boleh negatif.',
                'potongan' => $potonganValue,
                'jumlah_thr' => null,
            ];
        }

        if ($potonganValue > $thrSebelumPotongan) {
            return [
                'ok' => false,
                'error' => 'Potongan tidak boleh melebihi nominal THR sebelum potongan.',
                'potongan' => $potonganValue,
                'jumlah_thr' => null,
            ];
        }

        return [
            'ok' => true,
            'error' => null,
            'potongan' => $potonganValue,
            'jumlah_thr' => round($thrSebelumPotongan - $potonganValue, 0),
        ];
    }
}
