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

class GravimetriController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | KODE LAMA — gravimetri + ws_value_air + WorksheetAirIndex (dinonaktifkan)
    |--------------------------------------------------------------------------
    |
    | use App\Models\Gravimetri;
    | use App\Models\WsValueAir;
    | use App\Services\WorksheetAirIndex;
    |
    | public function index(Request $request)
    | {
    |     return WorksheetAirIndex::make($request, new Gravimetri());
    | }
    |
    | public function approveData(Request $request)
    | {
    |     DB::beginTransaction();
    |     try {
    |         $data = Gravimetri::where('id', $request->id)->where('is_active', true)->first();
    |         if ($data->is_approved == 1) {
    |             return response()->json([
    |                 'status' => false,
    |                 'message' => 'Data Gravimetri no sample ' . $data->no_sampel . ' sudah di approve'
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
    |             'message' => 'Data gravimetri no sample ' . $data->no_sampel . ' berhasil di approve'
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
    |         $data = Gravimetri::where('id', $request->id)->first();
    |         $data->is_active = false;
    |         $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
    |         $data->deleted_by = $this->karyawan;
    |         $data->is_retest = 1;
    |         $data->notes_reject_retest = $request->note;
    |         $data->save();
    |
    |         $ws_value = WsValueAir::where('id_gravimetri', $request->id)->where('is_active', true)->first();
    |         if ($ws_value) {
    |             $ws_value->is_active = false;
    |             $ws_value->save();
    |         }
    |
    |         DB::commit();
    |
    |         return response()->json([
    |             'status' => true,
    |             'success' => true,
    |             'message' => 'Data gravimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!'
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

    // --- KODE BARU: satu tabel hasil_analisa_air (tanpa WorksheetAirIndex) ---

    private const DEFAULT_STP_GRAVIMETRI = 3;

    /** Key JSON input_analis → alias yang didukung (berat isi: bki1|bki_1, bki2|bki_2). */
    private const INPUT_FIELD_ALIASES = [
        'bk_1' => ['bk_1', 'bk1'],
        'bk_2' => ['bk_2', 'bk2'],
        'bki_1' => ['bki_1', 'bki1'],
        'bki_2' => ['bki_2', 'bki2'],
        'vs' => ['vs'],
        'fp' => ['fp'],
        'note' => ['note', 'keterangan'],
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
                    'message' => 'Data Gravimetri no sample ' . $data->no_sampel . ' sudah di approve',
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
                'message' => 'Data gravimetri no sample ' . $data->no_sampel . ' berhasil di approve',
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

            $now = Carbon::now()->format('Y-m-d H:i:s');
            $note = $request->filled('note') ? $request->note : null;

            $input = is_array($data->input_analis) ? $data->input_analis : [];
            if ($note !== null) {
                $input['notes_reject_retest'] = $note;
            }
            $input['is_retest'] = true;

            $data->is_active = false;
            $data->is_retest = 1;
            $data->notes_reject = $note;
            $data->notes_reject_retest = $note;
            $data->rejected_by = $this->karyawan;
            $data->rejected_at = $now;
            $data->deleted_by = $this->karyawan;
            $data->deleted_at = $now;
            $data->input_analis = $input;
            $data->updated_by = $this->karyawan;
            $data->updated_at = $now;
            $data->save();

            DB::commit();

            return response()->json([
                'status' => true,
                'success' => true,
                'message' => 'Data gravimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!',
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
        $stpId = (int) ($request->input('template_stp') ?: self::DEFAULT_STP_GRAVIMETRI);
        $approvedTab = filter_var($request->input('approve'), FILTER_VALIDATE_BOOLEAN);

        $year = filter_var($request->input('year'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1900, 'max_range' => 9998],
        ]) ?: Carbon::now('Asia/Jakarta')->year;

        $base = HasilAnalisaAir::query()
            ->where("$table.is_active", true)
            ->where(function ($query) use ($table) {
                $query->where("$table.is_total", false)
                    ->orWhereNull("$table.is_total");
            })
            ->forStp($stpId)
            ->where("$table.created_at", '>=', "$year-01-01")
            ->where("$table.created_at", '<', ($year + 1) . '-01-01');

        $data = (clone $base)
            ->worksheetApproved($approvedTab)
            ->with(['order_detail', 'dataKodeAnalisa']);

        if (!$request->input('order')) {
            $receiptDateSub = DB::table('order_detail')
                ->select('tanggal_terima')
                ->whereColumn('order_detail.no_sampel', "$table.no_sampel")
                ->orderByDesc('order_detail.id')
                ->limit(1);
            $data->orderByDesc($receiptDateSub);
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
            ->addColumn('kode_analisa', fn ($item) => $item->kodeAnalisaLabel())
            ->addColumn('parameter', fn ($item) => $item->nama_parameter)
            ->addColumn('bk_1', fn ($item) => $this->inputField($item, 'bk_1'))
            ->addColumn('bk_2', fn ($item) => $this->inputField($item, 'bk_2'))
            ->addColumn('bki_1', fn ($item) => $this->inputField($item, 'bki_1'))
            ->addColumn('bki_2', fn ($item) => $this->inputField($item, 'bki_2'))
            ->addColumn('vs', fn ($item) => $this->inputField($item, 'vs'))
            ->addColumn('fp', fn ($item) => $this->inputField($item, 'fp'))
            ->addColumn('note', fn ($item) => $this->inputField($item, 'note'))
            ->addColumn('notes_reject', fn ($item) => $item->inputAnalisValue('notes_reject_retest', $item->notes_reject))
            ->addColumn('approved_at', fn ($item) => $item->approved_atasan_at)
            ->addColumn('approved_by', fn ($item) => $item->approved_atasan_by)
            ->addColumn('is_approved', fn ($item) => $item->approved_atasan_at !== null ? 1 : 0)
            ->addColumn('ws_value', function ($item) {
                return [
                    'hasil' => $item->hasil_analisa,
                ];
            })
            ->filterColumn('kode_analisa', function ($query, $keyword) use ($kodeSql, $kodeBindings) {
                $query->whereRaw($kodeSql . ' like ?', array_merge($kodeBindings, ["%{$keyword}%"]));
            })
            ->orderColumn('kode_analisa', $kodeSql . ' $1', $kodeBindings)
            ->filterColumn('tanggal_terima', function ($query, $keyword) use ($filterDate) {
                $query->whereHas('order_detail', function ($q) use ($keyword, $filterDate) {
                    $filterDate($q, 'order_detail.tanggal_terima', $keyword);
                });
            })
            ->filterColumn('tanggal_sampling', function ($query, $keyword) use ($filterDate) {
                $query->whereHas('order_detail', function ($q) use ($keyword, $filterDate) {
                    $filterDate($q, 'order_detail.tanggal_sampling', $keyword);
                });
            })
            ->filterColumn('created_at', function ($query, $keyword) use ($filterDate, $table) {
                $filterDate($query, "$table.created_at", $keyword);
            })
            ->filterColumn('approved_at', function ($query, $keyword) use ($filterDate, $table) {
                $filterDate($query, "$table.approved_atasan_at", $keyword);
            })
            ->orderColumn('tanggal_terima', function ($query, $direction) use ($table) {
                $sub = DB::table('order_detail')
                    ->select('tanggal_terima')
                    ->whereColumn('order_detail.no_sampel', "$table.no_sampel")
                    ->orderByDesc('order_detail.id')
                    ->limit(1);
                $query->orderBy($sub, $direction);
            })
            ->orderColumn('tanggal_sampling', function ($query, $direction) use ($table) {
                $sub = DB::table('order_detail')
                    ->select('tanggal_sampling')
                    ->whereColumn('order_detail.no_sampel', "$table.no_sampel")
                    ->orderByDesc('order_detail.id')
                    ->limit(1);
                $query->orderBy($sub, $direction);
            })
            ->orderColumn('kategori_3', function ($query, $direction) use ($table) {
                $sub = DB::table('order_detail')
                    ->select('kategori_3')
                    ->whereColumn('order_detail.no_sampel', "$table.no_sampel")
                    ->orderByDesc('order_detail.id')
                    ->limit(1);
                $query->orderBy($sub, $direction);
            })
            ->orderColumn('hasil', function ($query, $direction) use ($table) {
                $query->orderBy("$table.hasil_analisa", $direction);
            })
            ->filterColumn('kategori_3', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($q) use ($keyword) {
                    $q->where('kategori_3', 'like', "%{$keyword}%");
                });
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
                    if (in_array($columnName, ['no_sampel', 'jenis_pengujian', 'created_by'], true)) {
                        $query->where("$table.$columnName", 'like', "%{$searchValue}%");
                    }
                    if ($columnName === 'approved_by') {
                        $query->where("$table.approved_atasan_by", 'like', "%{$searchValue}%");
                    }
                    if ($columnName === 'parameter') {
                        $query->where("$table.nama_parameter", 'like', "%{$searchValue}%");
                    }
                    if ($columnName === 'note') {
                        $this->filterInputJsonAliases($query, $table, 'note', $searchValue);
                    }
                    if (isset(self::INPUT_FIELD_ALIASES[$columnName]) && $columnName !== 'note') {
                        $this->filterInputJsonAliases($query, $table, $columnName, $searchValue);
                    }
                }
            });

        foreach (['bk_1', 'bk_2', 'bki_1', 'bki_2', 'vs', 'fp'] as $field) {
            $response->orderColumn($field, function ($query, $direction) use ($table, $field) {
                $expr = $this->jsonCoalesceExpression($table, $field);
                $query->orderByRaw("$expr $direction");
            });
        }

        if ($request->boolean('include_tab_counts')) {
            $response->with('tab_counts', [
                'pending' => (clone $base)->worksheetApproved(false)->count(),
            ]);
        }

        return $response->make(true);
    }

    private function inputField(HasilAnalisaAir $item, string $field, $default = '-')
    {
        $aliases = self::INPUT_FIELD_ALIASES[$field] ?? [$field];
        foreach ($aliases as $key) {
            $value = $item->inputAnalisValue($key);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return $default;
    }

    private function filterInputJsonAliases($query, string $table, string $field, string $keyword): void
    {
        $aliases = self::INPUT_FIELD_ALIASES[$field] ?? [$field];
        $query->where(function ($inner) use ($table, $aliases, $keyword) {
            foreach ($aliases as $alias) {
                $inner->orWhereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.$alias')) like ?",
                    ["%{$keyword}%"]
                );
            }
        });
    }

    private function jsonCoalesceExpression(string $table, string $field): string
    {
        $aliases = self::INPUT_FIELD_ALIASES[$field] ?? [$field];
        $parts = array_map(
            fn ($alias) => "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.$alias'))",
            $aliases
        );

        return count($parts) === 1 ? $parts[0] : 'COALESCE(' . implode(', ', $parts) . ')';
    }
}
