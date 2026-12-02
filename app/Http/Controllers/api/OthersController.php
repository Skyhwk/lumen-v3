<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Subkontrak;
use App\Models\WsValueAir;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class OthersController extends Controller
{
    // public function index(Request $request){
    //     $data = Subkontrak::with('ws_value', 'order_detail')
    //     ->where('is_approved', $request->approve)
    //     ->where('is_active', true)
    //     ->where('template_stp', $request->template_stp);
    //     // ->orderBy('created_at', 'desc');
    //     return Datatables::of($data)->make(true);
    // }

    // 20-03-2025
    public function index(Request $request)
    {
        $data = Subkontrak::with('ws_value', 'order_detail')
            ->leftJoin('order_detail', 'order_detail.no_sampel', '=', 'subkontrak.no_sampel')
            ->where('subkontrak.is_approve', $request->approve)
            ->where('subkontrak.is_active', true)
            ->where('subkontrak.is_total', false)
            ->leftJoin('data_kode_analisa as dka', function ($join) {
                $join->on('dka.no_sampel', '=', 'subkontrak.no_sampel')
                    ->on('dka.nama_parameter', '=', 'subkontrak.parameter');
            })
            ->select('subkontrak.*', 'order_detail.tanggal_terima', 'dka.kode_analisa')
            ->orderByRaw("
                    CASE
                        WHEN order_detail.tanggal_terima IS NULL THEN 1
                        ELSE 0
                    END,
                    order_detail.tanggal_terima DESC
            ");
        return Datatables::of($data)
            ->addColumn('tanggal_terima', function ($item) {
                return $item->order_detail->tanggal_terima ?? '-';
            })

            ->addColumn('kode_analisa', function ($item) {
                return $item->kode_analisa ?? '-';
            })

            ->addColumn('kategori_3', function ($item) {
                return $item->order_detail->kategori_3 ?? '-';
            })

            ->filterColumn('kode_analisa', function ($query, $keyword) {
                $query->where('dka.kode_analisa', 'like', "%{$keyword}%");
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

                        if (! empty($column['search']['value'])) {

                            $columnName  = $column['name'] ?: $column['data'];
                            $searchValue = $column['search']['value'];

                            if ($columnName === 'kode_analisa') {
                                $query->where('dka.kode_analisa', 'like', "%{$searchValue}%");
                                continue;
                            }

                            // HANYA BOLEH FILTER KOLOM colorimetri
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
                                $query->where("subkontrak.$columnName", 'like', "%{$searchValue}%");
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
            $row = Subkontrak::query()
                ->where('is_active', true)
                ->where('is_total', false)
                ->selectRaw('SUM(is_approve = 0) as not_approved, SUM(is_approve = 1) as approved')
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

    public function deleteData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data                      = Subkontrak::where('id', $request->id)->first();
            $data->is_active           = false;
            $data->deleted_at          = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by          = $this->karyawan;
            $data->is_retest           = 1;
            $data->notes_reject_retest = $request->note;
            $data->save();

            $ws_value = WsValueAir::where('id_colorimetri', $request->id)->where('is_active', true)->first();
            if ($ws_value) {
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status'  => true,
                "success" => true,
                'message' => 'Data colorimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!',
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status'  => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage(),
            ], 401);
        }
    }
}
