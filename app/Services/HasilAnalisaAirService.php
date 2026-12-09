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

class HasilAnalisaAirService
{
    private const AIR_HEADER_CLASSES = [
        Colorimetri::class,
        Titrimetri::class,
        Gravimetri::class,
    ];

    /**
     * Simpan / update snapshot ke tabel hasil_analisa_air saja (read-only dari ws/header yang sudah disimpan).
     * Tidak mengubah colorimetri, titrimetri, gravimetri, ws_value_air, atau flow input lama.
     *
     * @param mixed|null $inputPayload Request/array/object — seluruh payload input analis dari API (bukan dari header DB).
     * @param int|null $isTotal Jika null, diambil dari kolom is_total pada header (colorimetri/titrimetri/gravimetri).
     */
    public static function syncFromWsValueAir(WsValueAir $ws, $inputPayload = null, ?int $isTotal = null): void
    {
        try {
            $child = $ws->getLinkedChildRecord();
            if (!$child || !self::isAirAnalystHeader($child)) {
                return;
            }

            if (!self::isAirSample($child)) {
                return;
            }

            $isTotalValue = $isTotal !== null
                ? (int) $isTotal
                : (int) (!empty($child->is_total));

            $parameterName = trim((string) ($child->parameter ?? $ws->parameter ?? ''));
            if ($parameterName === '') {
                return;
            }

            $idParameter = Parameter::where('nama_lab', $parameterName)
                ->where('id_kategori', 1)
                ->where('is_active', true)
                ->value('id');

            $kodeRow = DataKodeAnalisa::where('no_sampel', $child->no_sampel)
                ->where('nama_parameter', $parameterName)
                ->orderByDesc('id')
                ->first();

            $percobaanKe = self::resolvePercobaanKe(
                $child,
                $child->no_sampel,
                $parameterName,
                $isTotalValue,
                $inputPayload
            );

            $inputAnalis = self::normalizeInputPayload($inputPayload);
            $hasilAnalisa = self::resolveHasilAnalisa($ws);

            $actor = $child->created_by ?? $ws->created_by ?? null;
            $now = Carbon::now()->format('Y-m-d H:i:s');

            $values = [
                'id_data_kode_analisa' => $kodeRow->id ?? null,
                'kode_analisa' => $kodeRow ? ($kodeRow->kode_analisa . $kodeRow->no_urut) : null,
                'id_parameter' => $idParameter,
                'id_stp' => $child->template_stp ?? null,
                'jenis_pengujian' => $child->jenis_pengujian ?? null,
                'percobaan_ke' => $percobaanKe,
                'input_analis' => $inputAnalis,
                'hasil_analisa' => $hasilAnalisa,
                'is_active' => true,
                'created_by' => $actor,
                'created_at' => $now,
                'updated_by' => $actor,
                'updated_at' => $now,
            ];

            self::upsertHasilAnalisaAir(
                $child->no_sampel,
                $parameterName,
                $isTotalValue,
                $percobaanKe,
                $values
            );
        } catch (\Throwable $e) {
            Log::warning('Gagal sinkron hasil_analisa_air', [
                'ws_value_air_id' => $ws->id ?? null,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private static function isAirAnalystHeader(Model $child): bool
    {
        return in_array(get_class($child), self::AIR_HEADER_CLASSES, true);
    }

    private static function isAirSample(Model $child): bool
    {
        if (empty($child->template_stp)) {
            return false;
        }

        $stp = TemplateStp::with('sample')->find($child->template_stp);

        return $stp
            && $stp->sample
            && $stp->sample->nama_kategori === 'Air';
    }

    /**
     * percobaan_ke hanya untuk retest/duplo/spike: urutan dari riwayat baris hasil_analisa_air.
     * jenis_pengujian "sample" → percobaan_ke null (tanpa baca/mengubah kolom lain di worksheet).
     *
     * @param mixed|null $inputPayload
     */
    private static function resolvePercobaanKe(
        Model $child,
        string $noSampel,
        string $parameterName,
        int $isTotalValue,
        $inputPayload = null
    ): ?int {
        $jenis = strtolower(trim((string) ($child->jenis_pengujian ?? '')));

        if ($jenis === '' && $inputPayload instanceof \Illuminate\Http\Request) {
            $jenis = strtolower(trim((string) $inputPayload->input('jenis_pengujian', '')));
        } elseif ($jenis === '' && is_array($inputPayload)) {
            $jenis = strtolower(trim((string) ($inputPayload['jenis_pengujian'] ?? '')));
        }

        if ($jenis === 'sample' || $jenis === '') {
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

    private static function upsertHasilAnalisaAir(
        string $noSampel,
        string $parameterName,
        int $isTotalValue,
        ?int $percobaanKe,
        array $values
    ): void {
        if ($percobaanKe === null) {
            self::deactivateActiveSampleRows($noSampel, $parameterName, $isTotalValue, $values);

            HasilAnalisaAir::create(array_merge([
                'no_sampel' => $noSampel,
                'nama_parameter' => $parameterName,
                'is_total' => $isTotalValue,
            ], $values));

            return;
        }

        // Retest / duplo / spike: nonaktifkan retest aktif sebelumnya; baris sample (percobaan_ke null) tetap aktif.
        self::deactivateActiveHasilAnalisa($noSampel, $parameterName, $isTotalValue, $values, true);

        HasilAnalisaAir::create(array_merge([
            'no_sampel' => $noSampel,
            'nama_parameter' => $parameterName,
            'is_total' => $isTotalValue,
        ], $values));
    }

    private static function deactivateActiveSampleRows(
        string $noSampel,
        string $parameterName,
        int $isTotalValue,
        array $values
    ): void {
        HasilAnalisaAir::query()
            ->where('no_sampel', $noSampel)
            ->where('nama_parameter', $parameterName)
            ->where('is_total', $isTotalValue)
            ->where('is_active', true)
            ->whereNull('percobaan_ke')
            ->update([
                'is_active' => false,
                'updated_by' => $values['updated_by'] ?? null,
                'updated_at' => $values['updated_at'] ?? null,
            ]);
    }

    /**
     * @param bool $preserveSample Jika true, baris sample (percobaan_ke null) tidak di-nonaktifkan.
     */
    private static function deactivateActiveHasilAnalisa(
        string $noSampel,
        string $parameterName,
        int $isTotalValue,
        array $values,
        bool $preserveSample = false
    ): void {
        $query = HasilAnalisaAir::query()
            ->where('no_sampel', $noSampel)
            ->where('nama_parameter', $parameterName)
            ->where('is_total', $isTotalValue)
            ->where('is_active', true);

        if ($preserveSample) {
            $query->whereNotNull('percobaan_ke');
        }

        $query->update([
                'is_active' => false,
                'updated_by' => $values['updated_by'] ?? null,
                'updated_at' => $values['updated_at'] ?? null,
            ]);
    }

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

        $excludeFromInputAnalis = [
            'is_total',
            'is_follow',
            'jenis_pengujian',
            'parameter',
            'no_sample',
            'no_sampel',
            'id_stp',
            'tgl',
        ];

        foreach ($excludeFromInputAnalis as $key) {
            unset($input[$key]);
        }

        return $input;
    }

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