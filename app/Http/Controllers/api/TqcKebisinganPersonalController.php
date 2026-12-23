<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Datatables;

use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\OrderDetail;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use App\Models\KebisinganHeader;
use App\Models\LhpsKebisinganHeader;
use App\Models\LhpsKebisinganDetail;

class TqcKebisinganPersonalController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_KEBISINGAN_PERSONAL;
    }

    public function getTrend(Request $request)
    {
        $orderDetails = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 1)
            ->where('is_active', 1)
            ->get();

        $lhpsKebisinganHeader = LhpsKebisinganHeader::where('no_lhp', $request->cfr)->first();

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $kebisinganHeader = KebisinganHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $lhpsKebisinganHeader = LhpsKebisinganHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
            $lhpsKebisinganDetail = LhpsKebisinganDetail::where('lokasi_keterangan', $orderDetail->keterangan_1)
                ->pluck('hasil_uji')
                ->toArray();

            $data[] = [
                'no_sampel' => $orderDetail->no_sampel,
                'titik' => $orderDetail->keterangan_1,
                'history' => $lhpsKebisinganDetail,
                'hasil' => optional(WsValueUdara::where('no_sampel', $orderDetail->no_sampel)->orderByDesc('id')->first())->hasil1,
                'nab' => optional(WsValueUdara::where('no_sampel', $orderDetail->no_sampel)->orderByDesc('id')->first())->nab,
                'analyst' => optional($kebisinganHeader)->created_by,
                'approved_by' => optional($kebisinganHeader)->approved_by
            ];
        }

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    public function detailLapangan(Request $request)
    {
        $data = \App\Models\DataLapanganKebisinganPersonal::where('no_sampel', $request->no_sampel)->first();
        if (!$data) {
            return response()->json(['status' => false, 'message' => 'Data lapangan tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
    }
}
