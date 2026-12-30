<?php

namespace App\Services;

use App\Http\Controllers\api\InputParameterController;
use App\Models\DataKodeAnalisa;
use App\Models\HasilAnalisaUdara;
use App\Models\OrderDetail;
use App\Models\TemplateStp;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class InputHasilAnalisaUdaraService
{
    public const LABEL_ATTRIBUTE = 'input_hasil_analisa_udara.label';

    public static function activeResults(array $samples, array $parameters): Collection
    {
        return HasilAnalisaUdara::query()
            ->where('sumber_analisa', 'ANALIS')
            ->where('is_active', true)
            ->whereIn('no_sampel', $samples)
            ->whereIn('nama_parameter', $parameters)
            ->orderByDesc('id')
            ->get(['id_data_kode_analisa', 'kode_analisa', 'no_sampel', 'nama_parameter', 'approved_tc_by', 'note'])
            ->groupBy('no_sampel');
    }

    public static function flagsForKode(DataKodeAnalisa $row, Collection $results): array
    {
        $matches = $results->filter(static function ($result) use ($row) {
            if ($result->nama_parameter !== $row->nama_parameter) {
                return false;
            }
            if ($result->id_data_kode_analisa !== null) {
                return (int) $result->id_data_kode_analisa === (int) $row->id;
            }
            // Hasil lama belum selalu memiliki referensi label.
            return empty($result->kode_analisa) || $result->kode_analisa === $row->kode_analisa;
        });

        return [
            'check2' => $matches->isNotEmpty(),
            'check3' => $matches->contains(static fn ($result) => trim((string) $result->approved_tc_by) !== ''),
            'ket' => $matches->first()->note ?? '',
        ];
    }

    public static function persistFromInputHasilAnalisa(Request $request, TemplateStp $stp)
    {
        if (!$request->filled(['id_data_kode_analisa', 'kode_analisa', 'no_urut', 'tgl'])) {
            return response()->json(['message' => 'Referensi kode analisa Udara tidak lengkap.'], 422);
        }

        $row = DataKodeAnalisa::query()
            ->whereKey((int) $request->id_data_kode_analisa)
            ->whereDate('tanggal_scanned', $request->tgl)
            ->where('kode_analisa', $request->kode_analisa)
            ->where('no_urut', $request->no_urut)
            ->first();
        $parameters = json_decode($stp->param, true);
        if (!$row || $row->no_sampel !== $request->no_sample || $row->nama_parameter !== $request->parameter
            || !is_array($parameters) || !in_array($row->nama_parameter, $parameters, true)
            || !OrderDetail::where('no_sampel', $row->no_sampel)->where('is_active', true)
                ->where('kategori_2', $stp->category_id . '-Udara')->exists()) {
            return response()->json(['message' => 'Kode tidak sesuai dengan sampel atau template. Muat ulang data.'], 422);
        }

        // Pisahkan metadata label dari input rumus tanpa mengubah request menu asal.
        $inputs = $request->except([
            'id_data_kode_analisa', 'kode_analisa', 'no_urut', 'kode_lengkap', 'no_sampel', 'category',
        ]);
        $analystRequest = $request->duplicate([], $inputs);
        if ($request->isJson()) {
            $analystRequest->setJson($analystRequest->request);
        }
        $analystRequest->attributes->set(self::LABEL_ATTRIBUTE, $row);

        return app(InputParameterController::class)->addValueParamApi($analystRequest);
    }
}
