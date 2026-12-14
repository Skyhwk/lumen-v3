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

class MikrobiologiController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | KODE LAMA — colorimetri + ws_value_air + WorksheetAirIndex (dinonaktifkan)
    |--------------------------------------------------------------------------
    |
    | use App\Models\{ Colorimetri, WsValueAir };
    | use App\Services\WorksheetAirIndex;
    |
    | public function index(Request $request)
    | {
    |     return WorksheetAirIndex::make($request, new Colorimetri(), function ($row) {
    |         $hasil = $row->ws_value->hasil ?? null;
    |
    |         if (is_string($hasil)) {
    |             $decoded = json_decode($hasil, true);
    |             if (is_array($decoded)) {
    |                 return $decoded;
    |             }
    |         }
    |
    |         return $hasil;
    |     });
    | }
    |
    | public function approveData(Request $request)
    | {
    |     DB::beginTransaction();
    |     try {
    |         $data = Colorimetri::where('id', $request->id)->where('is_active', true)->first();
    |         if ($data->is_approved == 1) {
    |             return response()->json([
    |                 'status' => false,
    |                 'message' => 'Data microbiologi no sample ' . $data->no_sampel . ' sudah di approve'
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
    |             'message' => 'Data microbiologi no sample ' . $data->no_sampel . ' berhasil di approve'
    |         ], 200);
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
    |         $data = Colorimetri::where('id', $request->id)->first();
    |         $data->is_active = false;
    |         $data->deleted_at = Carbon::now()->format('Y-m-d H:i:s');
    |         $data->deleted_by = $this->karyawan;
    |         $data->is_retest = 1;
    |         $data->notes_reject_retest  = $request->note;
    |         $data->save();
    |
    |         $ws_value = WsValueAir::where('id_colorimetri', $request->id)->where('is_active', true)->first();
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
    |             'message' => 'Data colorimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!'
    |         ], 200);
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

    private const DEFAULT_STP_MIKROBIOLOGI = 2;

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
                    'message' => 'Data microbiologi no sample ' . $data->no_sampel . ' sudah di approve',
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
                'message' => 'Data microbiologi no sample ' . $data->no_sampel . ' berhasil di approve',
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
                'message' => 'Data microbiologi no sample ' . $data->no_sampel . ' berhasil dihapus .!',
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
        $stpId = (int) ($request->input('template_stp') ?: self::DEFAULT_STP_MIKROBIOLOGI);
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
            ->addColumn('hp', fn ($item) => $item->inputAnalisValue('hp', '-'))
            ->addColumn('fp', fn ($item) => $item->inputAnalisValue('fp', '-'))
            ->addColumn('note', fn ($item) => $item->inputAnalisValue('note', $item->inputAnalisValue('keterangan')))
            ->addColumn('notes_reject', fn ($item) => $item->inputAnalisValue('notes_reject_retest', $item->notes_reject))
            ->addColumn('approved_at', fn ($item) => $item->approved_atasan_at)
            ->addColumn('approved_by', fn ($item) => $item->approved_atasan_by)
            ->addColumn('is_approved', fn ($item) => $item->approved_atasan_at !== null ? 1 : 0)
            ->addColumn('hasil', fn ($item) => $this->formatHasilMikrobiologi($item))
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
            ->filterColumn('hp', function ($query, $keyword) use ($table) {
                $query->whereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.hp')) like ?",
                    ["%{$keyword}%"]
                );
            })
            ->filterColumn('fp', function ($query, $keyword) use ($table) {
                $query->whereRaw(
                    "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.fp')) like ?",
                    ["%{$keyword}%"]
                );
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
                        $query->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.note')) like ?",
                            ["%{$searchValue}%"]
                        );
                    }
                    if ($columnName === 'hp') {
                        $query->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.hp')) like ?",
                            ["%{$searchValue}%"]
                        );
                    }
                    if ($columnName === 'fp') {
                        $query->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.fp')) like ?",
                            ["%{$searchValue}%"]
                        );
                    }
                }
            });

        if ($request->boolean('include_tab_counts')) {
            $response->with('tab_counts', [
                'pending' => (clone $base)->worksheetApproved(false)->count(),
            ]);
        }

        return $response->make(true);
    }

    /**
     * Format kolom hasil untuk FE Mikrobiologi:
     * - teks/angka biasa → string
     * - Endotoksin (JSON) → object { sensitivitas_reagen, hasil_pengujian, hasil_uji_control }
     */
    private function formatHasilMikrobiologi(HasilAnalisaAir $item)
    {
        $raw = $item->hasil_analisa;
        $decoded = null;

        if (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $json = json_decode($raw, true);
            if (is_array($json)) {
                $decoded = $json;
            }
        }

        $isEndotoksin = stripos((string) $item->nama_parameter, 'endotoksin') !== false;

        if (is_array($decoded) && $this->hasEndotoksinKeys($decoded)) {
            return [
                'sensitivitas_reagen' => $decoded['sensitivitas_reagen'] ?? null,
                'hasil_pengujian' => $decoded['hasil_pengujian'] ?? null,
                'hasil_uji_control' => $decoded['hasil_uji_control'] ?? null,
            ];
        }

        if ($isEndotoksin) {
            $fromInput = $this->endotoksinFromInput($item);
            if ($fromInput !== null) {
                return $fromInput;
            }
        }

        if (is_array($decoded)) {
            return $decoded;
        }

        return $raw;
    }

    private function hasEndotoksinKeys(array $data): bool
    {
        return array_key_exists('sensitivitas_reagen', $data)
            || array_key_exists('hasil_pengujian', $data)
            || array_key_exists('hasil_uji_control', $data);
    }

    private function endotoksinFromInput(HasilAnalisaAir $item): ?array
    {
        $sr = $item->inputAnalisValue('sensitivitas_reagen', $item->inputAnalisValue('sr'));
        $hp = $item->inputAnalisValue('hasil_pengujian', $item->inputAnalisValue('hp'));
        $control = $item->inputAnalisValue('hasil_uji_control', $item->inputAnalisValue('control'));

        if ($sr === null && $hp === null && $control === null) {
            return null;
        }

        return [
            'sensitivitas_reagen' => $sr,
            'hasil_pengujian' => $hp,
            'hasil_uji_control' => $control,
        ];
    }
}
