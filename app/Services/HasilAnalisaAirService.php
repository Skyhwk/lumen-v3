<?php

namespace App\Services;

use App\Models\Colorimetri;
use App\Models\DataKodeAnalisa;
use App\Models\Gravimetri;
use App\Models\HasilAnalisaAir;
use App\Models\Parameter;
use App\Models\TemplateStp;
use App\Models\Titrimetri;
use App\Models\WsValueAir;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Snapshot input & hasil analis Air ke tabel `hasil_analisa_air`.
 *
 * Dipanggil setelah `ws_value_air` + header (colorimetri / titrimetri / gravimetri) tersimpan.
 * Hanya menulis ke `hasil_analisa_air`; tidak mengubah worksheet.
 *
 * ## Alur (baca dari atas ke bawah di kode)
 *
 * syncFromWsValueAir()
 *   → buildSnapshot()        … validasi + kumpulkan field
 *   → persistForJenisPengujian() … insert + aturan is_active
 *
 * ## Ringkasan aturan
 *
 * - **sample** → percobaan_ke = null; create baru; sample aktif lama di-nonaktifkan.
 * - **retest** → percobaan_ke naik; create baru; retest aktif lama di-nonaktifkan; sample tetap aktif.
 * - **input_analis** → payload API minus key di INPUT_ANALIS_EXCLUDE_KEYS.
 */
class HasilAnalisaAirService
{
    private const AIR_HEADER_CLASSES = [
        Colorimetri::class,
        Titrimetri::class,
        Gravimetri::class,
    ];

    /** Key request yang tidak disimpan ke kolom JSON `input_analis`. */
    private const INPUT_ANALIS_EXCLUDE_KEYS = [
        'is_total',
        'source_table',
        'source_id',
        'is_follow',
        'jenis_pengujian',
        'jenis_pengujian_ui',
        'parameter',
        'no_sample',
        'no_sampel',
        'id_stp',
        'tgl',
        'id_data_kode_analisa',
        'kode_analisa',
        'no_urut',
        'kode_lengkap',
        'category',
        'template_key',
    ];

    private const JENIS_SAMPLE = 'sample';

    /**
     * Entry point: sinkronkan satu baris ws_value_air ke hasil_analisa_air.
     *
     * @param mixed|null $inputPayload Request API input analis (untuk kolom input_analis)
     * @param int|null   $isTotal      Override is_total; null = dari kolom header worksheet
     */
    /**
     * Input Hasil Analisa (menu baru): hanya tulis ke hasil_analisa_air, tanpa header / ws_value_air.
     *
     * @return array{message: string, percobaan_ke: int|null}
     */
    /**
     * Nilai kolom hasil_analisa_air.kode_analisa = gabungan kode_analisa + no_urut (tanpa pemisah).
     */
    public static function kodeAnalisaStorageKey(DataKodeAnalisa $row): string
    {
        return trim((string) $row->kode_analisa) . trim((string) $row->no_urut);
    }

    /** Cocokkan baris hasil dengan baris grid data_kode_analisa (termasuk data legacy). */
    public static function hasilMatchesKodeRow(HasilAnalisaAir $hasil, DataKodeAnalisa $kodeRow): bool
    {
        if ($hasil->no_sampel !== $kodeRow->no_sampel) {
            return false;
        }
        if ($hasil->nama_parameter !== $kodeRow->nama_parameter) {
            return false;
        }

        $expected = self::kodeAnalisaStorageKey($kodeRow);
        $stored = trim((string) $hasil->kode_analisa);

        if ($stored === '' || $stored === $expected) {
            return true;
        }

        if ($stored === trim((string) $kodeRow->kode_analisa)) {
            return true;
        }

        $lengkap = trim((string) ($kodeRow->kode_lengkap ?? ''));
        if ($lengkap !== '') {
            $compactLengkap = preg_replace('/[\s\-]+/', '', $lengkap);

            return $stored === $compactLengkap;
        }

        return false;
    }

