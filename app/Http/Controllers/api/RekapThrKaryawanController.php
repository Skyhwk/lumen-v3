<?php

namespace App\Http\Controllers\api;

use App\Models\ThrHeader;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RekapThrKaryawanController extends ThrFinanceController
{
    protected const MENU = 'Rekap THR Karyawan';
    protected const TRANSFERRED = true;

    public function paidThr(Request $request)
    {
        return $this->changeHeader($request, ['update', 'approve'], function (ThrHeader $header) use ($request) {
            $status = $request->input('status');
            if (!in_array($status, ['PAID', 'UNPAID'], true)) {
                return response()->json(['message' => 'Status pembayaran THR tidak valid.'], 422);
            }

            $detail = $header->details()->find((int) $request->thr_detail_id);
            if (!$detail) {
                return response()->json(['message' => 'Detail THR tidak ditemukan pada dokumen ini.'], 404);
            }

            $detail->is_paid = $status === 'PAID';
            $detail->updated_at = Carbon::now();
            $detail->updated_by = $this->karyawan;
            $detail->save();

            return response()->json(['message' => 'Status pembayaran karyawan berhasil diperbarui.']);
        });
    }
}
