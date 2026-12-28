<?php

namespace App\Http\Controllers\api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Models\MicrobioHeader;
use App\Services\ApproveAnalystService;
use App\Services\WorksheetUdaraIndex;
use App\Models\WsValueUdara;
use App\Helpers\HelperSatuan;
use Carbon\Carbon;

class MikrobiologiUdaraController extends Controller
{
    public function index(Request $request)
    {
        $data = MicrobioHeader::where('is_active', true)->where('template_stp', 32);
        $satuanUdaraMap = HelperSatuan::getSatuanUdaraMap();

        return WorksheetUdaraIndex::make($request, $data, $request->is_approved, function ($table) use ($satuanUdaraMap) {
            $table->editColumn('volume_shift', function ($data) {
                    return $data->volume_shift ? json_decode($data->volume_shift, true) : null;
                })
                ->addColumn('hasil_dinamis', function ($data) use ($satuanUdaraMap) {
                    $hasil = [];
                    if ($data->ws_value) {
                        $wsArray = $data->ws_value->toArray();
                        foreach ($wsArray as $key => $value) {
                            if (preg_match('/^hasil(\d+)$/', $key, $matches)) {
                                if ($value !== null && $value !== '') {
                                    $index = $matches[1];
                                    $hasil[] = [
                                        'index'  => (int)$index,
                                        'label'  => 'C' . $index,
                                        'nilai'  => (string)$value,
                                        'satuan' => $satuanUdaraMap[$index] ?? ''
                                    ];
                                }
                            }
                        }
                        usort($hasil, function($a, $b) {
                            return $a['index'] <=> $b['index'];
                        });
                    }
                    return $hasil;
                });
        });
    }

    public function approveData(Request $request){

        DB::beginTransaction();
        try {
            $data = MicrobioHeader::where('id', $request->id)->where('is_active', true)->first();
            if($data->is_approved == 1){
                return response()->json([
                    'status' => false,
                    'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' sudah di approve'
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
                'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' berhasil di approve'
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
            $data = MicrobioHeader::where('id', $request->id)->first();
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $ws_value = WsValueUdara::where('id_microbiologi_header', $request->id)->where('is_active', true)->first();
            if($ws_value){
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' berhasil dihapus .!'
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
