<?php

namespace App\Http\Controllers\api;

use App\Models\LingkunganHeader;
use App\Models\DebuPersonalHeader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Http\Controllers\Controller;
use App\Services\ApproveAnalystService;
use App\Models\DustFallHeader;
use Carbon\Carbon;

class GravimetriUdaraController extends Controller
{
    private const HEADER_TABLES = [
        'lingkungan' => 'lingkungan_header',
        'debu' => 'debu_personal_header',
        'dustfall' => 'dustfall_header',
    ];

    private const LIST_COLUMNS = [
        'id',
        'no_sampel',
        'parameter',
        'note',
        'notes_reject',
        'created_by',
        'created_at',
        'tanggal_sampling',
        'tanggal_terima',
        'approved_at',
        'approved_by',
    ];

    private const SORT_COLUMNS = [
        'no_sampel' => 'no_sampel',
        'parameter' => 'parameter',
        'kategori_3' => 'kategori_3',
        'order_detail.kategori_3' => 'kategori_3',
        'created_by' => 'created_by',
        'created_at' => 'created_at',
        'tanggal_terima' => 'tanggal_terima',
        'tanggal_sampling' => 'tanggal_sampling',
        'approved_at' => 'approved_at',
        'approved_by' => 'approved_by',
        'note' => 'note',
        'notes_reject' => 'notes_reject',
    ];

    public function index(Request $request)
    {
        $query = $this->listQuery($request->input('approve'), $request->input('template_stp'));
        $recordsTotal = $this->countOuter($query);

        $filtered = clone $query;
        $recordsFiltered = $this->applyListSearch($filtered, $request)
            ? $this->countOuter($filtered)
            : $recordsTotal;
        $this->applyListOrder($filtered, $request);

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 10);
        if ($length > 0) {
            $filtered->offset($start)->limit($length);
        }

        $rows = $filtered->get();
        $orderDetails = $this->orderDetailMap($rows->pluck('no_sampel'));

        $data = $rows->map(function ($row) use ($orderDetails) {
            $od = $orderDetails->get($row->no_sampel);

            return [
                'id' => $row->id,
                'sumber' => $row->sumber,
                'no_sampel' => $row->no_sampel,
                'parameter' => $row->parameter,
                'note' => $row->note,
                'notes_reject' => $row->notes_reject,
                'created_by' => $row->created_by,
                'created_at' => $row->created_at,
                'tanggal_sampling' => $row->tanggal_sampling,
                'tanggal_terima' => $row->tanggal_terima,
                'approved_at' => $row->approved_at,
                'approved_by' => $row->approved_by,
                'order_detail' => [
                    'kategori_3' => $od->kategori_3 ?? null,
                    'tanggal_sampling' => $od->tanggal_sampling ?? $row->tanggal_sampling,
                    'tanggal_terima' => $od->tanggal_terima ?? $row->tanggal_terima,
                ],
            ];
        })->values();