    public static function persistFromInputHasilAnalisa(\Illuminate\Http\Request $request, ?string $actor): array
    {
        $kodeRow = self::resolveDataKodeAnalisaFromRequest($request);
        $kodeKey = self::kodeAnalisaStorageKey($kodeRow);

        $jenisPengujian = strtolower(trim((string) $request->input('jenis_pengujian', 'sample')));
        if ($jenisPengujian === '') {
            $jenisPengujian = self::JENIS_SAMPLE;
        }

        $noSampel = trim((string) (
            $request->input('no_sampel')
            ?: $request->input('no_sample')
            ?: $kodeRow->no_sampel
        ));
        if ($noSampel === '') {
            throw new \InvalidArgumentException('Nomor sampel wajib diisi');
        }

        $parameterName = trim((string) ($request->input('parameter') ?: $kodeRow->nama_parameter));
        if ($parameterName === '') {
            throw new \InvalidArgumentException('Parameter wajib diisi');
        }

        $idParameter = $kodeRow->id_parameter;
        if (empty($idParameter)) {
            $idParameter = Parameter::query()
                ->where('nama_lab', $parameterName)
                ->where('is_active', true)
                ->value('id');
        }

        $isSampleBranch = $jenisPengujian === self::JENIS_SAMPLE;
        $percobaanKe = self::resolvePercobaanKeForKode($jenisPengujian, $kodeKey);

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $hasil = $request->input('hp');
        if ($hasil === null || $hasil === '') {
            $hasil = $request->input('hasil');
        }

        $row = [
            'kode_analisa' => $kodeKey,
            'no_sampel' => $noSampel,
            'nama_parameter' => $parameterName,
            'id_parameter' => $idParameter,
            'id_stp' => $request->input('id_stp'),
            'jenis_pengujian' => $jenisPengujian,
            'percobaan_ke' => $isSampleBranch ? null : $percobaanKe,
            'input_analis' => self::normalizeInputPayload($request),
            'hasil_analisa' => $hasil !== null && $hasil !== '' ? (string) $hasil : null,
            'is_active' => true,
            'created_by' => $actor,
            'created_at' => $now,
            'updated_by' => $actor,
            'updated_at' => $now,
        ];

        $audit = ['updated_by' => $actor, 'updated_at' => $now];
        if ($isSampleBranch) {
            self::deactivateActiveSampleRowsForKode($kodeKey, $audit);
        } else {
            self::deactivateActiveRetestRowsForKode($kodeKey, $audit);
        }

        HasilAnalisaAir::create($row);

        return [
            'message' => 'Hasil analisa berhasil disimpan',
            'percobaan_ke' => $isSampleBranch ? null : $percobaanKe,
        ];
    }

    private static function resolveDataKodeAnalisaFromRequest(\Illuminate\Http\Request $request): DataKodeAnalisa
    {
        $kodeAnalisa = trim((string) $request->input('kode_analisa', ''));
        $noUrut = trim((string) $request->input('no_urut', ''));

        if ($kodeAnalisa !== '' && $noUrut !== '') {
            $row = DataKodeAnalisa::query()
                ->where('kode_analisa', $kodeAnalisa)
                ->where('no_urut', $noUrut)
                ->first();
            if ($row) {
                return $row;
            }
        }

        $idKode = (int) $request->input('id_data_kode_analisa');
        if ($idKode > 0) {
            $row = DataKodeAnalisa::query()->find($idKode);
            if ($row) {
                return $row;
            }
        }

        throw new \InvalidArgumentException('Kode analisa tidak ditemukan (kode_analisa dan no_urut wajib valid)');
    }

