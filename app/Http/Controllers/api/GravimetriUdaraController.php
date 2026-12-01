<?php

namespace App\Http\Controllers\api;

use App\Models\LingkunganHeader;
use App\Models\DebuPersonalHeader;
use App\Models\OrderDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Services\ApproveAnalystService;
use App\Models\DustFallHeader;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class GravimetriUdaraController extends Controller
{
    // public function index(Request $request){
    //     $data = LingkunganHeader::with('ws_value', 'order_detail')
    //     ->where('is_approved', $request->approve)
    //     ->where('is_active', true)
    //     ->where('template_stp', $request->template_stp);
    //     // ->orderBy('created_at', 'desc');
    //     return Datatables::of($data)->make(true);
    // }

    // 20-03-2025
    public function index(Request $request){
        $dataLingkungan = LingkunganHeader::with('ws_udara', 'order_detail', 'ws_value')
            ->where('is_approved', $request->approve)
            ->where('is_active', true)
            ->where('template_stp', $request->template_stp)
            ->orderByRaw("
                CASE 
                    WHEN lingkungan_header.tanggal_terima IS NULL THEN 1
                    ELSE 0
                END,
                lingkungan_header.tanggal_terima DESC
            ")
            ->get();

        $dataDustfall = DustFallHeader::with('ws_udara', 'order_detail', 'ws_value')
            ->where('is_approved', $request->approve)
            ->where('is_active', true)
            ->where('template_stp', $request->template_stp)
            ->orderByRaw("
                CASE 
                    WHEN dustfall_header.tanggal_terima IS NULL THEN 1
                    ELSE 0
                END,
                dustfall_header.tanggal_terima DESC
            ")
            ->get();

        $dataDebu = DebuPersonalHeader::with('ws_udara', 'order_detail', 'ws_value')
            ->where('is_approved', $request->approve)
            ->where('is_active', true)
            ->where('template_stp', $request->template_stp)
            ->orderByRaw("
                CASE 
                    WHEN debu_personal_header.tanggal_terima IS NULL THEN 1
                    ELSE 0
                END,
                debu_personal_header.tanggal_terima DESC
            ")
            ->get();

        $data = collect()
            ->concat($dataLingkungan)
            ->concat($dataDustfall)
            ->concat($dataDebu)
            ->values();
            
        return Datatables::of($data)
            ->addColumn('tanggal_terima', function ($item) {
                return $item->order_detail->tanggal_terima ?? '-';
            })
            ->addColumn('kategori_3', function ($item) {
                return $item->order_detail->kategori_3 ?? '-';
            })
            ->editColumn('data_pershift', function ($data) {
                return $data->data_pershift ? json_decode($data->data_pershift, true) : null;
            })
            ->editColumn('data_shift', function ($data) {
                return $data->data_shift ? json_decode($data->data_shift, true) : null;
            })
            ->editColumn('inputan_analis', function ($data) {
                if ($data instanceof DustFallHeader) {
                    return $data->inputan_analis
                        ? json_decode($data->inputan_analis, true)
                        : null;
                }
                return null;
            })

            // ->orderColumn('tanggal_terima', function ($query, $order) {
            //     $query->orderBy('tanggal_terima', $order);
            // })
            // ->orderColumn('created_at', function ($query, $order) {
            //     $query->orderBy('created_at', $order);
            // })
            // ->orderColumn('no_sampel', function ($query, $order) {
            //     $query->orderBy('no_sampel', $order);
            // })
            // ->filter(function ($query) use ($request) {
            //     if ($request->has('columns')) {
            //         $columns = $request->get('columns');
            //         foreach ($columns as $column) {
            //             if (isset($column['search']) && !empty($column['search']['value'])) {
            //                 $columnName = $column['name'] ?: $column['data'];
            //                 $searchValue = $column['search']['value'];

            //                 // Skip columns that aren't searchable
            //                 if (isset($column['searchable']) && $column['searchable'] === 'false') {
            //                     continue;
            //                 }

            //                 // Special handling for date fields
            //                 if ($columnName === 'tanggal_terima') {
            //                     // Assuming the search value is a date or part of a date
            //                     $query->whereDate('tanggal_terima', 'like', "%{$searchValue}%");
            //                 }
            //                 // Handle created_at separately if needed
            //                 elseif ($columnName === 'created_at') {
            //                     $query->whereDate('created_at', 'like', "%{$searchValue}%");
            //                 }
            //                 // Standard text fields
            //                 elseif (in_array($columnName, [
            //                     'no_sampel', 'parameter', 'jenis_pengujian'
            //                 ])) {
            //                     $query->where($columnName, 'like', "%{$searchValue}%");
            //                 }
            //             }
            //         }
            //     }
            // })
        ->make(true);
    }

    public function approveData(Request $request){

        DB::beginTransaction();
        try {
            $data = LingkunganHeader::where('id', $request->id)->where('is_active', true)->first();
            if(is_null($data) || $data->is_approved == 1){
                $data = DebuPersonalHeader::where('id', $request->id)->where('is_active', true)->first();
            }
            if(is_null($data) || $data->is_approved == 1){
                $data = DustFallHeader::where('id', $request->id)->where('is_active', true)->first();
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
            $data = LingkunganHeader::where('id', $request->id)->where('is_active', true)->first();
            if(is_null($data)){
                $data = DebuPersonalHeader::where('id', $request->id)->where('is_active', true)->first();

            }
            if(is_null($data)){
                $data = DustFallHeader::where('id', $request->id)->where('is_active', true)->first();
            }
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $wsCriteria = ['is_active' => true];
            if ($data instanceof LingkunganHeader) {
                $wsCriteria['id_lingkungan_header'] = $data->id;
            } elseif ($data instanceof DebuPersonalHeader) {
                $wsCriteria['id_debu_personal_header'] = $data->id;
            } elseif ($data instanceof DustFallHeader) {
                $wsCriteria['id_dustfall_header'] = $data->id;
            }
            \App\Support\WsValueLookup::deactivate($wsCriteria);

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
}
