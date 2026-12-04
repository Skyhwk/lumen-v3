<?php

namespace App\Http\Controllers\api;

use App\Models\EmisiCerobongHeader;
use App\Models\OrderDetail;
use App\Models\WsValueEmisiCerobong;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Services\ApproveAnalystService;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class SpektroUvVisEmisiController extends Controller
{
    // public function index(Request $request){
    //     $data = EmisiCerobongHeader::with('ws_value', 'order_detail')
    //     ->where('is_approved', $request->approve)
    //     ->where('is_active', true)
    //     ->where('template_stp', $request->template_stp);
    //     // ->orderBy('created_at', 'desc');
    //     return Datatables::of($data)->make(true);
    // }

    // 20-03-2025
    public function index(Request $request)
    {
        $data = EmisiCerobongHeader::with('ws_value', 'order_detail')
            ->where('emisi_cerobong_header.is_approved', $request->approve)
            ->where('emisi_cerobong_header.is_active', true)
            ->where('emisi_cerobong_header.template_stp', $request->template_stp)
            ->leftJoin('data_kode_analisa as dka', function ($join) {
                $join->on('dka.no_sampel', '=', 'emisi_cerobong_header.no_sampel')
                    ->on('dka.nama_parameter', '=', 'emisi_cerobong_header.parameter');
            })
            ->select('emisi_cerobong_header.*', 'dka.kode_analisa')
            ->orderByRaw("
                CASE 
                    WHEN emisi_cerobong_header.tanggal_terima IS NULL THEN 1
                    ELSE 0
                END,
                emisi_cerobong_header.tanggal_terima DESC
            ");
        return Datatables::of($data)
            ->editColumn('data_analis', function ($data) {
                return $data->data_analis ? json_decode($data->data_analis, true) : null;
            })
            ->addColumn('tanggal_terima', function ($item) {
                return $item->order_detail->tanggal_terima ?? '-';
            })

            ->addColumn('kategori_3', function ($item) {
                return $item->order_detail->kategori_3 ?? '-';
            })

            ->addColumn('kode_analisa', function ($item) {
                return $item->kode_analisa ?? '-';
            })

            ->filterColumn('tanggal_terima', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    $query->where('tanggal_terima', 'like', "%{$keyword}%");
                });
            })

            ->filterColumn('kategori_3', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    $query->where('kategori_3', 'like', "%{$keyword}%");
                });
            })

            ->filterColumn('hasil', function ($query, $keyword) {
                $query->whereHas('ws_value', function ($query) use ($keyword) {
                    $query->where('hasil', 'like', "%{$keyword}%");
                });
            })

            ->filterColumn('ws_value.hasil', function ($query, $keyword) {
                $query->whereHas('ws_value', function ($query) use ($keyword) {
                    $query->where('hasil', 'like', "%{$keyword}%");
                });
            })

            ->filter(function ($query) use ($request) {

                if ($request->has('columns')) {
                    $columns = $request->get('columns');

                    foreach ($columns as $column) {

                        if (!empty($column['search']['value'])) {
                            $columnName = $column['name'] ?: $column['data'];
                            $searchValue = $column['search']['value'];

                            if ($columnName === 'kode_analisa') {
                                $query->where('dka.kode_analisa', 'like', "%{$searchValue}%");
                                continue;
                            }

                            // HANYA BOLEH FILTER KOLOM emisi_cerobong_header
                            if (in_array($columnName, [
                                'no_sampel',
                                'parameter',
                                'jenis_pengujian',
                                'approved_by',
                                'approved_at',
                                'created_at',
                                'created_by',
                                'note',
                                'notes_reject'
                            ])) {
                                $query->where("emisi_cerobong_header.$columnName", 'like', "%{$searchValue}%");
                            }
                        }
                    }
                }
            })
            ->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $row = EmisiCerobongHeader::query()
                ->where('is_active', true)
                ->where('template_stp', $request->template_stp)
                ->selectRaw('SUM(is_approved = 0) as not_approved, SUM(is_approved = 1) as approved')
                ->first();

            return response()->json([
                'success' => true,
                'data' => [
                    'not_approved' => (int) ($row->not_approved ?? 0),
                    'approved' => (int) ($row->approved ?? 0),
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    public function approveData(Request $request)
    {

        DB::beginTransaction();
        try {
            $data = EmisiCerobongHeader::where('id', $request->id)->where('is_active', true)->first();
            if ($data->is_approved == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data emisi cerobong no sample ' . $data->no_sampel . ' sudah di approve'
                ], 401);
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
                'message' => 'Data emisi cerobong no sample ' . $data->no_sampel . ' berhasil di approve'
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
            $data = EmisiCerobongHeader::where('id', $request->id)->first();
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $ws_value = WsValueEmisiCerobong::where('id_emisi_cerobong_header', $request->id)->where('is_active', true)->first();
            if ($ws_value) {
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data emisi cerobong no sample ' . $data->no_sampel . ' berhasil dihapus .!'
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
