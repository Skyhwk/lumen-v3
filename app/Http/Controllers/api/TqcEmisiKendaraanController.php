<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\DataLapanganEmisiKendaraan;
use App\Models\TqcApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

use App\Models\OrderDetail;
use App\Models\LhpsEmisiHeader;
use App\Models\DataLapanganEmisiOrder;
use App\Models\LhpsEmisiDetail;
use App\Models\MasterKendaraan;

class TqcEmisiKendaraanController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_EMISI_KENDARAAN;
    }

    public function getTrend(Request $request)
    {
        $orderDetails = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 1)
            ->where('is_active', 1)
            ->get();

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $emisiOrder = DataLapanganEmisiOrder::where('no_sampel', $orderDetail->no_sampel)->where('is_active', 1)->first() ?? null;
            
            if(!$emisiOrder){
                continue;
            }

            $id_kendaraan = $emisiOrder->id_kendaraan;

            $idFdlList = DataLapanganEmisiOrder::where('id_kendaraan', $id_kendaraan)
                ->where('is_active', 1)
                ->pluck('id_fdl')->toArray();

            $dataLapanganEmisiKendaraan = DataLapanganEmisiKendaraan::whereIn('id', $idFdlList)->get();

            $mapHasil = fn($col) => $col->values()
                ->map(fn($hasil_uji) => json_encode([
                    'co2'       => $hasil_uji->co2,
                    'co'        => $hasil_uji->co,
                    'hc'        => $hasil_uji->hc,
                    'o2'        => $hasil_uji->o2,
                    'opasitas'  => $hasil_uji->opasitas,
                ]))
                ->toArray();

            $currentDataLapangan = $dataLapanganEmisiKendaraan->where('no_sampel', $orderDetail->no_sampel);
            $hasil   = $mapHasil($currentDataLapangan);
            $history = $mapHasil($dataLapanganEmisiKendaraan->where('no_sampel', '!=', $orderDetail->no_sampel));

            $currentDataLapangan = $currentDataLapangan->first();

            $data[] = [
                'no_sampel' => $orderDetail->no_sampel,
                'titik' => $orderDetail->keterangan_1,
                'history' => $history,
                'hasil' => $hasil,
                // 'min' => optional($emisiHeader)->min,
                // 'max' => optional($emisiHeader)->max,
                'sampler' => $currentDataLapangan->created_by,
                'approved_by' => $currentDataLapangan->approved_by,
                'id' => $currentDataLapangan->id,
                'nama_perusahaan' => $orderDetail->nama_perusahaan,
                'no_order' => $orderDetail->no_order,
                'kategori_3' => $orderDetail->kategori_3,
                'data_lapangan_emisi_kendaraan' => $currentDataLapangan
            ];
        }

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    public function detailLapangan(Request $request)
    {
        $data = DataLapanganEmisiKendaraan::where('no_sampel', $request->no_sampel)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first();
        if (!$data) {
            return response()->json(['status' => false, 'message' => 'Data lapangan tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
    }
}