    private static function resolvePercobaanKeForKode(string $jenisPengujian, string $kodeAnalisaKey): ?int
    {
        if ($jenisPengujian === self::JENIS_SAMPLE) {
            return null;
        }

        $max = HasilAnalisaAir::query()
            ->where('kode_analisa', $kodeAnalisaKey)
            ->whereNotNull('percobaan_ke')
            ->max('percobaan_ke');

        return ((int) $max) + 1;
    }

    private static function deactivateActiveSampleRowsForKode(string $kodeAnalisaKey, array $audit): void
    {
        self::setInactive(
            HasilAnalisaAir::query()
                ->where('kode_analisa', $kodeAnalisaKey)
                ->where('is_active', true)
                ->whereNull('percobaan_ke'),
            $audit
        );

        // Legacy: sample tersimpan dengan percobaan_ke = 1.
        self::setInactive(
            HasilAnalisaAir::query()
                ->where('kode_analisa', $kodeAnalisaKey)
                ->where('is_active', true)
                ->where('jenis_pengujian', self::JENIS_SAMPLE)
                ->where('percobaan_ke', 1),
            $audit
        );
    }

    private static function deactivateActiveRetestRowsForKode(string $kodeAnalisaKey, array $audit): void
    {
        self::setInactive(
            HasilAnalisaAir::query()
                ->where('kode_analisa', $kodeAnalisaKey)
                ->where('is_active', true)
                ->whereNotNull('percobaan_ke')
                ->where('jenis_pengujian', '!=', self::JENIS_SAMPLE),
            $audit
        );
    }

    public static function syncFromWsValueAir(WsValueAir $ws, $inputPayload = null, ?int $isTotal = null): void
    {
        try {
            $snapshot = self::buildSnapshot($ws, $inputPayload, $isTotal);
            if ($snapshot === null) {
                return;
            }

            self::persistForJenisPengujian($snapshot);
        } catch (\Throwable $e) {
            Log::error('Gagal sinkron hasil_analisa_air', [
                'ws_value_air_id' => $ws->id ?? null,
                'exception_type' => get_class($e),
                'code' => $e->getCode(),
            ]);
            // The caller owns the transaction for the header, worksheet and result.
            throw new \RuntimeException('Sinkronisasi hasil analisa Air gagal.', 0, $e);
        }
    }

    /**
     * Kumpulkan semua data yang dibutuhkan sebelum insert.
     * Mengembalikan null jika sync tidak berlaku (bukan Air / header tidak didukung).
     *
     * @return array<string, mixed>|null
     */
    private static function buildSnapshot(WsValueAir $ws, $inputPayload, ?int $isTotal): ?array
    {
        $child = $ws->getLinkedChildRecord();
        if (!$child) {
            throw new \RuntimeException('Header worksheet tidak ditemukan.');
        }
        if (!self::isAirAnalystHeader($child) || !self::isAirSample($child)) {
            return null;
        }

        $parameterName = trim((string) ($child->parameter ?? $ws->parameter ?? ''));
        if ($parameterName === '') {
            throw new \RuntimeException('Parameter worksheet Air kosong.');
        }

        $isTotalValue = $isTotal !== null
            ? (int) $isTotal
            : (int) (!empty($child->is_total));

        $kodeRow = DataKodeAnalisa::where('no_sampel', $child->no_sampel)
            ->where('nama_parameter', $parameterName)
            ->orderByDesc('id')
            ->first();

        $idParameter = Parameter::where('nama_lab', $parameterName)
            ->where('id_kategori', 1)
            ->where('is_active', true)
            ->value('id');

        $jenisPengujian = self::resolveJenisPengujian($child, $inputPayload);
        $percobaanKe = self::resolvePercobaanKe(
            $jenisPengujian,
            $child->no_sampel,
            $parameterName,
            $isTotalValue
        );

        $actor = $child->created_by ?? $ws->created_by ?? null;
        $now = Carbon::now()->format('Y-m-d H:i:s');

        return [
            'no_sampel' => $child->no_sampel,
            'nama_parameter' => $parameterName,
            'is_total' => $isTotalValue,
            'percobaan_ke' => $percobaanKe,
            'row' => [
                'source_table' => $child->getTable(),
                'source_id' => $child->getKey(),
                'no_sampel' => $child->no_sampel,
                'nama_parameter' => $parameterName,
                'is_total' => $isTotalValue,
                'kode_analisa' => $kodeRow ? self::kodeAnalisaStorageKey($kodeRow) : null,
                'id_parameter' => $idParameter,
                'id_stp' => $child->template_stp ?? null,
                'jenis_pengujian' => $child->jenis_pengujian ?? null,
                'percobaan_ke' => $percobaanKe,
                'input_analis' => self::normalizeInputPayload($inputPayload),
                'hasil_analisa' => self::resolveHasilAnalisa($ws),
                'is_active' => true,
                'created_by' => $actor,
                'created_at' => $now,
                'updated_by' => $actor,
                'updated_at' => $now,
            ],
        ];
    }

