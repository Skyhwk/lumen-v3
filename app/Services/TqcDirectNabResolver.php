<?php

namespace App\Services;

use App\Models\DataLapanganCahaya;
use App\Models\DataLapanganGetaranPersonal;
use App\Models\DataLapanganIklimPanas;
use App\Models\DataLapanganKebisingan;
use App\Models\DataLapanganKebisinganPersonal;
use App\Models\DataLapanganMedanLM;
use App\Models\DataLapanganSinarUV;
use App\Models\OrderDetail;

class TqcDirectNabResolver
{
    private const LH_REGULASI_IDS = [46, 54, 151, 167, 168, 382, 1321, 1672, 1740, 1786, 1981, 1950];

    public function resolve(OrderDetail $sample, array $hasilRow, array $cfg, array $reg = []): ?string
    {
        $resolver = $cfg['resolver'] ?? '';

        switch ($resolver) {
            case 'kebisingan':
                return $this->nabKebisingan($sample, $reg);
            case 'kebisingan_personal':
                return $this->nabKebisinganPersonal($sample);
            case 'pencahayaan':
                return $this->nabPencahayaan($sample);
            case 'getaran_personal':
                return $this->nabGetaranPersonal($sample);
            case 'iklim':
                return $this->nabIklim($sample, $hasilRow);
            case 'medan_magnet':
            case 'gelombang_mikro':
                return $this->nabMedan($sample, $hasilRow);
            case 'sinar_uv':
                return $this->nabSinarUv($sample);
            default:
                return null;
        }
    }

    public static function isPlaceholderBaku($value): bool
    {
        if ($value === null) {
            return true;
        }
        if (is_array($value)) {
            return $value === [];
        }
        $str = trim((string) $value);
        if ($str === '' || $str === '-') {
            return true;
        }

        return is_numeric(str_replace(',', '.', $str)) && (float) str_replace(',', '.', $str) == 0.0;
    }

