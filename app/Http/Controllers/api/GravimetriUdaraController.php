<?php

namespace App\Http\Controllers\api;

use App\Models\LingkunganHeader;
use App\Models\DebuPersonalHeader;
use App\Models\WsValueLingkungan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Services\ApproveAnalystService;
use App\Services\GravimetriUdaraIndex;
use App\Models\DustFallHeader;
use Carbon\Carbon;

class GravimetriUdaraController extends Controller
{
    public function index(Request $request)
    {
        return GravimetriUdaraIndex::make($request);
    }

    public function approveData(Request $request){

        DB::beginTransaction();
        try {
            if ($request->has('worksheet_source')) {
                $data = $this->findWorksheetRow($request);
            } else {
                $data = LingkunganHeader::where('id', $request->id)->where('is_active', true)->first();
                if (is_null($data) || $data->is_approved == 1) {
                    $data = DebuPersonalHeader::where('id', $request->id)->where('is_active', true)->first();
                }
                if (is_null($data) || $data->is_approved == 1) {
                    $data = DustFallHeader::where('id', $request->id)->where('is_active', true)->first();
                }
            }
            if($data->is_approved == 1){
                return response()->json([
                    'status' => false,
                    'message' => 'Data udara gravimetri no sample ' . $data->no_sampel . ' sudah di approve'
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
                'message' => 'Data Udara gravimetri no sample ' . $data->no_sampel . ' berhasil di approve'
            ],200);

        } catch (\Throwable $th) {
            DB::rollBack();
            // dd($th);
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage()
            ],401);
        }
    }

    public function deleteData(Request $request){
        DB::beginTransaction();
        try {
            if ($request->has('worksheet_source')) {
                $data = $this->findWorksheetRow($request);
            } else {
                $data = LingkunganHeader::where('id', $request->id)->where('is_active', true)->first();
                if (is_null($data)) {
                    $data = DebuPersonalHeader::where('id', $request->id)->where('is_active', true)->first();
                }
                if (is_null($data)) {
                    $data = DustFallHeader::where('id', $request->id)->where('is_active', true)->first();
                }
            }
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $ws_value = $request->has('worksheet_source')
                ? $data->ws_value()->where('is_active', true)->first()
                : WsValueLingkungan::where('lingkungan_header_id', $request->id)->where('is_active', true)->first();
            if($ws_value){
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data Udara gravimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!'
            ],200);

        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage()
            ],401);
        }
    }

    private function findWorksheetRow(Request $request)
    {
        $source = $request->input('worksheet_source');
        $model = is_string($source) ? (GravimetriUdaraIndex::SOURCES[$source] ?? null) : null;
        if ($model === null) {
            throw new \InvalidArgumentException('Sumber data worksheet gravimetri tidak valid.');
        }

        return $model::where('is_active', true)
            ->where('template_stp', 19)
            ->findOrFail($request->id);
    }
}
