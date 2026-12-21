<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\AnalisParameter;
use App\Models\DataKodeAnalisa;
use App\Models\HasilAnalisaAir;
use App\Models\ParameterTotal;
use App\Models\TemplateStp;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Yajra\Datatables\Datatables;

class TotalAirController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | KODE LAMA — colorimetri / gravimetri / titrimetri + WorksheetAirIndex
    | (dinonaktifkan; kiblat jika perlu dibandingkan)
    |--------------------------------------------------------------------------
    |
    | use App\Services\WorksheetAirIndex;
    | use App\Models\Colorimetri;
    | use App\Models\Gravimetri;
    | use App\Models\Titrimetri;
    | use App\Models\WsValueAir;
    |
    | public function index(Request $request)
    | {
    |     return WorksheetAirIndex::make($request, new Colorimetri());
    | }
    |
    | showDetail / approve / delete sebelumnya baca & update header worksheet
    | (Colorimetri / Gravimetri / Titrimetri) + ws_value_air.
    |
    |--------------------------------------------------------------------------
    */

    // --- KODE BARU: acuan hasil_analisa_air (id_stp induk = 76) ---

    private const DEFAULT_STP_PARAMETER_TOTAL = 76;

    private const COLORIMETRI_STP_NAMES = [
        'MIKROBIOLOGI',
        'ICP',
        'DIRECT READING',
        'COLORIMETRI',
        'SPEKTROFOTOMETER UV-VIS',
        'MERCURY ANALYZER',
    ];

    public function index(Request $request)
    {
        return $this->datatableHasilAnalisaAir($request);
    }

    public function showDetail(Request $request)
    {
        $parent = ParameterTotal::where('parameter_name', $request->parameter)->where('is_active', 1)->first();
        if (!$parent) {
            return response()->json(['data' => []], 200);
        }

        $children = json_decode($parent->id_child, true) ?: [];
        $analisParameter = AnalisParameter::whereIn('parameter_id', $children)
            ->get()
            ->map(function ($item) use ($request) {
                $stp = TemplateStp::where('id', $item->id_stp)->where('is_active', 1)->first();
                if (!$stp || (int) $stp->category_id !== 1) {
                    return null;
                }

                $template = $this->resolveDetailTemplate($stp->name);
                if ($template === null) {
                    return null;
                }

                $hasil = $this->findChildHasilAnalisa(
                    $request->no_sampel,
                    $item->parameter_name,
                    $item->id_stp
                );

                if (!$hasil) {
                    return null;
                }

                return $this->detailPayloadFromHasil($hasil, $template);
            });

        return response()->json([
            'data' => array_values(array_filter($analisParameter->all())),
        ], 200);
    }

    public function approve(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = HasilAnalisaAir::where('id', $request->id)->where('is_active', true)->first();
            if (!$data) {
                return response()->json([
                    'message' => 'Data tidak ditemukan',
                ], 404);
            }

            $data->is_approved = true;
            $data->approved_atasan_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->approved_atasan_by = $this->karyawan;
            $data->save();

            DB::commit();

            return response()->json([
                'message' => 'Successfully Approved',
                'data' => $data,
            ], 200);
        } catch (\Exception $th) {
            DB::rollBack();

            return response()->json([
                'data' => $th,
            ], 500);
        }
    }

    public function delete(Request $request)
    {
        DB::beginTransaction();
        try {
            $parent = HasilAnalisaAir::where('id', $request->id)->first();
            if (!$parent) {
                return response()->json([
                    'message' => 'Data tidak ditemukan',
                ], 404);
            }

            $now = Carbon::now()->format('Y-m-d H:i:s');
            $note = $request->filled('note') ? $request->note : null;

            $input = is_array($parent->input_analis) ? $parent->input_analis : [];
            if ($note !== null) {
                $input['notes_reject_retest'] = $note;
            }
            $input['is_retest'] = true;

            $parent->is_active = false;
            $parent->is_retest = 1;
            $parent->notes_reject = $note;
            $parent->notes_reject_retest = $note;
            $parent->rejected_by = $this->karyawan;
            $parent->rejected_at = $now;
            $parent->deleted_by = $this->karyawan;
            $parent->deleted_at = $now;
            $parent->input_analis = $input;
            $parent->updated_by = $this->karyawan;
            $parent->updated_at = $now;
            $parent->save();

            $parameterTotal = ParameterTotal::where('parameter_name', $parent->nama_parameter)
                ->where('is_active', 1)
                ->first();

            if ($parameterTotal) {
                $children = json_decode($parameterTotal->id_child, true) ?: [];
                foreach ($children as $childId) {
                    $analisParameter = AnalisParameter::where('parameter_id', $childId)->first();
                    if (!$analisParameter) {
                        continue;
                    }

                    HasilAnalisaAir::query()
                        ->where('no_sampel', $parent->no_sampel)
                        ->where('nama_parameter', $analisParameter->parameter_name)
                        ->where('id_stp', $analisParameter->id_stp)
                        ->where('is_active', true)
                        ->where('is_total', true)
                        ->update([
                            'is_active' => false,
                            'deleted_by' => $this->karyawan,
                            'deleted_at' => $now,
                            'updated_by' => $this->karyawan,
                            'updated_at' => $now,
                        ]);
                }
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'success' => true,
                'message' => 'Successfully Deleted',
                'data' => $parent,
            ], 200);
        } catch (\Exception $th) {
            DB::rollBack();

            return response()->json([
                'data' => $th,
            ], 500);
        }
    }

    private function resolveDetailTemplate(?string $stpName): ?string
    {
        if ($stpName === 'GRAVIMETRI') {
            return 'gravimetri';
        }
        if ($stpName === 'TITRIMETRI') {
            return 'titrimetri';
        }
        if (in_array($stpName, self::COLORIMETRI_STP_NAMES, true)) {
            return 'colorimetri';
        }

        return null;
    }

    /**
     * Cari baris anak di hasil_analisa_air.
     * Prioritas: is_total=1 + id_stp → aktif + id_stp → aktif (tanpa id_stp).
     * Banyak data sync hanya tersimpan sebagai sample (is_total=0), jadi filter ketat
     * membuat modal hanya terisi sebagian.
     */
    private function findChildHasilAnalisa(string $noSampel, string $parameterName, $idStp): ?HasilAnalisaAir
    {
        $base = HasilAnalisaAir::query()
            ->where('no_sampel', $noSampel)
            ->where('nama_parameter', $parameterName)
            ->where('is_active', true);

        $asTotal = (clone $base)
            ->where('id_stp', $idStp)
            ->where(function ($query) {
                $query->where('is_total', true)
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(input_analis, '$.is_total')) in ('true','1')");
            })
            ->orderByDesc('id')
            ->first();
        if ($asTotal) {
            return $asTotal;
        }

        $byStp = (clone $base)
            ->where('id_stp', $idStp)
            ->orderByDesc('id')
            ->first();
        if ($byStp) {
            return $byStp;
        }

        return (clone $base)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Bentuk payload anak agar ModalDetail tetap membaca field yang sama
     * (parameter, fp/hp/bk_*, ws_value.hasil, note, template).
     */
    private function detailPayloadFromHasil(HasilAnalisaAir $hasil, string $template): object
    {
        $input = is_array($hasil->input_analis) ? $hasil->input_analis : [];
        $val = function (string $key, ?string $alias = null) use ($input) {
            if (array_key_exists($key, $input) && $input[$key] !== null && $input[$key] !== '') {
                return $input[$key];
            }
            if ($alias !== null && array_key_exists($alias, $input) && $input[$alias] !== null && $input[$alias] !== '') {
                return $input[$alias];
            }

            return null;
        };

        $row = [
            'parameter' => $hasil->nama_parameter,
            'fp' => $val('fp'),
            'hp' => $val('hp'),
            'note' => $val('note', 'keterangan'),
            'template' => $template,
            'ws_value' => [
                'hasil' => $hasil->hasil_analisa,
            ],
        ];

        if ($template === 'gravimetri') {
            $row['bk_1'] = $val('bk_1', 'bk1');
            $row['bk_2'] = $val('bk_2', 'bk2');
            $row['bki_1'] = $val('bki_1', 'bki1');
            $row['bki_2'] = $val('bki_2', 'bki2');
            $row['vs'] = $val('vs');
        }

        if ($template === 'titrimetri') {
            $row['vmb'] = $val('vmb');
            $row['vms'] = $val('vms');
            $row['vs'] = $val('vs');
            $row['vtb'] = $val('vtb');
            $row['vts'] = $val('vts');
        }

        return (object) $row;
    }

    private function datatableHasilAnalisaAir(Request $request)
    {
        $table = 'hasil_analisa_air';
        $stpId = (int) ($request->input('template_stp') ?: self::DEFAULT_STP_PARAMETER_TOTAL);
        $approvedTab = filter_var($request->input('approve'), FILTER_VALIDATE_BOOLEAN);

        $year = filter_var($request->input('year'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1900, 'max_range' => 9998],
        ]) ?: Carbon::now('Asia/Jakarta')->year;

        // Daftar induk STP 76 — baris anak (is_total = 1) tidak masuk list utama.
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
            ->addColumn('note', fn ($item) => $item->inputAnalisValue('note', $item->inputAnalisValue('keterangan')))
            ->addColumn('notes_reject', fn ($item) => $item->notes_reject
                ?: $item->inputAnalisValue('notes_reject_retest', $item->notes_reject_retest))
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
                        $query->whereRaw(
                            "JSON_UNQUOTE(JSON_EXTRACT($table.input_analis, '$.note')) like ?",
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
}