    /**
     * Simpan snapshot ke DB — cabang sample vs retest/duplo/spike.
     *
     * Sample (percobaan_ke null):
     * - Matikan baris sample aktif sebelumnya (bukan retest).
     * - Selalu insert baris sample baru.
     *
     * Retest / duplo / spike:
     * - Matikan baris retest aktif sebelumnya; baris sample (percobaan_ke null) tetap aktif.
     * - Insert baris retest baru dengan percobaan_ke berurut.
     */
    private static function persistForJenisPengujian(array $snapshot): void
    {
        $noSampel = $snapshot['no_sampel'];
        $parameterName = $snapshot['nama_parameter'];
        $isTotal = $snapshot['is_total'];
        $percobaanKe = $snapshot['percobaan_ke'];
        $values = $snapshot['row'];

        if ($percobaanKe === null) {
            self::deactivateActiveSampleRows($noSampel, $parameterName, $isTotal, $values);
            HasilAnalisaAir::create($values);

            return;
        }

        self::deactivateActiveRetestRows($noSampel, $parameterName, $isTotal, $values);
        HasilAnalisaAir::create($values);
    }

    // -------------------------------------------------------------------------
    // Validasi konteks (hanya worksheet Air: colorimetri / titrimetri / gravimetri)
    // -------------------------------------------------------------------------

    private static function isAirAnalystHeader(Model $child): bool
    {
        return in_array(get_class($child), self::AIR_HEADER_CLASSES, true);
    }

    private static function isAirSample(Model $child): bool
    {
        if (empty($child->template_stp)) {
            throw new \RuntimeException('Header worksheet tidak memiliki STP.');
        }

        $stp = TemplateStp::with('sample')->find($child->template_stp);

        if (!$stp || !$stp->sample) {
            throw new \RuntimeException('Kategori STP tidak ditemukan.');
        }
        return $stp->sample->nama_kategori === 'Air';
    }

    // -------------------------------------------------------------------------
    // Jenis pengujian & percobaan_ke
    // -------------------------------------------------------------------------

    /**
     * Ambil jenis_pengujian dari header; fallback ke payload request jika header kosong.
     */
    private static function resolveJenisPengujian(Model $child, $inputPayload): string
    {
        $jenis = strtolower(trim((string) ($child->jenis_pengujian ?? '')));

        if ($jenis !== '') {
            return $jenis;
        }

        if ($inputPayload instanceof \Illuminate\Http\Request) {
            return strtolower(trim((string) $inputPayload->input('jenis_pengujian', '')));
        }

        if (is_array($inputPayload)) {
            return strtolower(trim((string) ($inputPayload['jenis_pengujian'] ?? '')));
        }

        return '';
    }