        return response()->json([
            'draw' => (int) $request->input('draw', 0),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function detail(Request $request)
    {
        $header = $this->findHeader($request);
        if (!$header) {
            return response()->json([
                'status' => false,
                'message' => 'Data tidak ditemukan',
            ], 404);
        }

        $sumber = $this->sumberOf($header);
        $foreignKey = [
            'lingkungan' => 'id_lingkungan_header',
            'debu' => 'id_debu_personal_header',
            'dustfall' => 'id_dustfall_header',
        ][$sumber];

        $wsColumns = [
            'flow', 'durasi', 'tekanan_udara', 'suhu', 'Vu', 'Vs', 'Ta',
            'k_sample', 'k_blanko', 'Qs', 'w1', 'w2', 'b1', 'b2', 'Vstd',
        ];
        for ($i = 1; $i <= 17; $i++) {
            $wsColumns[] = 'hasil' . $i;
        }
        $wsExisting = $this->tableColumns('ws_value_udara');
        $wsColumns = array_values(array_filter($wsColumns, function ($column) use ($wsExisting) {
            return isset($wsExisting[$column]);
        }));

        $ws = null;
        if ($wsColumns) {
            $ws = DB::table('ws_value_udara')
                ->where($foreignKey, $header->id)
                ->where(function ($query) {
                    $query->where('is_active', 1)->orWhereNull('is_active');
                })
                ->orderByDesc('id')
                ->first($wsColumns);
        }

        $wsUdara = null;
        if ($ws) {
            $wsUdara = (array) $ws;
            $wsUdara['tekanan_u'] = $wsUdara['tekanan_udara'] ?? null;
        }

        return response()->json([
            'id' => $header->id,
            'sumber' => $sumber,
            'no_sampel' => $header->no_sampel,
            'parameter' => $header->parameter,
            'data_shift' => $this->decodeJson($header->data_shift ?? null),
            'data_pershift' => $this->decodeJson($header->data_pershift ?? null),
            'inputan_analis' => $this->decodeJson($header->inputan_analis ?? null),
            'ws_udara' => $wsUdara,
            'ws_value' => $wsUdara,
        ]);
    }

    public function approveData(Request $request){

        $data = $this->findHeader($request, true);
        if (!$data) {
            return response()->json([
                'status' => false,
                'message' => 'Data tidak ditemukan',
            ], 404);
        }
        if ((int) $data->is_approved === 1) {
            return response()->json([
                'status' => false,
                'message' => 'Data udara gravimetri no sample ' . $data->no_sampel . ' sudah di approve'
            ], 401);
        }

        DB::beginTransaction();
        try {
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
        $data = $this->findHeader($request);
        if (!$data) {
            return response()->json([
                'status' => false,
                'message' => 'Data tidak ditemukan',
            ], 404);
        }

        DB::beginTransaction();
        try {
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

    private function listQuery($approve, $template)
    {
        $union = null;
        foreach (self::HEADER_TABLES as $sumber => $table) {
            $branch = $this->headerListQuery($table, $sumber, $approve, $template);
            $union = $union ? $union->unionAll($branch) : $branch;
        }

        return DB::query()->fromSub($union, 'gravimetri');
    }

    private function headerListQuery(string $table, string $sumber, $approve, $template)
    {
        $columns = $this->tableColumns($table);
        $select = [];
        foreach (self::LIST_COLUMNS as $column) {
            $select[] = isset($columns[$column])
                ? 'h.' . $column
                : DB::raw('NULL as ' . $column);
        }
        $select[] = DB::raw("'" . $sumber . "' as sumber");

        return DB::table($table . ' as h')
            ->where('h.is_approved', $approve)
            ->where('h.is_active', 1)
            ->where('h.template_stp', $template)
            ->select($select);
    }

    private function tableColumns(string $table): array
    {
        static $cache = [];
        if (!isset($cache[$table])) {
            $cache[$table] = array_flip(Schema::getColumnListing($table));
        }

        return $cache[$table];
    }

    private function applyListSearch($query, Request $request): bool
    {
        $columns = $request->input('columns', []);
        if (!is_array($columns)) {
            return false;
        }

        $applied = false;
        foreach ($columns as $column) {
            $keyword = trim((string) ($column['search']['value'] ?? ''));
            if ($keyword === '') {
                continue;
            }
            if (($column['searchable'] ?? 'true') === 'false') {
                continue;
            }

            $applied = true;
            $name = $column['name'] ?: ($column['data'] ?? '');
            if ($name === 'kategori_3' || $name === 'order_detail.kategori_3') {
                $this->whereOrderDetailLike($query, 'kategori_3', $keyword);
                continue;
            }
            if ($name === 'tanggal_sampling') {
                $query->where(function ($inner) use ($keyword) {
                    $inner->where('tanggal_sampling', 'like', '%' . $keyword . '%');
                    $this->orWhereOrderDetailLike($inner, 'tanggal_sampling', $keyword);
                });
                continue;
            }
            if ($name === 'tanggal_terima') {
                $query->where(function ($inner) use ($keyword) {
                    $inner->where('tanggal_terima', 'like', '%' . $keyword . '%');
                    $this->orWhereOrderDetailLike($inner, 'tanggal_terima', $keyword);
                });
                continue;
            }

            $sqlColumn = self::SORT_COLUMNS[$name] ?? null;
            if ($sqlColumn && $sqlColumn !== 'kategori_3') {
                $query->where($sqlColumn, 'like', '%' . $keyword . '%');
            }
        }

        return $applied;
    }

    private function whereOrderDetailLike($query, string $column, string $keyword): void
    {
        $query->whereExists(function ($inner) use ($column, $keyword) {
            $inner->select(DB::raw(1))
                ->from('order_detail as od')
                ->whereColumn('od.no_sampel', 'gravimetri.no_sampel')
                ->where('od.is_active', 1)
                ->where('od.' . $column, 'like', '%' . $keyword . '%');
        });
    }

    private function orWhereOrderDetailLike($query, string $column, string $keyword): void
    {
        $query->orWhereExists(function ($inner) use ($column, $keyword) {
            $inner->select(DB::raw(1))
                ->from('order_detail as od')
                ->whereColumn('od.no_sampel', 'gravimetri.no_sampel')
                ->where('od.is_active', 1)
                ->where('od.' . $column, 'like', '%' . $keyword . '%');
        });
    }

    private function applyListOrder($query, Request $request): void
    {
        $orders = $request->input('order', []);
        $columns = $request->input('columns', []);
        $applied = false;

        if (is_array($orders) && is_array($columns)) {
            foreach ($orders as $order) {
                $index = $order['column'] ?? null;
                $column = is_array($columns[$index] ?? null) ? $columns[$index] : [];
                $name = $column['name'] ?? ($column['data'] ?? '');
                $sqlColumn = self::SORT_COLUMNS[$name] ?? null;
                if (!$sqlColumn) {
                    continue;
                }
                $dir = strtolower((string) ($order['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
                if ($sqlColumn === 'kategori_3') {
                    $query->orderByRaw(
                        '(SELECT od.kategori_3 FROM order_detail od WHERE od.no_sampel = gravimetri.no_sampel AND od.is_active = 1 ORDER BY od.id DESC LIMIT 1) ' . $dir
                    );
                    $applied = true;
                    continue;
                }
                if ($sqlColumn === 'tanggal_terima' || $sqlColumn === 'tanggal_sampling') {
                    $query->orderByRaw('CASE WHEN ' . $sqlColumn . ' IS NULL THEN 1 ELSE 0 END');
                }
                $query->orderBy($sqlColumn, $dir);
                $applied = true;
            }
        }

        if (!$applied) {
            $query->orderByRaw('CASE WHEN tanggal_terima IS NULL THEN 1 ELSE 0 END')
                ->orderBy('tanggal_terima', 'desc');
        }
    }

    private function countOuter($query): int
    {
        $row = DB::query()
            ->fromSub(clone $query, 'counted')
            ->selectRaw('COUNT(*) as aggregate')
            ->first();

        return (int) ($row->aggregate ?? 0);
    }

    private function orderDetailMap($noSampelList)
    {
        $nos = collect($noSampelList)
            ->filter(function ($value) {
                return $value !== null && $value !== '';
            })
            ->unique()
            ->values();

        if ($nos->isEmpty()) {
            return collect();
        }

        $latest = DB::table('order_detail')
            ->select('no_sampel', DB::raw('MAX(id) as id'))
            ->where('is_active', 1)
            ->whereIn('no_sampel', $nos->all())
            ->groupBy('no_sampel');

        return DB::table('order_detail as d')
            ->joinSub($latest, 'pick', function ($join) {
                $join->on('pick.id', '=', 'd.id');
            })
            ->get(['d.no_sampel', 'd.kategori_3', 'd.tanggal_sampling', 'd.tanggal_terima'])
            ->keyBy('no_sampel');
    }

    private function findHeader(Request $request, bool $skipApproved = false)
    {
        $id = $request->input('id');
        $sumber = $request->input('sumber');
        $models = [
            'lingkungan' => LingkunganHeader::class,
            'debu' => DebuPersonalHeader::class,
            'dustfall' => DustFallHeader::class,
        ];

        if (isset($models[$sumber])) {
            return $models[$sumber]::where('id', $id)->where('is_active', true)->first();
        }

        $data = null;
        foreach ($models as $class) {
            $found = $class::where('id', $id)->where('is_active', true)->first();
            if (!$found) {
                continue;
            }
            if ($skipApproved && (int) $found->is_approved === 1) {
                $data = $found;
                continue;
            }
            return $found;
        }

        return $data;
    }

    private function sumberOf($header): string
    {
        if ($header instanceof DebuPersonalHeader) {
            return 'debu';
        }
        if ($header instanceof DustFallHeader) {
            return 'dustfall';
        }

        return 'lingkungan';
    }

    private function decodeJson($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }
}
