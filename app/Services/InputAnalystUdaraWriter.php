<?php

namespace App\Services;

use App\Models\HasilAnalisaUdara;
use App\Models\WsValueLingkungan;
use App\Models\WsValueMicrobio;
use App\Models\WsValueUdara;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use RuntimeException;
use Throwable;

/**
 * Menyalin hasil yang sudah ditulis InputParameterController.
 * Transaksi dan seluruh keputusan pengujian tetap milik pemanggil.
 */
class InputAnalystUdaraWriter
{
    private const METHODS = [
        'spektro_uv_vis' => 'SPEKTRO UV-VIS',
        'icp' => 'ICP',
        'gravimetri' => 'GRAVIMETRI',
        'debu_personal' => 'DEBU PERSONAL',
        'dust_fall' => 'DUSTFALL',
        'mikrobiologi' => 'MIKROBIOLOGI UDARA',
        'other' => 'OTHER',
    ];

    private const REFERENCES = [
        'lingkungan_header' => 'LEGACY-LINGKUNGAN-',
        'debu_personal_header' => 'LEGACY-DEBU-PERSONAL-',
        'dustfall_header' => 'LEGACY-DUSTFALL-',
        'microbio_header' => 'LEGACY-MICROBIO-',
    ];

    private const MEASUREMENTS = [
        'ks', 'kb', 'w1', 'w2', 'b1', 'b2', 'bk1', 'bk2', 'bki1', 'bki2', 'vl', 'st',
        'a', 't', 'hp', 'fp', 'is_follow', 'volume', 'jumlah_coloni', 'jumlah_mikroba',
        'jumlah_pengencer', 'luas', 'flow', 'flow_rate', 'durasi', 'suhu', 'tekanan',
        'tekanan_udara', 'kelembaban', 'use_absorbansi', 'tipe_data', 'nilQs', 'array_qs',
        'average_flow', 'cfu', 'debit', 'waktu',
        'flow_array', 'durasi_array', 'suhu_array', 'tekanan_array', 'data_total',
        'luas_botol', 'selisih_hari', 'k_sample', 'k_blanko', 'Qs', 'Vstd', 'V', 'Vu', 'Vs', 'Ta',
    ];

    private function enabled(string $method): bool
    {
        $mode = config('input_analyst_udara.mode', 'legacy');
        if ($mode === 'legacy') {
            return false;
        }

        $methods = config('input_analyst_udara.methods', []);
        if ($mode !== 'dual' || !is_array($methods) || !$methods || array_diff($methods, array_keys(self::METHODS))) {
            throw new RuntimeException('Konfigurasi penyimpanan Input Analyst Udara tidak valid.');
        }

        return in_array($method, $methods, true);
    }

    public function copy(
        string $method,
        Request $request,
        Model $order,
        Model $header,
        Model $ws,
        array $measurements = [],
        ?WsValueLingkungan $lingkungan = null
    ): void {
        if (!$this->enabled($method)) {
            return;
        }

        try {
            $this->checkTransaction($header, $ws);
            $type = $header->getTable();
            if ($ws instanceof WsValueLingkungan) {
                $lingkungan = $ws;
            }
            $input = $this->inputs($request, $header, $ws, $measurements);
            if ($lingkungan) {
                $this->checkTransaction($header, $lingkungan);
                $input += Arr::only($lingkungan->getAttributes(), self::MEASUREMENTS);
                $input['tekanan_udara'] = $lingkungan->tekanan_u;
            }

            $this->insert($order, $header, $ws, [
                'id_parameter' => $header->id_parameter,
                'id_stp' => $header->template_stp,
                'jenis_analisa' => self::METHODS[$method],
                'jenis_pengujian' => $request->input('jenis_pengujian'),
                'is_personal' => $method === 'debu_personal',
                'referensi_analisa' => self::REFERENCES[$type] . $header->getKey(),
                'input_analis' => $input,
                'hasil_analisa' => $this->results($ws),
                'legacy_ws_value_lingkungan_id' => $lingkungan ? $lingkungan->getKey() : null,
            ]);
        } catch (Throwable $e) {
            // Controller lama menangkap Exception dan meneruskan pesannya ke pengguna.
            throw new RuntimeException('Gagal menyimpan salinan hasil Input Analyst Udara.', 0, $e);
        }
    }

