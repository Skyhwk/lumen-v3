<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\DataKodeAnalisa;
use App\Models\HasilAnalisaAir;
use App\Services\ApproveAnalystService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class TitrimetriController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | KODE LAMA — titrimetri + ws_value_air + WorksheetAirIndex (dinonaktifkan)
    |--------------------------------------------------------------------------
    |
    | use App\Models\Titrimetri;
    | use App\Models\WsValueAir;
    | use App\Services\WorksheetAirIndex;
    |
    | public function index(Request $request)
    | {
    |     return WorksheetAirIndex::make($request, new Titrimetri());
    | }
    |
    | public function approveData(Request $request)
    | {
    |     DB::beginTransaction();
    |     try {
    |         $data = Titrimetri::where('id', $request->id)->where('is_active', true)->first();
    |         if ($data->is_approved == 1) {
    |             return response()->json([
    |                 'status' => false,
    |                 'message' => 'Data Titrimetri no sample ' . $data->no_sampel . ' sudah di approve'
    |             ], 401);
    |         }
    |         $data->is_approved = 1;
    |         $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
    |         $data->approved_by = $this->karyawan;
    |         $data->save();
    |
    |         ApproveAnalystService::noSampel($data->no_sampel)
    |             ->approvedBy($this->karyawan)
    |             ->menu('Analysis');
    |
    |         DB::commit();
    |
    |         return response()->json([
    |             'status' => true,
    |             'message' => 'Data Titrimetri no sample ' . $data->no_sampel . ' berhasil di approve'
    |         ], 200);
    |
    |     } catch (\Throwable $th) {
    |         DB::rollBack();
    |         return response()->json([
    |             'status' => false,
    |             'message' => 'Terjadi kesalahan! ' . $th->getMessage()
    |         ], 401);
    |     }
    | }
    |
    | public function deleteData(Request $request)
    | {
    |     DB::beginTransaction();
    |     try {
    |         $data = Titrimetri::where('id', $request->id)->first();
    |         $data->is_active = false;
    |         $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
    |         $data->deleted_by = $this->karyawan;
    |         $data->is_retest = 1;
    |         $data->notes_reject_retest = $request->note;
    |         $data->save();
    |
    |         $ws_value = WsValueAir::where('id_Titrimetri', $request->id)->where('is_active', true)->first();
    |         if ($ws_value) {
    |             $ws_value->is_active = false;
    |             $ws_value->save();
    |         }
    |
    |         DB::commit();
    |
    |         return response()->json([
    |             'status' => true,
    |             "success" => true,
    |             'message' => 'Data Titrimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!'
    |         ], 200);
    |
    |     } catch (\Throwable $th) {
    |         DB::rollBack();
    |         return response()->json([
    |             'status' => false,
    |             'message' => 'Terjadi kesalahan! ' . $th->getMessage()
    |         ], 401);
    |     }
    | }
    |
    |--------------------------------------------------------------------------
    */

    private const DEFAULT_STP_TITRIMETRI = 4;

    /** Kolom pengukuran worksheet titrimetri (JSON input_analis). */
    private const MEASUREMENT_INPUT_KEYS = [
        'vts',
        'vtb',
        'vs',
        'konsentrasi_titan',
        'v_edta_a',
        'v_edta_b',
        'm_edta',
        'vcu',
    ];

    public function index(Request $request)
    {
        return $this->datatableHasilAnalisaAir($request);
    }

    public function approveData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = HasilAnalisaAir::where('id', $request->id)
                ->where('is_active', true)
                ->first();

            if (!$data) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data tidak ditemukan',
                ], 404);
            }

            if ($data->approved_atasan_at !== null) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data Titrimetri no sample ' . $data->no_sampel . ' sudah di approve',
                ], 401);
            }

            $data->is_approved = true;
            $data->approved_atasan_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->approved_atasan_by = $this->karyawan;
            $data->save();

            ApproveAnalystService::noSampel($data->no_sampel)
                ->approvedBy($this->karyawan)
                ->menu('Analysis');

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Data Titrimetri no sample ' . $data->no_sampel . ' berhasil di approve',
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage(),
            ], 401);
        }
    }

    public function deleteData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = HasilAnalisaAir::where('id', $request->id)->first();

            if (!$data) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data tidak ditemukan',
                ], 404);
            }

            $input = is_array($data->input_analis) ? $data->input_analis : [];
            if ($request->filled('note')) {
                $input['notes_reject_retest'] = $request->note;
            }
            $input['is_retest'] = true;

            $data->is_active = false;
            $data->input_analis = $input;
            $data->rejected_by = $this->karyawan;
            $data->rejected_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->save();

            DB::commit();

            return response()->json([
                'status' => true,
                'success' => true,
                'message' => 'Data Titrimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!',
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage(),
            ], 401);
        }
    }

    private function datatableHasilAnalisaAir(Request $request)
    {
        $table = 'hasil_analisa_air';
        $stpId = (int) ($request->input('template_stp') ?: self::DEFAULT_STP_TITRIMETRI);
        $approvedTab = filter_var($request->input('approve'), FILTER_VALIDATE_BOOLEAN);

        $year = filter_var($request->input('year'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1900, 'max_range' => 9998],
        ]) ?: Carbon::now('Asia/Jakarta')->year;

        $base = HasilAnalisaAir::query()
            ->where("$table.is_active", true)
            ->forStp($stpId)
            ->where("$table.created_at", '>=', "$year-01-01")
            ->where("$table.created_at", '<', ($year + 1) . '-01-01');

        $pendingCount = null;
        if ($request->boolean('include_tab_counts')) {
            $pendingCount = (clone $base)->worksheetApproved(false)->count();
        }

        $data = (clone $base)->worksheetApproved($approvedTab);
        $this->applyWorksheetListEagerLoad($data, $table);

        if (!$request->input('order')) {
            $data->orderByDesc($this->orderDetailColumnSubquery('tanggal_terima', $table));
        }

        $filterDate = function ($query, $column, $keyword) {
            if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/D', $keyword, $parts)
                && checkdate((int) $parts[2], (int) ($parts[3] ?? 1), (int) $parts[1])) {
                $from = Carbon::createFromDate((int) $parts[1], (int) $parts[2], (int) ($parts[3] ?? 1))->startOfDay();
                $to = isset($parts[3]) ? $from->copy()->addDay() : $from->copy()->addMonth();

                $query->where($column, '>=', $from->toDateString())
                    ->where($column, '<', $to->toDateString());
            } else {
                $query->where($column, 'like', "%{$keyword}%");
            }
        };

        $missingKode = 'N/A';
        $kodeSub = DataKodeAnalisa::query()
            ->selectRaw("CONCAT(TRIM(kode_analisa), ' - ', TRIM(no_urut))")
            ->whereColumn('data_kode_analisa.no_sampel', "$table.no_sampel")
            ->whereColumn('data_kode_analisa.nama_parameter', "$table.nama_parameter")
            ->orderBy('data_kode_analisa.id')
            ->limit(1);
        $kodeSql = 'COALESCE((' . $kodeSub->toSql() . '), ?)';
        $kodeBindings = array_merge($kodeSub->getBindings(), [$missingKode]);

        $response = Datatables::of($data)
            ->addColumn('kode_analisa', function ($item) {
                return $item->relationLoaded('dataKodeAnalisa') && $item->dataKodeAnalisa
                    ? $item->dataKodeAnalisa->kode_lengkap
                    : $item->kodeAnalisaLabel();
            })
            ->addColumn('parameter', fn ($item) => $item->nama_parameter)
            ->addColumn('fp', fn ($item) => $item->inputAnalisValue('fp', '-'))
            ->addColumn('note', fn ($item) => $item->inputAnalisValue('note', $item->inputAnalisValue('keterangan')))
            ->addColumn('notes_reject', fn ($item) => $item->inputAnalisValue('notes_reject_retest', '-'))
            ->addColumn('approved_at', fn ($item) => $item->approved_atasan_at)
            ->addColumn('approved_by', fn ($item) => $item->approved_atasan_by)
            ->addColumn('order_detail', function ($item) {
                return [
                    'tanggal_terima' => $item->worksheet_od_tanggal_terima,
                    'kategori_3' => $item->worksheet_od_kategori_3,
                    'tanggal_sampling' => $item->worksheet_od_tanggal_sampling,
                ];
            })
            ->addColumn('ws_value', function ($item) {
                return [
                    'hasil' => $item->hasil_analisa,
                    'hasil_2' => $item->inputAnalisValue('hasil_2'),
                ];
            });

        foreach (self::MEASUREMENT_INPUT_KEYS as $key) {
            $response->addColumn($key, fn ($item) => $item->inputAnalisValue($key, '-'));
        }

        $response
            ->filterColumn('kode_analisa', function ($query, $keyword) use ($kodeSql, $kodeBindings) {
                $query->whereRaw($kodeSql . ' like ?', array_merge($kodeBindings, ["%{$keyword}%"]));
            })
            ->orderColumn('kode_analisa', $kodeSql . ' $1', $kodeBindings)
            ->filterColumn('tanggal_terima', function ($query, $keyword) use ($filterDate, $table) {
                $this->filterLatestOrderDetail($query, $table, 'tanggal_terima', $keyword, $filterDate);
            })
            ->filterColumn('tanggal_sampling', function ($query, $keyword) use ($filterDate, $table) {
                $this->filterLatestOrderDetail($query, $table, 'tanggal_sampling', $keyword, $filterDate);
            })
            ->filterColumn('created_at', function ($query, $keyword) use ($filterDate, $table) {
                $filterDate($query, "$table.created_at", $keyword);
            })
            ->filterColumn('approved_at', function ($query, $keyword) use ($filterDate, $table) {
                $filterDate($query, "$table.approved_atasan_at", $keyword);
            })
            ->orderColumn('tanggal_terima', function ($query, $direction) use ($table) {
                $query->orderBy($this->orderDetailColumnSubquery('tanggal_terima', $table), $direction);
            })
            ->orderColumn('tanggal_sampling', function ($query, $direction) use ($table) {
                $query->orderBy($this->orderDetailColumnSubquery('tanggal_sampling', $table), $direction);
            })
            ->orderColumn('kategori_3', function ($query, $direction) use ($table) {
                $query->orderBy($this->orderDetailColumnSubquery('kategori_3', $table), $direction);
            })
            ->orderColumn('hasil', function ($query, $direction) use ($table) {
                $query->orderBy("$table.hasil_analisa", $direction);
            })
            ->orderColumn('hasil_2', function ($query, $direction) use ($table) {
                $query->orderByRaw("JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.hasil_2')) $direction");
            })
            ->filterColumn('hasil_2', function ($query, $keyword) use ($table) {
                $query->whereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.hasil_2')) like ?",
                    ["%{$keyword}%"]
                );
            })
            ->filterColumn('kategori_3', function ($query, $keyword) use ($table) {
                $sub = $this->orderDetailColumnSubquery('kategori_3', $table);
                $query->whereRaw(
                    '(' . $sub->toSql() . ') like ?',
                    array_merge($sub->getBindings(), ["%{$keyword}%"])
                );
            })
            ->filterColumn('hasil', function ($query, $keyword) use ($table) {
                $query->where("$table.hasil_analisa", 'like', "%{$keyword}%");
            })
            ->filterColumn('ws_value.hasil', function ($query, $keyword) use ($table) {
                $query->where("$table.hasil_analisa", 'like', "%{$keyword}%");
            })
            ->filter(function ($query) use ($request, $table) {
                foreach ($request->input('columns', []) as $column) {
                    $columnName = ($column['name'] ?? '') ?: ($column['data'] ?? '');
                    $searchValue = $column['search']['value'] ?? '';
                    if ($searchValue === '') {
                        continue;
                    }
                    if (in_array($columnName, ['no_sampel', 'jenis_pengujian', 'created_by', 'approved_by'], true)) {
                        $query->where("$table.$columnName", 'like', "%{$searchValue}%");
                    }
                    if ($columnName === 'parameter') {
                        $query->where("$table.nama_parameter", 'like', "%{$searchValue}%");
                    }
                    if ($columnName === 'note') {
                        $query->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.note')) like ?",
                            ["%{$searchValue}%"]
                        );
                    }
                }
            });

        foreach ([
            'worksheet_od_tanggal_terima',
            'worksheet_od_kategori_3',
            'worksheet_od_tanggal_sampling',
            'data_kode_analisa',
        ] as $hide) {
            $response->removeColumn($hide);
        }

        if ($pendingCount !== null) {
            $response->with('tab_counts', ['pending' => $pendingCount]);
        }

        return $response->make(true);
    }

    private function applyWorksheetListEagerLoad($query, string $table): void
    {
        $kodeIdSub = DB::table('data_kode_analisa')
            ->select('id')
            ->whereColumn('data_kode_analisa.no_sampel', "$table.no_sampel")
            ->whereColumn('data_kode_analisa.nama_parameter', "$table.nama_parameter")
            ->orderBy('data_kode_analisa.id')
            ->limit(1);

        $query->select([
            "$table.id",
            "$table.no_sampel",
            "$table.nama_parameter",
            "$table.jenis_pengujian",
            "$table.input_analis",
            "$table.hasil_analisa",
            "$table.created_by",
            "$table.created_at",
            "$table.approved_atasan_at",
            "$table.approved_atasan_by",
            "$table.kode_analisa",
            "$table.id_stp",
            "$table.is_active",
        ]);

        $query->addSelect(['id_data_kode_analisa' => $kodeIdSub]);

        foreach (['tanggal_terima', 'kategori_3', 'tanggal_sampling'] as $column) {
            $query->addSelect([
                "worksheet_od_{$column}" => $this->orderDetailColumnSubquery($column, $table),
            ]);
        }

        $query->with('dataKodeAnalisa:id,kode_analisa,no_urut');
    }

    private function orderDetailColumnSubquery(string $column, string $hasilTable)
    {
        return DB::table('order_detail')
            ->select("order_detail.$column")
            ->whereColumn('order_detail.no_sampel', "$hasilTable.no_sampel")
            ->orderByDesc('order_detail.id')
            ->limit(1);
    }

    private function filterLatestOrderDetail($query, string $table, string $column, string $keyword, \Closure $filterDate): void
    {
        $sub = $this->orderDetailColumnSubquery($column, $table);
        $subSql = '(' . $sub->toSql() . ')';
        $subBindings = $sub->getBindings();

        if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/D', $keyword, $parts)
            && checkdate((int) $parts[2], (int) ($parts[3] ?? 1), (int) $parts[1])) {
            $from = Carbon::createFromDate((int) $parts[1], (int) $parts[2], (int) ($parts[3] ?? 1))->startOfDay();
            $to = isset($parts[3]) ? $from->copy()->addDay() : $from->copy()->addMonth();
            $query->whereRaw($subSql . ' >= ?', array_merge($subBindings, [$from->toDateString()]))
                ->whereRaw($subSql . ' < ?', array_merge($subBindings, [$to->toDateString()]));
        } else {
            $query->whereRaw($subSql . ' like ?', array_merge($subBindings, ["%{$keyword}%"]));
        }
    }
}