<?php

namespace App\Services;

use App\Models\HasilAnalisaUdara;
use App\Models\WsValueLingkungan;
use App\Models\WsValueMicrobio;
use App\Models\WsValueUdara;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Menyalin hasil yang sudah ditulis InputParameterController.
 * Transaksi dan seluruh keputusan pengujian tetap milik pemanggil.
 */
class InputAnalystUdaraWriter
{
    private const CALCULATION_FIELDS = [
        'tipe_data', 'use_absorbansi', 'data_shift', 'volume_shift', 'luas',
        'suhu', 'tekanan', 'tekanan_u', 'tekanan_udara', 'flow', 'durasi',
        'suhu_array', 'tekanan_array', 'flow_array', 'durasi_array', 'average_flow',
        'Ta', 'Vu', 'Vs', 'Vstd', 'V', 'Qs', 'nilQs', 'array_qs', 'data_total',
        'k_sample', 'k_blanko', 'kelembaban', 'flow_rate', 'volume',
    ];

    private const REFERENCES = [
        'lingkungan_header' => 'LEGACY-LINGKUNGAN-',
        'debu_personal_header' => 'LEGACY-DEBU-PERSONAL-',
        'dustfall_header' => 'LEGACY-DUSTFALL-',
        'microbio_header' => 'LEGACY-MICROBIO-',
        'swabtest_header' => 'LEGACY-SWAB-',
    ];

    // Hanya field form. Identitas, jenis pengujian dan catatan punya kolom sendiri.
    private const FORM_FIELDS = [
        'spektro_uv_vis' => ['ks', 'kb', 'fp', 'konsentrasi_blanko', 'konsentrasi_klorin', 'volume_sample'],
        'icp' => ['ks', 'kb', 'st', 'vl'],
        'gravimetri' => ['w1', 'w2', 'b1', 'b2'],
        'debu_personal' => ['w1', 'w2', 'b1', 'b2'],
        'dust_fall' => ['bk1', 'bk2', 'bki1', 'bki2', 'vl', 'w1', 'w2', 'b1', 'b2', 'a', 't'],
        'mikrobiologi' => [
            'jumlah_coloni', 'koloni_blanko', 'jumlah_mikroba', 'jumlah_pengencer',
            'volume', 'fp', 'hp', 'cfu', 'debit', 'waktu',
        ],
        'swab_test' => ['volume', 'fp', 'jumlah_pengencer', 'jumlah_mikroba'],
        'other' => ['hp', 'fp'],
    ];

    private function enabled(string $method): bool
    {
        $mode = config('input_analyst_udara.mode', 'legacy');
        if ($mode === 'legacy') {
            return false;
        }

        $methods = config('input_analyst_udara.methods', []);
        $supported = config('input_analyst_udara.supported_methods', []);
        if (!is_array($methods)) {
            $methods = [];
        }
        $methods = array_values(array_filter($methods, static fn ($m) => $m !== '' && $m !== null));
        if ($mode !== 'dual') {
            throw new RuntimeException(
                'INPUT_ANALYST_UDARA_WRITE_MODE harus "dual" atau "legacy"; nilai saat ini: ' . (string) $mode
            );
        }
        if (!$methods) {
            throw new RuntimeException(
                'Mode dual aktif tetapi INPUT_ANALYST_UDARA_METHODS kosong. Contoh: spektro_uv_vis,icp,gravimetri'
            );
        }
        $unknown = array_values(array_diff($methods, array_keys($supported)));
        if ($unknown !== []) {
            throw new RuntimeException(
                'INPUT_ANALYST_UDARA_METHODS berisi metode tidak dikenal: ' . implode(', ', $unknown)
            );
        }
        if (!isset($supported[$method])) {
            return false;
        }

        return in_array($method, $methods, true);
    }

