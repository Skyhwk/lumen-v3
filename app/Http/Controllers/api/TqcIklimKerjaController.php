<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Datatables;

use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\OrderDetail;
use App\Models\IklimHeader;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use App\Models\LhpsIklimHeader;
use App\Models\LhpsIklimDetail;

class TqcIklimKerjaController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_IKLIM_KERJA;
    }

    public function getTrend(Request $request)
    {
        $orderDetails = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 1)
            ->where('is_active', 1)
            ->get();

        // $lhpsIklimKerjaHeader = LhpsIklimHeader::where('no_lhp', $request->cfr)->first();

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            // $iklimkerjaHeader = IklimHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $header = IklimHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $lhpsIklimKerjaHeader = LhpsIklimHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
            $lhpsIklimKerjaDetail = LhpsIklimDetail::where('keterangan', $orderDetail->keterangan_1)
                ->pluck('hasil')
                ->toArray();

            $data[] = [
                'no_sampel' => $orderDetail->no_sampel,
                'titik' => $orderDetail->keterangan_1,
                'history' => $lhpsIklimKerjaDetail,
                'hasil' => optional(WsValueUdara::where('no_sampel', $orderDetail->no_sampel)->orderByDesc('id')->first())->hasil1,
                // 'min' => optional($iklimkerjaHeader)->min,
                // 'max' => optional($iklimkerjaHeader)->max,
                'analyst' => optional($header)->created_by,
                'approved_by' => optional($header)->approved_by
            ];
        }

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    public function detailLapangan(Request $request)
    {
        $data = \App\Models\DataLapanganIklimPanas::where('no_sampel', $request->no_sampel)->first()
            ?: \App\Models\DataLapanganIklimDingin::where('no_sampel', $request->no_sampel)->first();
        if (!$data) {
            return response()->json(['status' => false, 'message' => 'Data lapangan tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
    }
}
