<?php

namespace App\Http\Controllers\api;

use App\Helpers\HelperSatuan;
use App\Http\Controllers\Controller;
use App\Models\DataKodeAnalisa;
use App\Models\LingkunganHeader;
use App\Models\OrderDetail;
use App\Services\WorksheetUdaraIndex;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AutoCalculateController extends Controller
{
    private const TEMPLATE_STP_SPEKTRO = 13;

    public function index(Request $request)
    {
        $year = WorksheetUdaraIndex::year($request);
        $correctedIds = $this->correctedHeaderIds($year);
        $draw = (int) $request->input('draw', 1);
        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 10);
        if ($length < 1 || $length > 100) {
            $length = 10;
        }

        $query = LingkunganHeader::query()
            ->where('is_active', true)
            ->where('template_stp', self::TEMPLATE_STP_SPEKTRO)
            ->where('created_at', '>=', "$year-01-01")
            ->where('created_at', '<', ($year + 1) . '-01-01');

        if ($correctedIds === []) {
            $query->whereRaw('1 = 0');
        } else {
            $query->whereIn('id', $correctedIds);
        }

        $recordsTotal = $correctedIds === [] ? 0 : (clone $query)->count();
        $this->applyIndexSearch($query, $request);
        $recordsFiltered = (clone $query)->count();
        $this->applyIndexOrder($query, $request);

        $rows = $query->skip($start)->take($length)->get([
            'id',
            'no_sampel',
            'parameter',
            'note',
            'notes_reject',
            'created_by',
            'created_at',
            'approved_at',
            'approved_by',
            'tipe_koreksi',
            'input_koreksi',
            'is_approved',
        ]);

        $orderMap = $this->orderDetailMap($rows->pluck('no_sampel')->all());
        $kodeMap = $this->kodeAnalisaMap($rows);

        $data = $rows->map(function ($item) use ($orderMap, $kodeMap) {
            $order = $orderMap[$item->no_sampel] ?? null;
            $kodeKey = $item->no_sampel . '|' . $item->parameter;

            return [
                'id' => $item->id,
                'no_sampel' => $item->no_sampel,
                'parameter' => $item->parameter,
                'note' => $item->note,
                'notes_reject' => $item->notes_reject,
                'created_by' => $item->created_by,
                'created_at' => $item->created_at,
                'approved_at' => $item->approved_at,
                'approved_by' => $item->approved_by,
                'is_approved' => $item->is_approved,
                'kode_analisa' => $kodeMap[$kodeKey] ?? 'N/A',
                'jenis_koreksi' => $this->jenisKoreksi($item),
                'tanggal_sampling' => $order->tanggal_sampling ?? '-',
                'tanggal_terima' => $order->tanggal_terima ?? '-',
                'kategori_3' => $order->kategori_3 ?? '-',
                'order_detail' => [
                    'tanggal_sampling' => $order->tanggal_sampling ?? '-',
                    'tanggal_terima' => $order->tanggal_terima ?? '-',
                    'kategori_3' => $order->kategori_3 ?? '-',
                ],
            ];
        })->values();

        return response()->json([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    public function detail(Request $request)
    {
        $header = LingkunganHeader::with(['ws_udara', 'ws_value', 'order_detail'])
            ->where('id', $request->id)
            ->where('is_active', true)
            ->where('template_stp', self::TEMPLATE_STP_SPEKTRO)
            ->first();

        if (!$header) {
            return response()->json([
                'success' => false,
                'message' => 'Data WS Udara Spektro tidak ditemukan.',
            ], 404);
        }

        if (!$this->hasCorrection($header)) {
            return response()->json([
                'success' => false,
                'message' => 'Data ini belum memiliki nilai koreksi.',
            ], 404);
        }

        $satuanMap = HelperSatuan::getSatuanUdaraMap();

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $header->id,
                'no_sampel' => $header->no_sampel,
                'parameter' => $header->parameter,
                'note' => $header->note,
                'jenis_koreksi' => $this->jenisKoreksi($header),
                'tipe_koreksi' => $header->tipe_koreksi,
                'input_koreksi' => $header->input_koreksi ?: optional($header->ws_udara)->input_koreksi,
                'satuan' => optional($header->ws_udara)->satuan ?: optional($header->ws_value)->satuan,
                'ws_udara' => $header->ws_udara,
                'ws_value' => $header->ws_value,
                'data_shift' => $this->decodeJson($header->data_shift),
                'data_pershift' => $this->decodeJson($header->data_pershift),
                'perbandingan' => $this->buildComparison($header, $satuanMap),
            ],
        ]);
    }

    private function udaraCorrectionColumns(): array
    {
        $columns = [];
        for ($i = 1; $i <= 23; $i++) {
            $columns[] = 'f_koreksi_' . $i;
        }

        return $columns;
    }

    private function lingkunganCorrectionColumns(): array
    {
        $columns = ['f_koreksi_c'];
        for ($i = 1; $i <= 18; $i++) {
            $columns[] = 'f_koreksi_c' . $i;
        }

        return $columns;
    }

    private function applyIndexSearch($query, Request $request): void
    {
        $global = trim((string) $request->input('search.value', ''));
        if ($global !== '') {
            $query->where(function ($inner) use ($global) {
                $inner->where('no_sampel', 'like', "%{$global}%")
                    ->orWhere('parameter', 'like', "%{$global}%")
                    ->orWhere('created_by', 'like', "%{$global}%")
                    ->orWhere('approved_by', 'like', "%{$global}%");
            });
        }

        foreach ($request->input('columns', []) as $column) {
            $columnName = ($column['name'] ?? '') ?: ($column['data'] ?? '');
            $searchValue = trim((string) ($column['search']['value'] ?? ''));
            if ($searchValue === '') {
                continue;
            }

            if (in_array($columnName, ['no_sampel', 'parameter', 'approved_by', 'created_by', 'note', 'notes_reject'], true)) {
                $query->where($columnName, 'like', "%{$searchValue}%");
                continue;
            }

            if (in_array($columnName, ['created_at', 'approved_at'], true)) {
                WorksheetUdaraIndex::filterDate($query, $columnName, $searchValue);
                continue;
            }

            if (in_array($columnName, ['tanggal_sampling', 'tanggal_terima', 'kategori_3'], true)) {
                $query->whereIn('no_sampel', function ($sub) use ($columnName, $searchValue) {
                    $sub->from('order_detail')
                        ->select('no_sampel')
                        ->where('is_active', true);
                    if ($columnName === 'kategori_3') {
                        $sub->where('kategori_3', 'like', "%{$searchValue}%");
                    } else {
                        WorksheetUdaraIndex::filterDate($sub, $columnName, $searchValue);
                    }
                });
                continue;
            }

            if ($columnName === 'kode_analisa') {
                $query->whereExists(function ($sub) use ($searchValue) {
                    $sub->from('data_kode_analisa')
                        ->whereColumn('data_kode_analisa.no_sampel', 'lingkungan_header.no_sampel')
                        ->whereColumn('data_kode_analisa.nama_parameter', 'lingkungan_header.parameter')
                        ->whereRaw("CONCAT(TRIM(data_kode_analisa.kode_analisa), ' - ', TRIM(data_kode_analisa.no_urut)) like ?", ["%{$searchValue}%"]);
                });
            }
        }
    }

    private function applyIndexOrder($query, Request $request): void
    {
        $columns = $request->input('columns', []);
        $order = $request->input('order.0', []);
        $columnIndex = isset($order['column']) ? (int) $order['column'] : null;
        $direction = strtolower((string) ($order['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $columnName = 'created_at';

        if ($columnIndex !== null && isset($columns[$columnIndex])) {
            $columnName = ($columns[$columnIndex]['name'] ?? '') ?: ($columns[$columnIndex]['data'] ?? 'created_at');
        }

        $headerColumns = ['no_sampel', 'parameter', 'created_by', 'created_at', 'approved_at', 'approved_by'];
        if (in_array($columnName, $headerColumns, true)) {
            $query->orderBy($columnName, $direction);
            return;
        }

        if (in_array($columnName, ['tanggal_sampling', 'tanggal_terima', 'kategori_3'], true)) {
            $query->orderBy(
                OrderDetail::query()
                    ->select($columnName)
                    ->whereColumn('order_detail.no_sampel', 'lingkungan_header.no_sampel')
                    ->where('order_detail.is_active', true)
                    ->orderBy('order_detail.id')
                    ->limit(1),
                $direction
            );
            return;
        }

        $query->orderByDesc('created_at');
    }

    private function orderDetailMap(array $sampleNumbers): array
    {
        if ($sampleNumbers === []) {
            return [];
        }

        return OrderDetail::query()
            ->whereIn('no_sampel', $sampleNumbers)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'no_sampel', 'tanggal_sampling', 'tanggal_terima', 'kategori_3'])
            ->unique('no_sampel')
            ->keyBy('no_sampel')
            ->all();
    }

    private function kodeAnalisaMap($rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $samples = $rows->pluck('no_sampel')->unique()->values()->all();
        $parameters = $rows->pluck('parameter')->unique()->values()->all();
        $map = [];

        DataKodeAnalisa::query()
            ->whereIn('no_sampel', $samples)
            ->whereIn('nama_parameter', $parameters)
            ->orderBy('id')
            ->get(['no_sampel', 'nama_parameter', 'kode_analisa', 'no_urut'])
            ->each(function ($item) use (&$map) {
                $key = $item->no_sampel . '|' . $item->nama_parameter;
                if (!isset($map[$key])) {
                    $map[$key] = trim((string) $item->kode_analisa) . ' - ' . trim((string) $item->no_urut);
                }
            });

        return $map;
    }

    private function correctedHeaderIds(int $year): array
    {
        $udaraFilled = [];
        foreach ($this->udaraCorrectionColumns() as $column) {
            $udaraFilled[] = "(wu.$column IS NOT NULL AND wu.$column <> '')";
        }

        $lingkunganFilled = [];
        foreach ($this->lingkunganCorrectionColumns() as $column) {
            $lingkunganFilled[] = "(wl.$column IS NOT NULL AND wl.$column <> '')";
        }

        return DB::table('lingkungan_header as lh')
            ->leftJoin('ws_value_udara as wu', function ($join) {
                $join->on('wu.id_lingkungan_header', '=', 'lh.id')->where('wu.is_active', 1);
            })
            ->leftJoin('ws_value_lingkungan as wl', function ($join) {
                $join->on('wl.lingkungan_header_id', '=', 'lh.id')->where('wl.is_active', 1);
            })
            ->where('lh.is_active', 1)
            ->where('lh.template_stp', self::TEMPLATE_STP_SPEKTRO)
            ->where('lh.created_at', '>=', "$year-01-01")
            ->where('lh.created_at', '<', ($year + 1) . '-01-01')
            ->whereRaw('((' . implode(' OR ', $udaraFilled) . ') OR (' . implode(' OR ', $lingkunganFilled) . '))')
            ->distinct()
            ->pluck('lh.id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    private function hasCorrection(LingkunganHeader $header): bool
    {
        if ($this->modelHasFilled($header->ws_udara, $this->udaraCorrectionColumns())) {
            return true;
        }

        return $this->modelHasFilled($header->ws_value, $this->lingkunganCorrectionColumns());
    }

    private function modelHasFilled($model, array $columns): bool
    {
        if (!$model) {
            return false;
        }

        foreach ($columns as $column) {
            if ($this->filled($model->{$column} ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function filled($value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

    private function jenisKoreksi(LingkunganHeader $header): string
    {
        $manual = $this->filled($header->tipe_koreksi) || $this->filled($header->input_koreksi);

        if (!$manual && $header->relationLoaded('ws_udara')) {
            $manual = $this->filled(optional($header->ws_udara)->input_koreksi);
        }

        if (!$manual && $header->relationLoaded('ws_value')) {
            $manual = $this->filled(optional($header->ws_value)->input_koreksi);
        }

        return $manual ? 'Manual' : 'Otomatis';
    }

    private function buildComparison(LingkunganHeader $header, array $satuanMap): array
    {
        $rows = [];
        $wsUdara = $header->ws_udara;
        $wsValue = $header->ws_value;

        if ($wsUdara) {
            for ($i = 1; $i <= 23; $i++) {
                $asli = $wsUdara->{'hasil' . $i} ?? null;
                $koreksi = $wsUdara->{'f_koreksi_' . $i} ?? null;
                if (!$this->filled($asli) && !$this->filled($koreksi)) {
                    continue;
                }

                $rows[] = [
                    'label' => 'C' . $i,
                    'satuan' => $satuanMap[$i] ?? '-',
                    'hasil_asli' => $this->filled($asli) ? $asli : '-',
                    'hasil_koreksi' => $this->filled($koreksi) ? $koreksi : '-',
                ];
            }

            return $rows;
        }

        if ($wsValue) {
            for ($i = 0; $i <= 18; $i++) {
                $asliKey = $i === 0 ? 'C' : 'C' . $i;
                $koreksiKey = $i === 0 ? 'f_koreksi_c' : 'f_koreksi_c' . $i;
                $asli = $wsValue->{$asliKey} ?? null;
                $koreksi = $wsValue->{$koreksiKey} ?? null;
                if (!$this->filled($asli) && !$this->filled($koreksi)) {
                    continue;
                }

                $index = $i + 1;
                $rows[] = [
                    'label' => 'C' . $index,
                    'satuan' => $satuanMap[$index] ?? '-',
                    'hasil_asli' => $this->filled($asli) ? $asli : '-',
                    'hasil_koreksi' => $this->filled($koreksi) ? $koreksi : '-',
                ];
            }
        }

        return $rows;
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

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }
}
