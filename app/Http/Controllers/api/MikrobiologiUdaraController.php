<?php

namespace App\Http\Controllers\api;

use App\Models\OrderDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Models\MicrobioHeader;
use App\Services\ApproveAnalystService;
use App\Models\WsValueUdara;
use App\Helpers\HelperSatuan;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class MikrobiologiUdaraController extends Controller
{
    public function index(Request $request)
    {
        $data = MicrobioHeader::with('ws_value', 'order_detail')
            ->where('is_approved', $request->is_approved)
            ->where('is_active', true)
            ->where('template_stp', 32)
            ->leftJoin('data_kode_analisa as dka', function ($join) {
                $join->on('dka.no_sampel', '=', 'microbio_header.no_sampel')
                    ->on('dka.nama_parameter', '=', 'microbio_header.parameter');
            })
            ->select('microbio_header.*', 'dka.kode_analisa')
            ->orderByRaw("
                CASE 
                    WHEN tanggal_terima IS NULL THEN 1
                    ELSE 0
                END,
                tanggal_terima DESC
            ");
        $satuanUdaraMap = HelperSatuan::getSatuanUdaraMap();

        return Datatables::of($data)
            ->editColumn('data_pershift', function ($data) {
                return $data->data_pershift ? json_decode($data->data_pershift, true) : null;
            })
            ->editColumn('volume_shift', function ($data) {
                return $data->volume_shift ? json_decode($data->volume_shift, true) : null;
            })
            ->editColumn('data_shift', function ($data) {
                return $data->data_shift ? json_decode($data->data_shift, true) : null;
            })
            ->addColumn('tanggal_terima', function ($item) {
                return $item->order_detail->tanggal_terima ?? '-';
            })
            ->addColumn('kode_analisa', function ($item) {
                return $item->kode_analisa ?? '-';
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
                    usort($hasil, function ($a, $b) {
                        return $a['index'] <=> $b['index'];
                    });
                }
                return $hasil;
            })
            ->addColumn('kategori_3', function ($item) {
                return $item->order_detail->kategori_3 ?? '-';
            })

            ->filterColumn('tanggal_terima', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    $query->where('tanggal_terima', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('kode_analisa', function ($query, $keyword) {
                $query->where('dka.kode_analisa', 'like', "%{$keyword}%");
            })
            ->filterColumn('kategori_3', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    $query->where('kategori_3', 'like', "%{$keyword}%");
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
                                $query->where("microbio_header.$columnName", 'like', "%{$searchValue}%");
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
            $row = MicrobioHeader::query()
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
            $data = MicrobioHeader::where('id', $request->id)->where('is_active', true)->first();
            if ($data->is_approved == 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data Lingkungan no sample ' . $data->no_sampel . ' sudah di approve'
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
            $data = MicrobioHeader::where('id', $request->id)->first();
            $data->is_active = false;
            $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by = $this->karyawan;
            $data->save();

            $ws_value = WsValueUdara::where('id_microbiologi_header', $request->id)->where('is_active', true)->first();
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