    private function checkTransaction(Model $header, Model $ws): void
    {
        $connection = $header->getConnection();
        if (!$connection->transactionLevel() || $connection !== $ws->getConnection()
            || $connection !== (new HasilAnalisaUdara)->getConnection()
            || !$header->getKey() || !$ws->getKey()) {
            throw new RuntimeException('Transaksi atau identitas WS tidak tersedia.');
        }
    }

    private function inputs(Request $request, Model $header, Model $ws, array $measurements): array
    {
        $attributes = $header->getAttributes();
        $input = array_replace(
            Arr::only($measurements, self::MEASUREMENTS),
            Arr::only($ws->getAttributes(), self::MEASUREMENTS),
            Arr::only($attributes, ['use_absorbansi', 'volume', 'flow', 'durasi', 'luas', 'jumlah_mikroba', 'fp', 'jumlah_pengencer'])
        );
        // Simpan input per shift sebelum transformasi, tanpa menyalin seluruh request.
        $input['input_form'] = $request->only(self::MEASUREMENTS);
        foreach (['inputan_analis', 'data_shift', 'data_pershift', 'volume_shift'] as $key) {
            if (isset($attributes[$key])) {
                $input[$key] = json_decode($attributes[$key], true, 512, JSON_THROW_ON_ERROR);
            }
        }

        return $input;
    }

    private function results(Model $ws): array
    {
        // Jalur retest lama melewati pemetaan WsValueUdara di helper sample.
        if ($ws instanceof WsValueMicrobio) {
            return ['hasil9' => $ws->hasil];
        }
        if ($ws instanceof WsValueLingkungan) {
            return ['hasil6' => $ws->C];
        }

        return array_filter($ws->getAttributes(), static function ($key) {
            return $key === 'satuan' || preg_match('/^hasil[0-9]+$/', $key);
        }, ARRAY_FILTER_USE_KEY);
    }

    private function insert(Model $order, Model $header, Model $ws, array $data): void
    {
        $row = new HasilAnalisaUdara();
        $row->fill($data + [
            'sumber_analisa' => 'ANALIS',
            'id_order_detail' => $order->getKey(),
            'no_sampel' => $header->no_sampel,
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

    public function copyOther(Request $request, Model $order, Model $subkontrak, WsValueUdara $ws, $parameterId): void
    {
        if (!$this->enabled('other')) {
            return;
        }

        try {
            $this->checkTransaction($subkontrak, $ws);
            $input = $request->only(['hp', 'fp', 'is_follow']);
            $input['id_subkontrak'] = $subkontrak->getKey();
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
                $row->input_koreksi = array_replace($row->input_koreksi ?? [], $input);
                $row->hasil_analisa_koreksi = array_replace($row->hasil_analisa_koreksi ?? [], $corrections);
                $row->updated_by = $subkontrak->created_by;
                $row->updated_at = $subkontrak->created_at;
                if (!$row->save()) {
                    throw new RuntimeException('Koreksi tidak tersimpan.');
                }
                return;
            }

            // Header subkontrak bisa dipakai lagi untuk baris WS yang berbeda.
            $this->insert($order, $subkontrak, $ws, [
                'id_parameter' => $parameterId,
                'id_stp' => $request->id_stp,
                'jenis_analisa' => self::METHODS['other'],
                'jenis_pengujian' => $subkontrak->jenis_pengujian,
                'referensi_analisa' => 'LEGACY-SUBKONTRAK-WS-' . $ws->getKey(),
                'input_analis' => $input,
                'hasil_analisa' => [],
                'input_koreksi' => $input,
                'hasil_analisa_koreksi' => $corrections,
            ]);
        } catch (Throwable $e) {
            throw new RuntimeException('Gagal menyimpan salinan hasil subkontrak Udara.', 0, $e);
        }
    }
}
