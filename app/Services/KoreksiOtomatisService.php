<?php

namespace App\Services;

use App\Models\AnalystFormula as Formula;
use App\Models\Ftc;
use App\Models\LingkunganHeader;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use App\Services\AnalystFormula;
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;

/**
 * Koreksi otomatis hasil Spektro UV-VIS Udara saat approve analysis.
 *
 * Alur:
 * 1. Ambil ws_udara (hasil1..hasil26), ws_value_lingkungan, data_shift (input analis).
 * 2. Tentukan tier H+n dari selisih hari scan lab (t_ftc.ftc_laboratory) vs order_detail.tanggal_terima.
 * 3. Pilih aturan SO2.xlsx — hanya ubah konsentrasi sampel (ks / data_shift.sample), bukan hasil worksheet.
 * 4. Rekalkulasi via HelpersFormula — kirim data mentah yang helper baca (dari ws_udara) + ks/kb hasil adjust.
 * 5. Tulis hasil rekalkulasi ke f_koreksi_1..f_koreksi_26 pada ws_udara (hasil asli tidak diganti).
 */
class KoreksiOtomatisService
{
    /** @var array<string, string> */
    private const HANDLERS = [
        'SO2' => 'koreksiParameterSo2',
    ];

    /**
     * @return array<string, mixed>|null
     */
    public static function koreksiOtomatis(LingkunganHeader $header): ?array
    {
        $header->loadMissing(['ws_udara', 'ws_value', 'order_detail']);

        $parameter = trim((string) $header->parameter);
        if ($parameter === '' || !isset(self::HANDLERS[$parameter])) {
            return null;
        }

        $wsUdara = $header->ws_udara;
        if (!$wsUdara instanceof WsValueUdara) {
            throw new InvalidArgumentException(
                'Data ws_udara tidak ditemukan untuk lingkungan_header id ' . $header->id
            );
        }

        $handler = self::HANDLERS[$parameter];
        $payload = self::bangunPayloadKoreksi($header, $wsUdara);

        return self::$handler($header, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private static function bangunPayloadKoreksi(LingkunganHeader $header, WsValueUdara $wsUdara): array
    {
        $min = (int) config('column_ws.ws_value_udara.min', 1);
        $max = (int) config('column_ws.ws_value_udara.max', 26);

        $hasilWorksheet = [];
        for ($i = $min; $i <= $max; $i++) {
            $key = 'hasil' . $i;
            $hasilWorksheet[$key] = $wsUdara->{$key} ?? null;
        }

        $dataShift = self::parseDataShift($header->data_shift);
        $konsentrasiInput = self::ambilKonsentrasiDariDataShift($dataShift);

        $wsLingkungan = $header->ws_value instanceof WsValueLingkungan ? $header->ws_value : null;

        return [
            'ws_udara' => $wsUdara,
            'ws_lingkungan' => $wsLingkungan,
            'hasil_worksheet' => $hasilWorksheet,
            'data_shift' => $dataShift,
            'konsentrasi_input_analis' => $konsentrasiInput,
            // C1 udara = hasil1 (bisa numerik atau "<25.91" jika di bawah MDL)
            'hasil1' => $hasilWorksheet['hasil1'] ?? null,
            'tier_scan' => self::hitungTierScanHPlus($header),
        ];
    }

    /**
     * SO2 — adjust konsentrasi sampel saja, lalu rekalkulasi helper (hasil dari rumus, bukan adjust per kolom hasil).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function koreksiParameterSo2(LingkunganHeader $header, array $payload): array
    {
        $konsentrasi = $payload['konsentrasi_input_analis'];
        if ($konsentrasi === null) {
            throw new RuntimeException('SO2 koreksi: data_shift / konsentrasi input analis kosong.');
        }

        $hasil1 = $payload['hasil1'];
        $tier = (int) $payload['tier_scan'];
        $idParameter = (int) $header->id_parameter;

        $aturan = self::pilihAturanSo2($konsentrasi, $hasil1, $idParameter);
        $c1DiBawahMdl = self::hasilC1DiBawahMdl($hasil1, $idParameter);
        $dataShiftAdjusted = self::sesuaikanDataShiftSo2($payload['data_shift'], $aturan, $tier);

        $dataKalkulasi = self::rekalkulasiHelperFormula($header, $payload, $dataShiftAdjusted);
        /** @var WsValueUdara $wsUdara */
        $wsUdara = $payload['ws_udara'];
        $fKoreksi = self::mapHasilKalkulasiKeFKoreksi(
            $payload['hasil_worksheet'],
            $dataKalkulasi,
            $wsUdara
        );

        return [
            'parameter' => 'SO2',
            'aturan_no' => $aturan,
            'tier_scan' => $tier,
            'tier_label' => self::labelTierScan($tier),
            'hasil1' => $hasil1,
            'c1_di_bawah_mdl' => $c1DiBawahMdl,
            'mdl_hasil1' => MdlUdaraService::limitForWsIndex(
                MdlUdaraService::activeRowForParameter($idParameter),
                1
            ),
            'konsentrasi_input_analis' => $konsentrasi,
            'data_shift_sesudah_adjust' => $dataShiftAdjusted,
            'f_koreksi' => $fKoreksi,
            'data_kalkulasi' => $dataKalkulasi,
        ];
    }

    /**
     * H+n = selisih hari (date) ftc_laboratory − tanggal_terima.
     * Contoh: terima 22-12-2026, scan lab 23-12-2026 → H+1.
     */
    private static function hitungTierScanHPlus(LingkunganHeader $header): int
    {
        $order = $header->order_detail;
        if (!$order || empty($order->tanggal_terima)) {
            return 1;
        }

        $ftc = Ftc::where('no_sample', $header->no_sampel)->where('is_active', true)->first();
        if (!$ftc || empty($ftc->ftc_laboratory)) {
            return 1;
        }

        $tanggalTerima = Carbon::parse($order->tanggal_terima)->startOfDay();
        $tanggalScan = Carbon::parse($ftc->ftc_laboratory)->startOfDay();
        $selisihHari = $tanggalTerima->diffInDays($tanggalScan);

        if ($selisihHari < 1) {
            $selisihHari = 1;
        }

        return min(6, $selisihHari);
    }

    /**
     * Rekalkulasi penuh memakai class di App\HelpersFormula (sama seperti input parameter).
     *
     * @param list<array{sample: float|null, blanko: float|null}> $dataShiftAdjusted
     * @return array<string, mixed>
     */
    private static function rekalkulasiHelperFormula(
        LingkunganHeader $header,
        array $payload,
        array $dataShiftAdjusted
    ): array {
        $formulaRow = Formula::where('id_parameter', $header->id_parameter)->where('is_active', true)->first();
        if (!$formulaRow) {
            throw new RuntimeException('Formula analis tidak ditemukan untuk parameter id ' . $header->id_parameter);
        }

        $dataParsing = self::bangunDataParsingFormula($header, $payload, $dataShiftAdjusted);

        $dataKalkulasi = AnalystFormula::where('function', $formulaRow->function)
            ->where('data', $dataParsing)
            ->where('id_parameter', $header->id_parameter)
            ->process();

        if (!is_array($dataKalkulasi)) {
            throw new RuntimeException('Rekalkulasi SO2 gagal: ' . (string) $dataKalkulasi);
        }

        if (isset($dataKalkulasi['status']) && $dataKalkulasi['status'] === 'error') {
            throw new RuntimeException(
                'Rekalkulasi SO2 error: ' . ($dataKalkulasi['message'] ?? 'unknown')
            );
        }

        return $dataKalkulasi;
    }

    /**
     * Data mentah untuk HelpersFormula SO2 udara (lihat LingkunganHidupSO2 / Udara_SO2_*).
     *
     * Dari ws_udara: flow → average_flow, durasi, tekanan_udara → tekanan, suhu.
     * ks / kb: hanya dari data_shift yang sudah di-adjust (bukan k_sample/k_blanko lama).
     *
     * @param list<array{sample: float|null, blanko: float|null}> $dataShiftAdjusted
     */
    private static function bangunDataParsingFormula(
        LingkunganHeader $header,
        array $payload,
        array $dataShiftAdjusted
    ): object {
        /** @var WsValueUdara $wsUdara */
        $wsUdara = $payload['ws_udara'];

        $ks = [];
        $kb = [];
        foreach ($dataShiftAdjusted as $row) {
            $ks[] = self::toFloat($row['sample']);
            $kb[] = self::toFloat($row['blanko'] ?? 0) ?? 0.0;
        }

        if ($ks === []) {
            throw new RuntimeException('SO2 rekalkulasi: ks adjust kosong — data_shift wajib ada.');
        }

        $shiftCount = count($ks);
        $tekanan = $wsUdara->tekanan_udara;
        $suhu = $wsUdara->suhu;

        return (object) [
            'ks' => $shiftCount === 1 ? $ks[0] : $ks,
            'kb' => $shiftCount === 1 ? $kb[0] : $kb,
            'average_flow' => $wsUdara->flow,
            'durasi' => $wsUdara->durasi,
            'tekanan' => $tekanan,
            'suhu' => $suhu,
            'tekanan_array' => array_fill(0, $shiftCount, $tekanan),
            'suhu_array' => array_fill(0, $shiftCount, $suhu),
            'tanggal_terima' => $header->tanggal_terima,
        ];
    }

    /**
     * Map rekalkulasi helper → f_koreksi_i (sama map hasil saat input: C→1, C1→2, C2→3, …).
     *
     * @param array<string, mixed> $hasilWorksheet
     * @param array<string, mixed> $dataKalkulasi
     * @return array<string, mixed> nilai yang ditulis ke f_koreksi_*
     */
    private static function mapHasilKalkulasiKeFKoreksi(
        array $hasilWorksheet,
        array $dataKalkulasi,
        WsValueUdara $wsUdara
    ): array {
        $minUdara = (int) config('column_ws.ws_value_udara.min', 1);
        $maxUdara = (int) config('column_ws.ws_value_udara.max', 26);

        $out = [];
        for ($i = $minUdara; $i <= $maxUdara; $i++) {
            $hasilKey = 'hasil' . $i;
            if (!self::kolomHasilTerisi($hasilWorksheet[$hasilKey] ?? null)) {
                continue;
            }

            $offset = $i - $minUdara;
            $keyC = $offset === 0 ? 'C' : 'C' . $offset;
            $nilai = null;

            if (array_key_exists($keyC, $dataKalkulasi)) {
                $nilai = $dataKalkulasi[$keyC];
            } elseif (array_key_exists('hasil' . $i, $dataKalkulasi)) {
                $nilai = $dataKalkulasi['hasil' . $i];
            }

            if ($nilai === null) {
                continue;
            }

            $kolomFk = 'f_koreksi_' . $i;
            $wsUdara->{$kolomFk} = $nilai;
            $out[$kolomFk] = $nilai;
        }

        if ($out !== []) {
            $wsUdara->save();
        }

        return $out;
    }

    private static function kolomHasilTerisi($value): bool
    {
        if ($value === null) {
            return false;
        }

        $str = trim((string) $value);

        return $str !== '' && $str !== '-';
    }

    /**
     * @param list<array{sample: float|null, blanko: float|null}> $dataShift
     * @return list<array{sample: float, blanko: float|null}>
     */
    private static function sesuaikanDataShiftSo2(array $dataShift, int $aturan, int $tier): array
    {
        $result = [];
        foreach ($dataShift as $row) {
            $sample = $row['sample'];
            if ($sample === null) {
                continue;
            }
            $adjusted = self::terapkanRumusSo2(self::toFloat($sample), $aturan, $tier);
            $result[] = [
                'sample' => number_format($adjusted, 4, '.', ''),
                'blanko' => $row['blanko'],
            ];
        }

        return $result;
    }

    /**
     * C1 di bawah MDL: utamakan format ws "<25.91" (sudah ditandai helper/MdlUdara).
     * Fallback numerik hanya jika hasil1 tanpa prefix "<".
     */
    private static function hasilC1DiBawahMdl($hasil1, int $idParameter): bool
    {
        if (self::hasilMemakaiNotasiDiBawahMdl($hasil1)) {
            return true;
        }

        $nilai = self::toFloat($hasil1);
        if ($nilai === null) {
            return false;
        }

        $mdlRow = MdlUdaraService::activeRowForParameter($idParameter);
        $batas = MdlUdaraService::limitForWsIndex($mdlRow, 1);
        if ($batas === null || !is_numeric($batas)) {
            return false;
        }

        return $nilai < (float) $batas;
    }

    private static function hasilMemakaiNotasiDiBawahMdl($hasil): bool
    {
        if ($hasil === null || $hasil === '') {
            return false;
        }

        $teks = trim(html_entity_decode((string) $hasil, ENT_QUOTES, 'UTF-8'));

        return $teks !== '' && $teks[0] === '<';
    }

    /**
     * Pilih aturan penyesuaian SO2 (SO2.xlsx).
     */
    private static function pilihAturanSo2($konsentrasi, $hasil1, int $idParameter): int
    {
        $konsentrasi = round(self::toFloat($konsentrasi) ?? 0.0, 4);
        $c1DiBawahMdl = self::hasilC1DiBawahMdl($hasil1, $idParameter);

        // Aturan 1: C1 < MDL, konsentrasi ≠ 0, konsentrasi 0,0001–0,3900
        if ($c1DiBawahMdl && $konsentrasi >= 0.0001 && $konsentrasi <= 0.3900) {
            return 1;
        }

        // Aturan 2: C1 < MDL, konsentrasi ≠ 0, konsentrasi 0,3901–0,7799
        if ($c1DiBawahMdl && $konsentrasi >= 0.3901 && $konsentrasi <= 0.7799) {
            return 2;
        }

        // Aturan 3: konsentrasi > 0,7800–1,2000
        if ($konsentrasi > 0.7800 && $konsentrasi <= 1.2000) {
            return 3;
        }

        // Aturan 4: konsentrasi > 1,2000
        if ($konsentrasi > 1.2000) {
            return 4;
        }

        // Aturan 5: konsentrasi sampel 0,0000 (RandBetween + 0,7800 di terapkanRumusSo2)
        if (abs($konsentrasi) < 1e-9) {
            return 5;
        }


        throw new RuntimeException(
            'SO2 koreksi: konsentrasi/C1 tidak memenuhi salah satu kondisi (aturan 1–5 SO2.xlsx).'
        );
    }

    /** Rumus adjust SO2 per SO2.xlsx (kolom D–I / tier H+n). */
    private static function terapkanRumusSo2(float $input, int $aturan, int $tier): float
    {
        $tier = min(6, max(1, $tier));

        if ($aturan === 1) {
            $tambahan = [1 => 0.7800, 2 => 1.0764, 3 => 1.092, 4 => 1.1076, 5 => 1.1232, 6 => 1.1466];

            return $input + $tambahan[$tier];
        }

        if ($aturan === 2) {
            $tambahan = [1 => 0.4134, 2 => 0.5382, 3 => 0.546, 4 => 0.5538, 5 => 0.5616, 6 => 0.5733];

            return $input + $tambahan[$tier];
        }

        if ($aturan === 3) {
            $persen = [1 => 0.45, 2 => 0.48, 3 => 0.50, 4 => 0.52, 5 => 0.54, 6 => 0.56];

            return $input + ($input * $persen[$tier]);
        }

        if ($aturan === 4) {
            $persen = [1 => 0.35, 2 => 0.38, 3 => 0.40, 4 => 0.42, 5 => 0.44, 6 => 0.47];

            return $input + ($input * $persen[$tier]);
        }

        if ($aturan === 5) {
            $rentang = [
                1 => [0.0001, 0.0010],
                2 => [0.0011, 0.0100],
                3 => [0.0101, 0.1000],
                4 => [0.1001, 0.1010],
                5 => [0.1011, 0.1100],
                6 => [0.1101, 0.1200],
            ];
            [$min, $max] = $rentang[$tier];
            $acak = round($min + (mt_rand() / mt_getrandmax()) * ($max - $min), 4);
            return round(($input + 0.7800) + $acak, 4);
        }

        throw new RuntimeException('SO2 koreksi: aturan adjust tidak dikenal: ' . $aturan);
    }

    private static function labelTierScan(int $tier): string
    {
        $labels = [
            1 => 'H+1 Sampling',
            2 => 'H+2 Sampling',
            3 => 'H+3 Sampling',
            4 => 'H+4 Sampling',
            5 => 'H+5 Sampling',
        ];

        return $labels[$tier] ?? 'Lebih dari H+5 Sampling';
    }

    /**
     * @return list<array{sample: float|null, blanko: float|null}>
     */
    /**
     * @return list<array{sample: mixed, blanko: mixed}>
     */
    private static function parseDataShift(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $rows = [];
        foreach ($decoded as $row) {
            if (is_array($row)) {
                $rows[] = [
                    'sample' => $row['sample'] ?? null,
                    'blanko' => $row['blanko'] ?? null,
                ];
            } elseif (is_object($row)) {
                $rows[] = [
                    'sample' => $row->sample ?? null,
                    'blanko' => $row->blanko ?? null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Konsentrasi sampel dari data_shift: nilai asli (1 shift) atau rata-rata berformat 4 desimal (multi shift).
     *
     * @return mixed null|string|int|float
     */
    private static function ambilKonsentrasiDariDataShift(array $dataShift)
    {
        $samples = [];
        foreach ($dataShift as $row) {
            if ($row['sample'] === null || $row['sample'] === '') {
                continue;
            }
            $samples[] = $row['sample'];
        }

        if ($samples === []) {
            return null;
        }

        if (count($samples) === 1) {
            return $samples[0];
        }

        $sum = 0.0;
        foreach ($samples as $sample) {
            $sum += (float) $sample;
        }

        return number_format($sum / count($samples), 4, '.', '');
    }

    /**
     * @param mixed $value
     */
    private static function toFloat($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        $normalized = preg_replace('/^</', '', (string) $value);
        $normalized = str_replace([' ', ','], ['', '.'], $normalized);

        return is_numeric($normalized) ? (float) $normalized : null;
    }
}