    /**
     * @return int|null null = sample (atau jenis tidak dikenali); int = urutan retest/duplo/spike
     */
    private static function resolvePercobaanKe(
        string $jenisPengujian,
        string $noSampel,
        string $parameterName,
        int $isTotalValue
    ): ?int {
        if ($jenisPengujian === self::JENIS_SAMPLE || $jenisPengujian === '') {
            return null;
        }

        $maxPercobaan = HasilAnalisaAir::query()
            ->where('no_sampel', $noSampel)
            ->where('nama_parameter', $parameterName)
            ->where('is_total', $isTotalValue)
            ->whereNotNull('percobaan_ke')
            ->max('percobaan_ke');

        return ((int) $maxPercobaan) + 1;
    }

    // -------------------------------------------------------------------------
    // Nonaktifkan baris aktif (hanya kolom is_active di hasil_analisa_air)
    // -------------------------------------------------------------------------

    /** Sample aktif sebelumnya (percobaan_ke null) — sebelum insert sample baru. */
    private static function deactivateActiveSampleRows(
        string $noSampel,
        string $parameterName,
        int $isTotalValue,
        array $audit
    ): void {
        self::setInactive(
            HasilAnalisaAir::query()
                ->where('no_sampel', $noSampel)
                ->where('nama_parameter', $parameterName)
                ->where('is_total', $isTotalValue)
                ->where('is_active', true)
                ->whereNull('percobaan_ke'),
            $audit
        );
    }

    /** Retest aktif sebelumnya — baris sample (percobaan_ke null) tidak ikut dimatikan. */
    private static function deactivateActiveRetestRows(
        string $noSampel,
        string $parameterName,
        int $isTotalValue,
        array $audit
    ): void {
        self::setInactive(
            HasilAnalisaAir::query()
                ->where('no_sampel', $noSampel)
                ->where('nama_parameter', $parameterName)
                ->where('is_total', $isTotalValue)
                ->where('is_active', true)
                ->whereNotNull('percobaan_ke'),
            $audit
        );
    }

    private static function setInactive($query, array $audit): void
    {
        $query->update([
            'is_active' => false,
            'updated_by' => $audit['updated_by'] ?? null,
            'updated_at' => $audit['updated_at'] ?? null,
        ]);
    }

    // -------------------------------------------------------------------------
    // Isi kolom input_analis & hasil_analisa
    // -------------------------------------------------------------------------

    /**
     * @param mixed|null $payload
     */
    private static function normalizeInputPayload($payload): array
    {
        if ($payload === null) {
            return [];
        }

        if ($payload instanceof \Illuminate\Http\Request) {
            $input = $payload->all();
        } elseif (is_array($payload)) {
            $input = $payload;
        } elseif (is_object($payload)) {
            $input = json_decode(json_encode($payload), true);
            $input = is_array($input) ? $input : [];
        } else {
            $input = [];
        }

        foreach (self::INPUT_ANALIS_EXCLUDE_KEYS as $key) {
            unset($input[$key]);
        }

        return $input;
    }

    /**
     * Prioritas: kolom `hasil` di ws; jika kosong, gabungkan kolom kalkulasi lain sebagai JSON.
     */
    private static function resolveHasilAnalisa(WsValueAir $ws): ?string
    {
        $attrs = $ws->getAttributes();
        $skip = [
            'id',
            'no_sampel',
            'id_colorimetri',
            'id_titrimetri',
            'id_gravimetri',
            'id_subkontrak',
            'parameter',
            'is_active',
            'is_approved',
            'approved_at',
            'approved_by',
            'created_by',
        ];

        if (array_key_exists('hasil', $attrs) && $attrs['hasil'] !== null && $attrs['hasil'] !== '') {
            $hasil = $attrs['hasil'];
            if (is_array($hasil) || is_object($hasil)) {
                return json_encode($hasil);
            }

            return (string) $hasil;
        }

        $calc = [];
        foreach ($attrs as $key => $value) {
            if (in_array($key, $skip, true) || $value === null || $value === '') {
                continue;
            }
            $calc[$key] = $value;
        }

        if ($calc === []) {
            return null;
        }

        return json_encode($calc);
    }
}
