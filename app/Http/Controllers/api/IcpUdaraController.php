<?php

namespace App\Http\Controllers\api;

use App\Models\LingkunganHeader;
use App\Models\WsValueLingkungan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Services\ApproveAnalystService;
use App\Services\WorksheetUdaraIndex;
use Carbon\Carbon;

class IcpUdaraController extends Controller
{
    public function index(Request $request)
    {
        $data = LingkunganHeader::with('ws_udara')
            ->where('lingkungan_header.is_active', true)
            ->where('lingkungan_header.template_stp', $request->template_stp);

        return WorksheetUdaraIndex::make($request, $data, $request->approve, function ($table) {
            $table->addColumn('type_fdl', function ($item) {
                return ($item->order_detail->kategori_3 ?? null) === '27-Udara Lingkungan Kerja' ? 'ulk' : 'ambient';
            });
        });
    }

    public function approveData(Request $request){

        DB::beginTransaction();
        try {
            $data = LingkunganHeader::where('id', $request->id)->where('is_active', true)->first();
            if($data->is_approved == 1){
                return response()->json([
                    'status' => false,
                    'message' => 'Data udara ICP no sample ' . $data->no_sampel . ' sudah di approve'
                ],401);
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
                'message' => 'Data Udara ICP no sample ' . $data->no_sampel . ' berhasil di approve'
            ],200);

        } catch (\Throwable $th) {
            DB::rollBack();
            dd($th);
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage()
            ],401);
        }
    }

    public function deleteData(Request $request){
        DB::beginTransaction();
        try {
            $data = LingkunganHeader::where('id', $request->id)->first();
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $ws_value = WsValueLingkungan::where('lingkungan_header_id', $request->id)->where('is_active', true)->first();
            if($ws_value){
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data Udara ICP no sample ' . $data->no_sampel . ' berhasil dihapus .!'
            ],200);

        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage()
            ],401);
        }
    }
}