    public static function normalizeComparableNumber($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $prefix = '';
        if (preg_match('/^(<=|>=|<|>|=)\s*(.+)$/u', $raw, $m)) {
            $prefix = $m[1];
            $raw = trim($m[2]);
        }

        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $raw)) {
            $raw = str_replace(',', '', $raw);
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+,\d+$/', $raw) || preg_match('/^-?\d{1,3}(\.\d{3}){2,}$/', $raw)) {
            // Ribuan Eropa hanya jika ada desimal koma atau lebih dari satu grup ribuan.
            // Nilai lab seperti 0.926 / 1.234 tetap dibaca sebagai desimal.
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        } elseif (strpos($raw, ',') !== false && strpos($raw, '.') === false) {
            $raw = str_replace(',', '.', $raw);
        }

        return $prefix . $raw;
    }

    private function nabKebisingan(OrderDetail $sample, array $reg): ?string
    {
        $kategori = (string) $sample->kategori_3;
        $isLh = stripos($kategori, '24 Jam') !== false
            || in_array((int) ($reg['id'] ?? 0), self::LH_REGULASI_IDS, true);
        if ($isLh) {
            return null;
        }

        $lap = DataLapanganKebisingan::where('no_sampel', $sample->no_sampel)->first();
        $jam = $lap->jam_pemaparan ?? null;
        if ($jam === null || $jam === '') {
            return null;
        }

        $menit = $this->toMinutes($jam);
        $nab = $this->nabKebisinganByMenit($menit);

        return $nab !== null ? (string) $nab : null;
    }

    private function nabKebisinganPersonal(OrderDetail $sample): ?string
    {
        $lap = DataLapanganKebisinganPersonal::where('no_sampel', $sample->no_sampel)->first();
        $waktu = $lap->waktu_pengukuran ?? null;
        if (!$waktu) {
            return null;
        }

        if (is_numeric($waktu)) {
            $nab = $this->nabKebisinganByMenit($this->toMinutes($waktu));
            return $nab !== null ? (string) $nab : null;
        }

        preg_match('/(\d+(\.\d+)?)\s*Jam/i', (string) $waktu, $jamMatch);
        preg_match('/(\d+(\.\d+)?)\s*Menit/i', (string) $waktu, $menitMatch);
        $jam = isset($jamMatch[1]) ? (float) $jamMatch[1] : 0;
        $menit = isset($menitMatch[1]) ? (float) $menitMatch[1] : 0;
        if (!isset($jamMatch[1]) && !isset($menitMatch[1])) {
            if (is_numeric($waktu)) {
                $totalMenit = $this->toMinutes($waktu);
            } else {
                return null;
            }
        } else {
            $totalMenit = ($jam * 60) + $menit;
        }

        $nab = $this->nabKebisinganByMenit($totalMenit);
        return $nab !== null ? (string) $nab : null;
    }

    private function nabKebisinganByMenit($menit): ?int
    {
        $menit = (float) $menit;
        if ($menit >= 0.94 && $menit < 1.88) {
            return 112;
        }
        if ($menit >= 1.88 && $menit < 3.75) {
            return 109;
        }
        if ($menit >= 3.75 && $menit < 7.5) {
            return 106;
        }
        if ($menit >= 7.5 && $menit < 15) {
            return 103;
        }
        if ($menit >= 15 && $menit < 30) {
            return 100;
        }
        if ($menit >= 30 && $menit < 60) {
            return 97;
        }
        if ($menit >= 60 && $menit < 120) {
            return 94;
        }
        if ($menit >= 120 && $menit < 240) {
            return 91;
        }
        if ($menit >= 240 && $menit < 480) {
            return 88;
        }
        if ($menit >= 480) {
            return 85;
        }

        return null;
    }

    private function nabPencahayaan(OrderDetail $sample): ?string
    {
        $lap = DataLapanganCahaya::where('no_sampel', $sample->no_sampel)->first();
        $aktivitas = strtolower(trim((string) ($lap->aktifitas ?? '')));
        $lokasi = strtolower(trim((string) (($lap->keterangan ?? '') . ' ' . ($sample->keterangan_1 ?? ''))));
        $haystack = trim($aktivitas . ' ' . $lokasi);
        if ($haystack === '') {
            return null;
        }

        $rules = [
            ['5', ['darurat', 'emergency']],
            ['20', ['halaman', 'jalan', 'parkir', 'outdoor', 'taman']],
            ['50', ['gudang besar', 'kasar', 'tanah', 'batu', 'tangga', 'koridor']],
            ['100', ['toilet', 'kamar mandi', 'gudang', 'pengiriman', 'mesin uap', 'kasar']],
            ['200', ['perakitan', 'bubut', 'kayu', 'packing', 'pengemasan', 'produksi']],
            ['500-1000', ['mengetik', 'akuntan', 'inspeksi halus', 'ukir', 'jahit gelap']],
            ['300', ['administrasi', 'kantor', 'komputer', 'laptop', 'arsip']],
            ['1000', ['arloji', 'ekstra halus', 'extra halus']],
        ];

        foreach ($rules as [$nab, $keywords]) {
            foreach ($keywords as $keyword) {
                if ($keyword !== '' && strpos($haystack, strtolower(trim($keyword))) !== false) {
                    return $nab;
                }
            }
        }

        if (($lap->kategori ?? '') === 'Pencahayaan Umum') {
            return '300';
        }

        return null;
    }

    private function nabGetaranPersonal(OrderDetail $sample): ?string
    {
        $lap = DataLapanganGetaranPersonal::where('no_sampel', $sample->no_sampel)->first();
        if (!$lap) {
            return null;
        }

        $durasi = $this->sumDurasi($lap->durasi_paparan ?? null);
        if ($durasi <= 0) {
            return null;
        }

        $paparan = $durasi * 60;
        $param = $this->parameterLabel($sample);
        $isTl = stripos($param, 'TL') !== false || stripos((string) $sample->kategori_3, 'Lengan') !== false;

        if ($isTl) {
            if ($paparan < 30) {
                return '20';
            }
            if ($paparan < 60) {
                return '14';
            }
            if ($paparan < 120) {
                return '10';
            }
            if ($paparan < 240) {
                return '7';
            }
            if ($paparan < 360) {
                return '6';
            }
            if ($paparan <= 480) {
                return '5';
            }
            return '5';
        }

        if ($paparan == 30) {
            return '3.4644';
        }
        if ($paparan == 60) {
            return '2.4497';
        }
        if ($paparan == 120) {
            return '1.7322';
        }
        if ($paparan == 240) {
            return '1.2249';
        }
        if ($paparan == 480) {
            return '0.8661';
        }

        $hitung = 2.45 / sqrt($durasi);
        return (string) round($hitung, 4);
    }

    private function nabIklim(OrderDetail $sample, array $hasilRow): ?string
    {
        $param = (string) ($hasilRow['parameter'] ?? $this->parameterLabel($sample));
        if (stripos($param, 'IKD') !== false) {
            return null;
        }

        $lap = DataLapanganIklimPanas::where('no_sampel', $sample->no_sampel)->first();
        if (!$lap) {
            return null;
        }

        $waktuKerja = (float) ($lap->waktu_kerja ?: 8);
        $paparan = (float) ($lap->akumulasi_waktu_paparan ?: $waktuKerja);
        if ($waktuKerja <= 0) {
            $waktuKerja = 8;
        }
        $persen = ($paparan / $waktuKerja) * 100;
        $beban = $this->klasifikasiBebanIklim((string) ($lap->aktifitas ?? ''));

        $table = [
            '75-100' => ['ringan' => '31.0', 'sedang' => '28.0', 'berat' => '26.0'],
            '50-75' => ['ringan' => '31.0', 'sedang' => '29.0', 'berat' => '27.5'],
            '25-50' => ['ringan' => '32.0', 'sedang' => '30.0', 'berat' => '29.0'],
            '0-25' => ['ringan' => '32.5', 'sedang' => '31.5', 'berat' => '30.5'],
        ];

        if ($persen >= 75) {
            $slot = '75-100';
        } elseif ($persen >= 50) {
            $slot = '50-75';
        } elseif ($persen >= 25) {
            $slot = '25-50';
        } else {
            $slot = '0-25';
        }

        return $table[$slot][$beban] ?? null;
    }

    private function klasifikasiBebanIklim(string $aktivitas): string
    {
        $text = strtolower($aktivitas);
        $ringan = ['administrasi', 'komputer', 'laptop', 'kantor', 'duduk', 'tulis', 'customer service', 'distribusi'];
        $berat = ['angkat', 'angkut', 'cor', 'gali', 'tempa', 'angkat berat', 'manual handling'];
        foreach ($berat as $word) {
            if (strpos($text, $word) !== false) {
                return 'berat';
            }
        }
        foreach ($ringan as $word) {
            if (strpos($text, $word) !== false) {
                return 'ringan';
            }
        }

        return 'sedang';
    }

    private function nabMedan(OrderDetail $sample, array $hasilRow): ?string
    {
        $extra = $hasilRow['extra'] ?? [];
        $freq = $extra['rata_frekuensi'] ?? null;
        if ($freq === null) {
            $lap = DataLapanganMedanLM::where('no_sampel', $sample->no_sampel)->first();
            $freq = $this->averageFrequency($lap);
        }
        $hz = $this->toFloat($freq);
        if ($hz === null || $hz <= 0) {
            return null;
        }

        $nab = $this->hitungNabMedan($hz);
        if ($nab === null && $hz > 0 && $hz < 30000) {
            $nab = $this->hitungNabMedan($hz * 1000000);
        }
        if ($nab === null) {
            return null;
        }

        $param = strtolower((string) ($hasilRow['parameter'] ?? ''));
        if (strpos($param, 'listrik') !== false) {
            return $this->stringifyNab($nab['nab_medan_listrik'] ?? null);
        }
        if (strpos($param, 'magnet') !== false || strpos($param, 'magnit') !== false) {
            return $this->stringifyNab($nab['nab_medan_magnet'] ?? null);
        }

        return $this->stringifyNab($nab['nab_power_density'] ?? null);
    }

    private function hitungNabMedan(float $hz): ?array
    {
        $tabel = [
            ['min' => 30000, 'max' => 100000, 'power_density' => null, 'medan_listrik' => 1842, 'medan_magnet' => 163],
            ['min' => 100000, 'max' => 1000000, 'power_density' => null, 'medan_listrik' => 1842, 'medan_magnet' => '16.3/f'],
            ['min' => 1000000, 'max' => 30000000, 'power_density' => null, 'medan_listrik' => '1842/f', 'medan_magnet' => '16.3/f'],
            ['min' => 30000000, 'max' => 100000000, 'power_density' => null, 'medan_listrik' => 61.4, 'medan_magnet' => '16.3/f'],
            ['min' => 100000000, 'max' => 300000000, 'power_density' => 10, 'medan_listrik' => 61.4, 'medan_magnet' => 0.163],
            ['min' => 300000000, 'max' => 3000000000, 'power_density' => 'f/30', 'medan_listrik' => null, 'medan_magnet' => null],
            ['min' => 3000000000, 'max' => 30000000000, 'power_density' => 100, 'medan_listrik' => null, 'medan_magnet' => null],
        ];

        foreach ($tabel as $row) {
            if ($hz >= $row['min'] && $hz <= $row['max']) {
                $output = [
                    'nab_power_density' => null,
                    'nab_medan_listrik' => null,
                    'nab_medan_magnet' => null,
                ];
                if (is_string($row['power_density']) && $row['power_density'] === 'f/30') {
                    $output['nab_power_density'] = $hz / 30;
                } else {
                    $output['nab_power_density'] = $row['power_density'];
                }
                if (is_string($row['medan_listrik']) && $row['medan_listrik'] === '1842/f') {
                    $output['nab_medan_listrik'] = 1842 / $hz;
                } else {
                    $output['nab_medan_listrik'] = $row['medan_listrik'];
                }
                if (is_string($row['medan_magnet']) && $row['medan_magnet'] === '16.3/f') {
                    $output['nab_medan_magnet'] = 16.3 / $hz;
                } else {
                    $output['nab_medan_magnet'] = $row['medan_magnet'];
                }

                return $output;
            }
        }

        return null;
    }

    private function nabSinarUv(OrderDetail $sample): ?string
    {
        $lap = DataLapanganSinarUV::where('no_sampel', $sample->no_sampel)->first();
        $waktu = $lap->waktu_pemaparan ?? null;
        if ($waktu === null || $waktu === '') {
            return null;
        }
        $nab = $this->nabSinarUvByMenit((float) $waktu);
        return $nab !== null ? (string) $nab : null;
    }

    private function nabSinarUvByMenit(float $waktu): ?float
    {
        if ($waktu >= 480) {
            return 0.0001;
        }
        if ($waktu > 240 && $waktu < 480) {
            return 0.0001;
        }
        if ($waktu > 120 && $waktu <= 240) {
            return 0.0002;
        }
        if ($waktu > 60 && $waktu <= 120) {
            return 0.0004;
        }
        if ($waktu > 30 && $waktu <= 60) {
            return 0.0008;
        }
        if ($waktu > 15 && $waktu <= 30) {
            return 0.0017;
        }
        if ($waktu > 10 && $waktu <= 15) {
            return 0.0033;
        }
        if ($waktu > 5 && $waktu <= 10) {
            return 0.005;
        }
        if ($waktu > 1 && $waktu <= 5) {
            return 0.01;
        }
        if ($waktu > 0.5 && $waktu <= 1) {
            return 0.05;
        }
        if ($waktu > 0.1667 && $waktu <= 0.5) {
            return 0.1;
        }
        if ($waktu > 0.0167 && $waktu <= 0.1667) {
            return 0.3;
        }
        if ($waktu > 0.0083 && $waktu <= 0.0167) {
            return 3;
        }
        if ($waktu > 0.0017 && $waktu <= 0.0083) {
            return 6;
        }
        if ($waktu == 0.0017) {
            return 30;
        }

        return null;
    }

    private function averageFrequency($lap): ?float
    {
        if (!$lap) {
            return null;
        }
        $vals = [];
        foreach (['frekuensi_3', 'frekuensi_30', 'frekuensi_100'] as $field) {
            $decoded = json_decode($lap->$field ?? 'null', true);
            if (is_numeric($decoded)) {
                $vals[] = (float) $decoded;
            } elseif (is_numeric($lap->$field ?? null)) {
                $vals[] = (float) $lap->$field;
            }
        }
        if ($vals === []) {
            return $this->toFloat($lap->frekuensi_alat ?? null);
        }

        return array_sum($vals) / count($vals);
    }

    private function sumDurasi($raw): float
    {
        if ($raw === null || $raw === '') {
            return 0;
        }
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (is_array($decoded)) {
            return array_sum(array_map('floatval', $decoded));
        }

        return (float) $raw;
    }

    private function toMinutes($value): float
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_numeric($value)) {
            $num = (float) $value;
            return $num <= 24 ? $num * 60 : $num;
        }
        if (preg_match('/(\d+(\.\d+)?)/', (string) $value, $m)) {
            $num = (float) $m[1];
            return $num <= 24 ? $num * 60 : $num;
        }

        return 0;
    }

    private function toFloat($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $norm = self::normalizeComparableNumber($value);
        if ($norm === null || !is_numeric($norm)) {
            if (preg_match('/-?\d+(?:[.,]\d+)?/', (string) $value, $m)) {
                return (float) str_replace(',', '.', $m[0]);
            }
            return null;
        }

        return (float) $norm;
    }

    private function stringifyNab($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $formatted = rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');
            return $formatted === '-0' ? '0' : $formatted;
        }

        return (string) $value;
    }

    private function parameterLabel(OrderDetail $sample): string
    {
        $decoded = json_decode(html_entity_decode((string) $sample->parameter, ENT_QUOTES, 'UTF-8'), true);
        if (is_array($decoded) && isset($decoded[0])) {
            $parts = explode(';', (string) $decoded[0]);
            return isset($parts[1]) ? trim($parts[1]) : trim($parts[0]);
        }

        return trim((string) $sample->parameter);
    }
}
