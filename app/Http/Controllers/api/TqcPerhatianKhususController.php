<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Services\TqcApprovalService;
use Illuminate\Http\Request;

class TqcPerhatianKhususController extends Controller
{
    public function perhatianKhusus(Request $request)
    {
        $noLhp = trim((string) $request->no_lhp);
        if ($noLhp === '') {
            return response()->json(['message' => 'No. LHP wajib diisi'], 422);
        }

        $data = TqcApprovalService::getPerhatianKhusus($noLhp);
        if (!$data) {
            return response()->json(['message' => 'Data TQC approval tidak ditemukan'], 404);
        }

        return response()->json(['data' => $data], 200);
    }
}