    public function copy(
        string $method,
        Request $request,
        Model $order,
        Model $header,
        Model $ws,
        ?WsValueLingkungan $lingkungan = null,
        array $dataPerhitungan = []
    ): void {
        try {
            if (!$this->enabled($method)) {
                return;
            }

            $this->checkTransaction($header, $ws);
            $type = $header->getTable();
            if ($ws instanceof WsValueLingkungan) {
                $lingkungan = $ws;
            }
            if ($lingkungan) {
                $this->checkTransaction($header, $lingkungan);
            }

            if (!isset(self::REFERENCES[$type])) {
                throw new RuntimeException('Tipe header legacy tidak dikenali: ' . $type);
            }

            $this->insert($order, $header, $ws, $this->labelFields($request) + [
                'id_parameter' => $header->id_parameter,
                'id_stp' => $header->template_stp,
                'jenis_analisa' => config('input_analyst_udara.supported_methods.' . $method),
                'jenis_pengujian' => $request->input('jenis_pengujian'),
                'is_personal' => $method === 'debu_personal',
                'referensi_analisa' => self::REFERENCES[$type] . $header->getKey(),
                'input_analis' => $this->inputs($request, $method),
                'data_perhitungan' => $this->calculations($header, $ws, $lingkungan, $dataPerhitungan),
                'hasil_analisa' => $this->results($ws, $header),
                'legacy_ws_value_lingkungan_id' => $lingkungan ? $lingkungan->getKey() : null,
            ]);
        } catch (Throwable $e) {
            // Controller lama menangkap Exception dan meneruskan pesannya ke pengguna.
            throw new RuntimeException(
                'Gagal menyimpan salinan hasil Input Analyst Udara: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    private function labelFields(Request $request): array
    {
        $label = $request->attributes->get(InputHasilAnalisaUdaraService::LABEL_ATTRIBUTE);
        return $label ? ['id_data_kode_analisa' => $label->id, 'kode_analisa' => $label->kode_analisa] : [];
    }

    private function checkTransaction(Model $header, Model $ws): void
    {
        $connection = $header->getConnection();
        $connectionName = $header->getConnectionName();
        if (!$connection->transactionLevel()
            || $connectionName !== $ws->getConnectionName()
            || $connectionName !== (new HasilAnalisaUdara)->getConnectionName()
            || !$header->getKey() || !$ws->getKey()) {
            throw new RuntimeException('Transaksi atau identitas WS tidak tersedia.');
        }
    }

    private function inputs(Request $request, string $method): array
    {
        $fields = self::FORM_FIELDS[$method] ?? [];

        return $request->only(array_merge($fields, ['is_follow']));
    }

    private function calculations(Model $header, Model $ws, ?WsValueLingkungan $lingkungan, array $values): ?array
    {
        // Prioritaskan nilai yang dipakai helper sebelum pembulatan di tabel lama.
        $headerValues = $header->getAttributes();
        if ($header->getTable() !== 'microbio_header') {
            unset($headerValues['volume']); // Volume Swab berasal dari form Analyst.
        }
        $values += $headerValues + ($lingkungan ? $lingkungan->getAttributes() : []) + $ws->getAttributes();
        $values = array_intersect_key($values, array_flip(self::CALCULATION_FIELDS));
        foreach (['data_shift', 'volume_shift'] as $key) {
            if (isset($values[$key]) && is_string($values[$key])) {
                $values[$key] = json_decode($values[$key], true, 512, JSON_THROW_ON_ERROR);
            }
        }
        return array_filter($values, static fn ($value) => $value !== null) ?: null;
    }

    private function results(Model $ws, Model $header): array
    {
        // Jalur retest lama melewati pemetaan WsValueUdara di helper sample.
        if ($ws instanceof WsValueMicrobio) {
            return ['hasil9' => $ws->hasil];
        }
        if ($ws instanceof WsValueLingkungan) {
            return ['hasil6' => $ws->C];
        }

        $results = array_filter($ws->getAttributes(), static function ($key) {
            return in_array($key, ['satuan', 'nab', 'hasil_asli'], true) || preg_match('/^hasil[0-9]+$/', $key);
        }, ARRAY_FILTER_USE_KEY);

        if (isset($header->data_pershift)) {
            $results['data_pershift'] = is_string($header->data_pershift)
                ? json_decode($header->data_pershift, true, 512, JSON_THROW_ON_ERROR)
                : $header->data_pershift;
        }

        return $results;
    }

    private function insert(Model $order, Model $header, Model $ws, array $data): void
    {
        foreach (['input_analis', 'data_perhitungan', 'hasil_analisa', 'input_koreksi', 'hasil_analisa_koreksi'] as $jsonField) {
            if (array_key_exists($jsonField, $data) && $data[$jsonField] !== null) {
                $data[$jsonField] = $this->normalizeJsonColumn($data[$jsonField]);
            }
        }

        $row = new HasilAnalisaUdara();
        $row->fill($data + [
            'sumber_analisa' => 'ANALIS',
            'id_order_detail' => $order->getKey(),
            'no_sampel' => $header->no_sampel,
            'no_sampel_lama' => $header->no_sampel_lama ?? $ws->no_sampel_lama,
            'tipe_koreksi' => $header->tipe_koreksi,
            'lhps' => $header->lhps ?? false,
            'tanggal_terima' => $header->tanggal_terima ?? $order->tanggal_terima,
            'nama_parameter' => $header->parameter,
            'note' => $header->note,
            'is_active' => $header->is_active ?? true,
            'is_approved' => $header->is_approved ?? $header->is_approve ?? false,
            'approved_atasan_by' => $header->approved_by,
            'approved_atasan_at' => $header->approved_at,
            'created_by' => $header->created_by,
            'created_at' => $header->created_at,
            'legacy_header_type' => $header->getTable(),
            'legacy_header_id' => $header->getKey(),
            'legacy_ws_value_udara_id' => $ws instanceof WsValueUdara ? $ws->getKey() : null,
        ]);
        if (!$row->save()) {
            throw new RuntimeException('Hasil analisa tidak tersimpan.');
        }
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function normalizeJsonColumn($value)
    {
        if ($value === null) {
            return null;
        }
        if (is_scalar($value)) {
            return $value;
        }
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeJsonColumn($item);
            }
            json_encode($normalized, JSON_THROW_ON_ERROR);

            return $normalized;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_object($value) && method_exists($value, 'getAttributes')) {
            return $this->normalizeJsonColumn($value->getAttributes());
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        throw new RuntimeException('Nilai kolom JSON tidak dapat diserialisasi.');
    }

    public function copyOther(Request $request, Model $order, Model $subkontrak, WsValueUdara $ws, $parameterId, array $dataPerhitungan = []): void
    {
        if (!$this->enabled('other')) {
            return;
        }

        try {
            $this->checkTransaction($subkontrak, $ws);
            $input = $this->inputs($request, 'other');
            $correctionInput = $input + ['id_subkontrak' => $subkontrak->getKey()];
            $corrections = [];
            $max = config('column_ws.ws_value_udara.max', 23);
            for ($i = config('column_ws.ws_value_udara.min', 1); $i <= $max; $i++) {
                $key = 'f_koreksi_' . $i;
                if (isset($ws->{$key})) {
                    $corrections[$key] = $ws->{$key};
                }
            }

            if (!$ws->wasRecentlyCreated) {
                $matches = HasilAnalisaUdara::where('sumber_analisa', 'ANALIS')
                    ->where('id_order_detail', $order->getKey())
                    ->where('id_parameter', $parameterId)
                    ->where('legacy_header_type', 'lingkungan_header')
                    ->where('legacy_header_id', $ws->id_lingkungan_header)
                    ->where('legacy_ws_value_udara_id', $ws->getKey())
                    ->lockForUpdate()->limit(2)->get();
                if ($matches->count() !== 1) {
                    throw new RuntimeException('Pasangan WS tidak tunggal.');
                }

                $row = $matches->first();
                $row->fill($this->labelFields($request));
                if (isset($subkontrak->tipe_koreksi)) {
                    $row->tipe_koreksi = $subkontrak->tipe_koreksi;
                }
                $row->input_koreksi = array_replace($row->input_koreksi ?? [], $correctionInput);
                $row->hasil_analisa_koreksi = array_replace($row->hasil_analisa_koreksi ?? [], $corrections);
                $row->updated_by = $subkontrak->created_by;
                $row->updated_at = $subkontrak->created_at;
                if (!$row->save()) {
                    throw new RuntimeException('Koreksi tidak tersimpan.');
                }
                return;
            }

            // Header subkontrak bisa dipakai lagi untuk baris WS yang berbeda.
            $this->insert($order, $subkontrak, $ws, $this->labelFields($request) + [
                'id_parameter' => $parameterId,
                'id_stp' => $request->id_stp,
                'jenis_analisa' => config('input_analyst_udara.supported_methods.other'),
                'data_perhitungan' => $this->calculations($subkontrak, $ws, null, $dataPerhitungan),
                'jenis_pengujian' => $subkontrak->jenis_pengujian,
                'referensi_analisa' => 'LEGACY-SUBKONTRAK-WS-' . $ws->getKey(),
                'input_analis' => $input,
                'hasil_analisa' => [],
                'input_koreksi' => $correctionInput,
                'hasil_analisa_koreksi' => $corrections,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Gagal menyimpan salinan hasil subkontrak Udara.', 0, $e);
        }
    }
}
