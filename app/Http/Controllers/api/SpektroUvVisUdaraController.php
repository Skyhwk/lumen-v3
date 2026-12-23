<?php

namespace App\Http\Controllers\api;

use App\Models\LingkunganHeader;
use App\Models\WsValueLingkungan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Services\ApproveAnalystService;
use App\Services\KoreksiOtomatisService;
use App\Services\WorksheetUdaraIndex;
use Carbon\Carbon;

class SpektroUvVisUdaraController extends Controller
{
    public function index(Request $request)
    {
        $data = LingkunganHeader::with('ws_udara')
            ->where('lingkungan_header.is_active', true)
            ->where('lingkungan_header.template_stp', $request->template_stp);

        return WorksheetUdaraIndex::make($request, $data, $request->approve);
    }

    public function approveData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = LingkunganHeader::with(['ws_udara', 'ws_value'])
                ->where('id', $request->id)
                ->where('is_active', true)
                ->first();
            if ($data->is_approved == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' sudah di approve'
                ], 401);
            }

            // Koreksi otomatis (Spektro UV-VIS): bawa LingkunganHeader + relasi ws_udara + data_shift ke service.
            // Rumus per parameter mengacu dokumen lab (contoh SO2: SO2.xlsx).
            $targetParameter = ['SO2'];

            if (in_array($data->parameter, $targetParameter, true)) {
                KoreksiOtomatisService::koreksiOtomatis($data);
            }

            $data->is_approved = 1;
            $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->approved_by = $this->karyawan;
            $data->save();

            ApproveAnalystService::noSampel($data->no_sampel)
                ->approvedBy($this->karyawan)
                ->menu('Analysis');

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' berhasil di approve'
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            dd($th);
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage()
            ], 401);
        }
    }

    public function deleteData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = LingkunganHeader::where('id', $request->id)->first();
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $ws_value = WsValueLingkungan::where('lingkungan_header_id', $request->id)->where('is_active', true)->first();
            if ($ws_value) {
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' berhasil dihapus .!'
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage()
            ], 401);
        }
    }
}
