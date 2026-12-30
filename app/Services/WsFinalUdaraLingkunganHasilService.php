<?php

namespace App\Services;

use App\Helpers\HelperSatuan;
use App\Models\DebuPersonalHeader;
use App\Models\DetailLingkunganHidup;
use App\Models\DirectLainHeader;
use App\Models\DustFallHeader;
use App\Models\HasilAnalisaUdara;
use App\Models\HasilDirectUdara;
use App\Models\LingkunganHeader;
use App\Models\MasterBakumutu;
use App\Models\MicrobioHeader;
use App\Models\OrderDetail;
use App\Models\PartikulatHeader;
use App\Models\Subkontrak;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class WsFinalUdaraLingkunganHasilService
{
    public const SUMBER_DIRECT = 'DIRECT';
    public const SUMBER_ANALIS = 'ANALIS';
    public const SUMBER_SUBKONTRAK = 'SUBKONTRAK';

    private const DIRECT_MENUS = [
        '11' => ['LINGKUNGAN_HIDUP', 'DIRECT_LAIN', 'PARTIKULAT_METER'],
        '27' => ['LINGKUNGAN_KERJA', 'DIRECT_LAIN', 'PARTIKULAT_METER'],
    ];

    private const ANALYST_METHODS = [
        '11' => ['SPEKTRO UV-VIS', 'ICP', 'GRAVIMETRI', 'DUSTFALL'],
        '27' => ['SPEKTRO UV-VIS', 'ICP', 'GRAVIMETRI', 'MIKROBIOLOGI UDARA', 'DEBU PERSONAL'],
    ];

    private const KATEGORI = [
        '11' => '11-Udara Ambient',
        '27' => '27-Udara Lingkungan Kerja',
    ];

    private const DIRECT_DATA_TYPE = [
        'LINGKUNGAN_HIDUP' => 'lingkungan',
        'LINGKUNGAN_KERJA' => 'lingkungan',
        'DIRECT_LAIN' => 'direct',
        'PARTIKULAT_METER' => 'partikulat',
    ];

    private const ANALYST_DATA_TYPE = [
        'SPEKTRO UV-VIS' => 'lingkungan',
        'ICP' => 'lingkungan',
        'GRAVIMETRI' => 'lingkungan',
        'DUSTFALL' => 'dustfall',
        'MIKROBIOLOGI UDARA' => 'microbio',
        'DEBU PERSONAL' => 'debu_personal',
    ];

    private const SOURCE_LABEL = [
        'lingkungan' => 'Lingkungan',
        'direct' => 'Direct Lain',
        'partikulat' => 'Partikulat',
        'dustfall' => 'Dust Fall',
        'microbio' => 'Mikrobiologi',
        'debu_personal' => 'Debu Personal',
        'subKontrak' => 'Subkontrak',
    ];

    private const PARAMETER_HAS_KOREKSI = [
        'SO2', 'SO2 (6 Jam)', 'SO2 (8 Jam)', 'SO2 (24 Jam)',
        'NO2', 'NO2 (6 Jam)', 'NO2 (8 Jam)', 'NO2 (24 Jam)',
        'O3', 'O3 (8 Jam)', 'TSP', 'TSP (6 Jam)', 'TSP (24 Jam)', 'TSP (8 Jam)',
        'PM 10', 'PM 10 (8 Jam)', 'PM 10 (24 Jam)',
        'PM 2.5 (8 Jam)', 'PM 2.5 (24 Jam)', 'PM 2.5',
        'CO', 'C O', 'CO (24 Jam)', 'CO (8 Jam)', 'CO (6 Jam)',
    ];

    public function isLingkunganOrder(OrderDetail $order): bool
    {
        return $this->menuGroup($order) !== null;
    }

    public function menuGroup(OrderDetail $order): ?string
    {
        $kategori = (string) $order->kategori_3;
        if (strpos($kategori, '11-') === 0 || stripos($kategori, 'Ambient') !== false || stripos($kategori, 'Lingkungan Hidup') !== false) {
            return '11';
        }
        if (strpos($kategori, '27-') === 0 || stripos($kategori, 'Lingkungan Kerja') !== false) {
            return '27';
        }

        return null;
    }

    public function resolveOrder(Request $request): ?OrderDetail
    {
        $orderId = $request->id_order_detail ?: $request->id_po ?: ($request->filled('order_id') ? $request->order_id : null);
        if (!$orderId && $request->filled('id') && !$request->filled('data_type') && !$request->filled('sumber_hasil')) {
            $orderId = $request->id;
        }

        $query = OrderDetail::where('is_active', 1);
        if ($orderId) {
            $order = (clone $query)->where('id', $orderId)->first();
            if ($order) {
                $this->assertOrderMatches($order, $request);
                return $order;
            }
        }

        if (!$request->filled('no_sampel')) {
            $fromHasil = $this->orderFromHasilId($request);
            if ($fromHasil) {
                $this->assertOrderMatches($fromHasil, $request);
                return $fromHasil;
            }
            return null;
        }

        $matches = $query->where('no_sampel', $request->no_sampel)->orderByDesc('id')->get();
        if ($matches->isEmpty()) {
            return null;
        }

        if ($request->filled('cfr')) {
            $byCfr = $matches->first(function ($order) use ($request) {
                return (string) $order->cfr === (string) $request->cfr;
            });
            if ($byCfr) {
                $this->assertOrderMatches($byCfr, $request);
                return $byCfr;
            }
        }

        $kategori = $this->normalizeKategori($request->kategori);
        if ($kategori && isset(self::KATEGORI[$kategori])) {
            $byKategori = $matches->first(function ($order) use ($kategori) {
                return (string) $order->kategori_3 === self::KATEGORI[$kategori];
            });
            if ($byKategori) {
                $this->assertOrderMatches($byKategori, $request);
                return $byKategori;
            }
        }

        $order = $matches->first();
        $this->assertOrderMatches($order, $request);

        return $order;
    }

    public function worksheetRows(Request $request): Collection
    {
        $order = $this->resolveOrder($request);
        if (!$order) {
            throw new RuntimeException('Order detail tidak ditemukan.');
        }

        $group = $this->menuGroup($order);
        if (!$group) {
            throw new RuntimeException('Kategori worksheet bukan Lingkungan Hidup atau Lingkungan Kerja.');
        }

        $rows = $this->directRows($order, $group)
            ->concat($this->analystRows($order, $group))
            ->concat($this->subkontrakRows($order));

        $this->enrichMetadata($rows, $order, $request->regulasi);
        $this->appendNilaiUji($rows, $order->parameter);

        return $rows->values();
    }

    public function testedParameterNames(OrderDetail $order): array
    {
        $group = $this->menuGroup($order);
        if (!$group) {
            return [];
        }

        $names = [];
        foreach ($this->directQuery($order, $group)->get(['nama_parameter']) as $row) {
            $names[] = $row->nama_parameter;
        }
        foreach ($this->analystQuery($order, $group)->get(['nama_parameter']) as $row) {
            $names[] = $row->nama_parameter;
        }
        foreach ($this->subkontrakRows($order) as $row) {
            $names[] = $row->parameter;
        }

        return array_values(array_unique(array_filter($names)));
    }

    public function mergeProgress($orderDetails, $approvedBySample): void
    {
        foreach (collect($orderDetails) as $order) {
            if (!$order instanceof OrderDetail || !$this->isLingkunganOrder($order)) {
                continue;
            }
            $current = collect($approvedBySample->get($order->no_sampel, []))->filter()->values()->all();
            $approvedBySample->put(
                $order->no_sampel,
                array_values(array_unique(array_merge($current, $this->testedParameterNames($order))))
            );
        }
    }

    public function toggleApproval(Request $request, ?string $actor)
    {
        return DB::transaction(function () use ($request, $actor) {
            $order = $this->resolveOrder($request);
            if (!$order) {
                return response()->json(['message' => 'Order detail tidak ditemukan.', 'success' => false, 'status' => 404], 404);
            }

            $source = $this->resolveClickedSource($order, $request);
            if (!$source) {
                return response()->json(['message' => 'Hasil pengujian tidak ditemukan.', 'success' => false, 'status' => 404], 404);
            }
            if (!(int) $source['model']->is_approved && $source['sumber_hasil'] !== self::SUMBER_SUBKONTRAK) {
                return response()->json(['message' => 'Hasil pengujian belum disetujui pada sumbernya.', 'success' => false, 'status' => 422], 422);
            }
            if ($source['sumber_hasil'] === self::SUMBER_SUBKONTRAK && !(int) $source['model']->is_approve) {
                return response()->json(['message' => 'Hasil pengujian belum disetujui pada sumbernya.', 'success' => false, 'status' => 422], 422);
            }

            $selected = $this->selectedCandidates($order, $source['parameter']);
            if ($selected->isNotEmpty()) {
                foreach ($selected as $row) {
                    $this->setLhps($row, false, $actor);
                }

                return response()->json([
                    'message' => 'Data has ben Rejected',
                    'success' => true,
                    'status' => 201,
                ], 201);
            }

            $this->setLhps($source, true, $actor, $request->input('nab'));

            return response()->json([
                'message' => 'Data has ben Approved',
                'success' => true,
                'status' => 200,
                'dispatch' => true,
            ], 200);
        });
    }

    public function rejectResult(Request $request, ?string $actor)
    {
        return DB::transaction(function () use ($request, $actor) {
            $order = $this->resolveOrder($request);
            if (!$order) {
                return response()->json(['message' => 'Gagal', 'success' => false, 'status' => 400], 400);
            }

            $source = $this->resolveClickedSource($order, $request);
            if (!$source) {
                return response()->json(['message' => 'Gagal', 'success' => false, 'status' => 400], 400);
            }

            $this->rejectSource($source, $actor, $request->note);
            app(WsFinalUdaraApprovalService::class)->deleteSelectedDetail($order, $source['parameter']);

            return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
        });
    }

    public function persistKoreksi(Request $request, $indexSatuan, $nilaiKoreksi, ?string $actor = null): void
    {
        $order = $this->resolveOrder($request);
        if (!$order) {
            return;
        }

        $source = null;
        if ($request->filled('sumber_hasil') || $request->filled('id_hasil')) {
            $source = $this->resolveClickedSource($order, $request);
        }
        if (!$source && $request->filled('parameter')) {
            $source = $this->selectedCandidates($order, $request->parameter)->first()
                ?: $this->allCandidates($order, $request->parameter)->first();
        }
        if (!$source && $request->filled('id')) {
            $source = $this->resolveClickedSource($order, $request);
        }
        if (!$source) {
            return;
        }

        $field = 'f_koreksi_' . $indexSatuan;
        $this->writeKoreksiField($source, $field, $nilaiKoreksi, $request->faktor_koreksi, $actor);
    }

    public function persistNilaiUji(Request $request, ?string $actor = null): void
    {
        $order = $this->resolveOrder($request);
        if (!$order || !$request->filled('parameter')) {
            return;
        }

        $source = $this->selectedCandidates($order, $request->parameter)->first()
            ?: $this->allCandidates($order, $request->parameter)->first();
        if (!$source) {
            return;
        }

        $model = $source['model'];
        $koreksi = $this->jsonArray($model->hasil_analisa_koreksi ?? null);
        for ($i = (int) config('column_ws.ws_value_udara.min'); $i <= (int) config('column_ws.ws_value_udara.max'); $i++) {
            $koreksi['f_koreksi_' . $i] = $request->nilai_uji;
        }
        $model->hasil_analisa_koreksi = $koreksi;
        $model->updated_by = $actor;
        $model->updated_at = Carbon::now();
        $model->save();
    }

    public function usesCombinedSource(Request $request): bool
    {
        $sumber = strtoupper((string) $request->sumber_hasil);
        if (in_array($sumber, [self::SUMBER_DIRECT, self::SUMBER_ANALIS], true)) {
            return true;
        }

        return in_array((string) $request->data_type, [
            'lingkungan', 'direct', 'partikulat', 'dustfall', 'microbio', 'debu_personal',
            'hasil_direct_udara', 'hasil_analisa_udara',
        ], true);
    }

    private function assertOrderMatches(OrderDetail $order, Request $request): void
    {
        if ($request->filled('no_sampel') && (string) $order->no_sampel !== (string) $request->no_sampel) {
            throw new RuntimeException('Nomor sampel tidak sesuai dengan order detail.');
        }

        $kategori = $this->normalizeKategori($request->kategori);
        if ($kategori && isset(self::KATEGORI[$kategori]) && (string) $order->kategori_3 !== self::KATEGORI[$kategori]) {
            throw new RuntimeException('Kategori order detail tidak sesuai.');
        }
    }

    private function normalizeKategori($kategori): ?string
    {
        if ($kategori === null || $kategori === '') {
            return null;
        }
        $value = trim((string) $kategori);
        if (isset(self::KATEGORI[$value])) {
            return $value;
        }
        if (strpos($value, '11') === 0) {
            return '11';
        }
        if (strpos($value, '27') === 0) {
            return '27';
        }

        return $value;
    }

    private function directRows(OrderDetail $order, string $group): Collection
    {
        return $this->directQuery($order, $group)->orderBy('id')->get()->map(function (HasilDirectUdara $row) {
            return $this->mapDirect($row);
        });
    }

    private function analystRows(OrderDetail $order, string $group): Collection
    {
        return $this->analystQuery($order, $group)->orderBy('id')->get()->map(function (HasilAnalisaUdara $row) {
            return $this->mapAnalyst($row);
        });
    }

    private function subkontrakRows(OrderDetail $order): Collection
    {
        return Subkontrak::with(['ws_udara'])
            ->where('no_sampel', $order->no_sampel)
            ->where('is_approve', 1)
            ->where('is_active', 1)
            ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'lhps as status', 'is_active')
            ->addSelect(DB::raw("'subKontrak' as data_type"))
            ->get()
            ->each(function ($item) use ($order) {
                $item->id_hasil = $item->id;
                $item->sumber_hasil = self::SUMBER_SUBKONTRAK;
                $item->id_order_detail = $order->id;
                $item->metode = 'SUBKONTRAK';
                $item->source = self::SOURCE_LABEL['subKontrak'];
            });
    }

    private function directQuery(OrderDetail $order, string $group)
    {
        return HasilDirectUdara::where('id_order_detail', $order->id)
            ->where('no_sampel', $order->no_sampel)
            ->where('is_active', 1)
            ->where('is_approved', 1)
            ->whereIn('kode_menu', self::DIRECT_MENUS[$group]);
    }

    private function analystQuery(OrderDetail $order, string $group)
    {
        return HasilAnalisaUdara::where('id_order_detail', $order->id)
            ->where('no_sampel', $order->no_sampel)
            ->where('sumber_analisa', 'ANALIS')
            ->where('is_active', 1)
            ->where('is_approved', 1)
            ->whereIn('jenis_analisa', self::ANALYST_METHODS[$group])
            ->where('jenis_analisa', '<>', 'OTHER');
    }

    private function mapDirect(HasilDirectUdara $row)
    {
        $dataType = self::DIRECT_DATA_TYPE[$row->kode_menu] ?? 'lingkungan';
        $hasil = $this->jsonArray($row->hasil_analisa);
        $koreksi = $this->jsonArray($row->hasil_analisa_koreksi);

        return $this->baseRow([
            'id' => $row->id,
            'id_hasil' => $row->id,
            'sumber_hasil' => self::SUMBER_DIRECT,
            'id_order_detail' => $row->id_order_detail,
            'no_sampel' => $row->no_sampel,
            'id_parameter' => $row->id_parameter,
            'parameter' => $row->nama_parameter,
            'metode' => $row->kode_menu,
            'input' => $this->jsonArray($row->input_fdl),
            'hasil' => $hasil,
            'hasil_koreksi' => $koreksi,
            'lhps' => (int) $row->lhps,
            'is_approved' => (int) $row->is_approved,
            'is_approve' => (int) $row->is_approved,
            'created_by' => $row->created_by,
            'created_at' => $row->created_at,
            'approved_by' => $row->approved_atasan_by,
            'approved_at' => $row->approved_atasan_at,
            'data_type' => $dataType,
            'source' => self::SOURCE_LABEL[$dataType] ?? $row->kode_menu,
            'status' => 0,
            'is_active' => (int) $row->is_active,
            'note' => $row->note,
            'legacy_header_id' => $row->legacy_header_id,
            'legacy_header_type' => $row->legacy_header_type,
            'ws_udara' => $this->worksheetPayload($hasil, $koreksi),
            'ws_value_linkungan' => $this->lingkunganPayload($hasil, $koreksi),
        ]);
    }

    private function mapAnalyst(HasilAnalisaUdara $row)
    {
        $dataType = self::ANALYST_DATA_TYPE[$row->jenis_analisa] ?? 'lingkungan';
        $hasil = $this->jsonArray($row->hasil_analisa);
        $koreksi = $this->jsonArray($row->hasil_analisa_koreksi);

        return $this->baseRow([
            'id' => $row->id,
            'id_hasil' => $row->id,
            'sumber_hasil' => self::SUMBER_ANALIS,
            'id_order_detail' => $row->id_order_detail,
            'no_sampel' => $row->no_sampel,
            'id_parameter' => $row->id_parameter,
            'parameter' => $row->nama_parameter,
            'metode' => $row->jenis_analisa,
            'input' => $this->jsonArray($row->input_analis),
            'hasil' => $hasil,
            'hasil_koreksi' => $koreksi,
            'lhps' => (int) $row->lhps,
            'is_approved' => (int) $row->is_approved,
            'is_approve' => (int) $row->is_approved,
            'created_by' => $row->created_by,
            'created_at' => $row->created_at,
            'approved_by' => $row->approved_atasan_by,
            'approved_at' => $row->approved_atasan_at,
            'is_retest' => (int) $row->is_retest,
            'referensi_analisa' => $row->referensi_analisa,
            'data_type' => $dataType,
            'source' => self::SOURCE_LABEL[$dataType] ?? $row->jenis_analisa,
            'status' => 0,
            'is_active' => (int) $row->is_active,
            'note' => $row->note,
            'legacy_header_id' => $row->legacy_header_id,
            'legacy_header_type' => $row->legacy_header_type,
            'ws_udara' => $this->worksheetPayload($hasil, $koreksi),
            'ws_value_linkungan' => $this->lingkunganPayload($hasil, $koreksi),
        ]);
    }

    private function baseRow(array $attributes)
    {
        return (object) $attributes;
    }

    private function worksheetPayload(array $hasil, array $koreksi)
    {
        $payload = $hasil;
        foreach ($koreksi as $field => $value) {
            if (is_string($field) && strpos($field, 'f_koreksi_') === 0 && strpos($field, 'f_koreksi_c') !== 0) {
                $payload[$field] = $value;
            }
        }

        return (object) $payload;
    }

    private function lingkunganPayload(array $hasil, array $koreksi)
    {
        $payload = [];
        foreach ($hasil as $field => $value) {
            if (!is_string($field)) {
                continue;
            }
            if ($field === 'C' || preg_match('/^C[0-9]+$/', $field) || strpos($field, 'f_koreksi_c') === 0) {
                $payload[$field] = $value;
            }
        }
        foreach ($koreksi as $field => $value) {
            if (is_string($field) && strpos($field, 'f_koreksi_c') === 0) {
                $payload[$field] = $value;
            }
        }

        return $payload ? (object) $payload : null;
    }

    private function enrichMetadata(Collection $rows, OrderDetail $order, $idRegulasi): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $parameters = $rows->pluck('parameter')->filter()->unique()->values();
        $durasiMap = DetailLingkunganHidup::where('no_sampel', $order->no_sampel)
            ->whereIn('parameter', $parameters)
            ->pluck('durasi_pengambilan', 'parameter');
        $bakuMutuMap = MasterBakumutu::whereIn('parameter', $parameters)
            ->where('id_regulasi', $idRegulasi)
            ->where('is_active', 1)
            ->get()
            ->keyBy('parameter');

        foreach ($rows as $item) {
            $bakuMutu = $bakuMutuMap->get($item->parameter);
            $item->durasi = $durasiMap->get($item->parameter);
            $item->satuan = $bakuMutu->satuan ?? null;
            $item->baku_mutu = $bakuMutu->baku_mutu ?? null;
            $item->method = $bakuMutu->method ?? null;
            $item->nama_header = $bakuMutu->nama_header ?? null;
        }
    }

    private function appendNilaiUji(Collection $rows, $parameterJson): void
    {
        $parameters = collect(json_decode($parameterJson ?? '[]'))->map(function ($item) {
            $parts = explode(';', $item);
            return ['id' => $parts[0] ?? null, 'parameter' => $parts[1] ?? null];
        });
        $mdlUdara = MdlUdaraService::loadForParameterIds($parameters->pluck('id'));
        $getSatuan = new HelperSatuan();
        $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {
            return MdlUdaraService::formatHasilUjiForDisplay($hasilUji, (int) $index, $parameterId, $mdlUdara);
        };

        foreach ($rows as $item) {
            $item->koreksi_udara = self::PARAMETER_HAS_KOREKSI;
            $item->index_satuan = $getSatuan->udara($item->satuan ?? null);
            $item->nilai_uji = $this->resolveNilaiUji($item, $getSatuan, $getHasilUji);
        }
    }

    private function resolveNilaiUji($item, HelperSatuan $getSatuan, callable $getHasilUji)
    {
        $satuan = $item->satuan ?? null;
        $index = $getSatuan->udara($satuan);
        $source = $item->ws_udara ?? $item->ws_value_linkungan ?? null;
        if (!$source) {
            return 'noWs';
        }

        $hasil = is_array($source) ? $source : (array) $source;
        $has = function ($key) use ($hasil) {
            return array_key_exists($key, $hasil) && $hasil[$key] !== null && $hasil[$key] !== '';
        };

        if ($index === null) {
            if ($has('f_koreksi_c')) {
                return $getHasilUji(1, $item->id_parameter, $hasil['f_koreksi_c']);
            }
            for ($i = config('column_ws.ws_value_lingkungan.min'); $i <= config('column_ws.ws_value_lingkungan.max'); $i++) {
                if ((int) $i === 0) {
                    continue;
                }
                $k = 'f_koreksi_c' . $i;
                if ($has($k)) {
                    return $getHasilUji($i + 1, $item->id_parameter, $hasil[$k]);
                }
            }
            if ($has('C')) {
                return $getHasilUji(1, $item->id_parameter, $hasil['C']);
            }
            for ($i = config('column_ws.ws_value_lingkungan.min'); $i <= config('column_ws.ws_value_lingkungan.max'); $i++) {
                $k = 'C' . $i;
                if ($has($k)) {
                    return $getHasilUji($i + 1, $item->id_parameter, $hasil[$k]);
                }
            }
            for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                $k = 'f_koreksi_' . $i;
                if ($has($k)) {
                    return $getHasilUji($i, $item->id_parameter, $hasil[$k]);
                }
            }
            for ($i = config('column_ws.ws_value_udara.min'); $i <= config('column_ws.ws_value_udara.max'); $i++) {
                $k = 'hasil' . $i;
                if ($has($k)) {
                    return $getHasilUji($i, $item->id_parameter, $hasil[$k]);
                }
            }

            return '-';
        }

        $CIndex = $index == 1 ? '' : $index - 1;
        $keysToTry = [
            'f_koreksi_c' . $index,
            'C' . $CIndex,
            'f_koreksi_' . $index,
            'hasil' . $index,
        ];
        $fallback = ['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1'];
        if ($index == 17) {
            $fallback = ['f_koreksi_c2', 'C2', 'f_koreksi_2', 'hasil2'];
        } elseif ($index == 15) {
            $fallback = ['f_koreksi_c3', 'C3', 'f_koreksi_3', 'hasil3'];
        } elseif ($index == 16) {
            $fallback = ['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1'];
        }

        foreach ($keysToTry as $k) {
            if ($has($k)) {
                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
            }
        }
        foreach ($fallback as $k) {
            if ($has($k)) {
                return $getHasilUji($index, $item->id_parameter, $hasil[$k]);
            }
        }

        return '-';
    }

    private function orderFromHasilId(Request $request): ?OrderDetail
    {
        $id = $request->id_hasil ?: $request->id;
        if (!$id) {
            return null;
        }
        $sumber = strtoupper((string) $request->sumber_hasil);
        if ($sumber === self::SUMBER_DIRECT) {
            $row = HasilDirectUdara::where('id', $id)->where('is_active', 1)->first();
            return $row ? OrderDetail::where('id', $row->id_order_detail)->where('is_active', 1)->first() : null;
        }
        if ($sumber === self::SUMBER_ANALIS) {
            $row = HasilAnalisaUdara::where('id', $id)->where('sumber_analisa', 'ANALIS')->where('is_active', 1)->first();
            return $row ? OrderDetail::where('id', $row->id_order_detail)->where('is_active', 1)->first() : null;
        }

        $direct = HasilDirectUdara::where('id', $id)->where('is_active', 1)->first();
        $analyst = HasilAnalisaUdara::where('id', $id)->where('sumber_analisa', 'ANALIS')->where('is_active', 1)->first();
        if ($direct && $analyst) {
            return null;
        }
        $orderId = $direct->id_order_detail ?? ($analyst->id_order_detail ?? null);
        if ($orderId) {
            return OrderDetail::where('id', $orderId)->where('is_active', 1)->first();
        }

        return $this->legacyFallbackOrder($request);
    }

    private function legacyFallbackOrder(Request $request): ?OrderDetail
    {
        $type = (string) $request->data_type;
        $map = [
            'lingkungan' => LingkunganHeader::class,
            'direct' => DirectLainHeader::class,
            'partikulat' => PartikulatHeader::class,
            'dustfall' => DustFallHeader::class,
            'microbio' => MicrobioHeader::class,
            'debu_personal' => DebuPersonalHeader::class,
            'subKontrak' => Subkontrak::class,
        ];
        if (!isset($map[$type]) || !$request->id) {
            return null;
        }
        $header = $map[$type]::find($request->id);
        if (!$header) {
            return null;
        }

        $query = OrderDetail::where('no_sampel', $header->no_sampel)->where('is_active', 1);
        $kategori = $this->normalizeKategori($request->kategori);
        if ($kategori && isset(self::KATEGORI[$kategori])) {
            $query->where('kategori_3', self::KATEGORI[$kategori]);
        }

        return $query->orderByDesc('id')->first();
    }

    public function resolveClickedSource(OrderDetail $order, Request $request): ?array
    {
        $sumber = strtoupper((string) $request->sumber_hasil);
        $id = $request->id_hasil ?: $request->id;
        if (!$id) {
            return null;
        }

        if ($sumber === self::SUMBER_DIRECT) {
            $direct = $this->findDirectById($order, (int) $id, $request);
            return $direct ? $this->sourceBag($order, self::SUMBER_DIRECT, $direct) : null;
        }
        if ($sumber === self::SUMBER_ANALIS) {
            $analyst = $this->findAnalystById($order, (int) $id, $request);
            return $analyst ? $this->sourceBag($order, self::SUMBER_ANALIS, $analyst) : null;
        }
        if ($sumber === self::SUMBER_SUBKONTRAK || (string) $request->data_type === 'subKontrak') {
            $row = Subkontrak::where('id', $id)->where('no_sampel', $order->no_sampel)->first();
            return $row ? $this->sourceBag($order, self::SUMBER_SUBKONTRAK, $row) : null;
        }

        $directHit = HasilDirectUdara::where('id', $id)->where('id_order_detail', $order->id)->where('no_sampel', $order->no_sampel)->where('is_active', 1)->exists();
        $analystHit = HasilAnalisaUdara::where('id', $id)->where('id_order_detail', $order->id)->where('no_sampel', $order->no_sampel)->where('sumber_analisa', 'ANALIS')->where('is_active', 1)->exists();
        if ($directHit && $analystHit) {
            throw new RuntimeException('Identitas hasil ambigu. Kirim sumber_hasil DIRECT atau ANALIS.');
        }

        if (in_array((string) $request->data_type, ['hasil_direct_udara'], true)) {
            $direct = $this->findDirectById($order, (int) $id, $request);
            return $direct ? $this->sourceBag($order, self::SUMBER_DIRECT, $direct) : null;
        }
        if (in_array((string) $request->data_type, ['hasil_analisa_udara'], true)) {
            $analyst = $this->findAnalystById($order, (int) $id, $request);
            return $analyst ? $this->sourceBag($order, self::SUMBER_ANALIS, $analyst) : null;
        }

        $legacy = $this->legacyFallbackSource($order, $request);
        if ($legacy) {
            return $legacy;
        }

        $direct = $this->findDirectById($order, (int) $id, $request);
        $analyst = $this->findAnalystById($order, (int) $id, $request);
        if ($direct && $analyst) {
            throw new RuntimeException('Identitas hasil ambigu. Kirim sumber_hasil DIRECT atau ANALIS.');
        }
        if ($direct) {
            return $this->sourceBag($order, self::SUMBER_DIRECT, $direct);
        }
        if ($analyst) {
            return $this->sourceBag($order, self::SUMBER_ANALIS, $analyst);
        }

        return null;
    }

    private function findDirectById(OrderDetail $order, int $id, Request $request): ?HasilDirectUdara
    {
        $query = HasilDirectUdara::where('id', $id)
            ->where('id_order_detail', $order->id)
            ->where('no_sampel', $order->no_sampel)
            ->where('is_active', 1);
        $row = $query->first();
        if ($row) {
            $this->assertParameter($row->nama_parameter, $request);

            return $row;
        }

        if ($request->filled('parameter')) {
            return HasilDirectUdara::where('legacy_header_id', $id)
                ->where('id_order_detail', $order->id)
                ->where('no_sampel', $order->no_sampel)
                ->where('nama_parameter', $request->parameter)
                ->where('is_active', 1)
                ->first();
        }

        return null;
    }

    private function findAnalystById(OrderDetail $order, int $id, Request $request): ?HasilAnalisaUdara
    {
        $row = HasilAnalisaUdara::where('id', $id)
            ->where('id_order_detail', $order->id)
            ->where('no_sampel', $order->no_sampel)
            ->where('sumber_analisa', 'ANALIS')
            ->where('is_active', 1)
            ->first();
        if ($row) {
            $this->assertParameter($row->nama_parameter, $request);

            return $row;
        }

        if ($request->filled('parameter')) {
            return HasilAnalisaUdara::where('legacy_header_id', $id)
                ->where('id_order_detail', $order->id)
                ->where('no_sampel', $order->no_sampel)
                ->where('nama_parameter', $request->parameter)
                ->where('sumber_analisa', 'ANALIS')
                ->where('is_active', 1)
                ->first();
        }

        return null;
    }

    private function assertParameter($actual, Request $request): void
    {
        if ($request->filled('parameter') && mb_strtolower((string) $actual) !== mb_strtolower((string) $request->parameter)) {
            throw new RuntimeException('Parameter hasil pengujian tidak sesuai.');
        }
    }

    private function sourceBag(OrderDetail $order, string $sumber, $model): array
    {
        $parameter = $model->nama_parameter ?? $model->parameter;

        return [
            'sumber_hasil' => $sumber,
            'id_hasil' => $model->id,
            'id_order_detail' => $order->id,
            'id_parameter' => $model->id_parameter ?? null,
            'parameter' => $parameter,
            'no_sampel' => $order->no_sampel,
            'model' => $model,
        ];
    }

    private function selectedCandidates(OrderDetail $order, string $parameter): Collection
    {
        return $this->allCandidates($order, $parameter)->filter(function ($row) {
            $model = $row['model'];
            return (int) ($model->lhps ?? 0) === 1;
        })->values();
    }

    private function allCandidates(OrderDetail $order, string $parameter): Collection
    {
        $group = $this->menuGroup($order);
        $rows = collect();
        if ($group) {
            foreach ($this->directQuery($order, $group)->where('nama_parameter', $parameter)->get() as $row) {
                $rows->push($this->sourceBag($order, self::SUMBER_DIRECT, $row));
            }
            foreach ($this->analystQuery($order, $group)->where('nama_parameter', $parameter)->get() as $row) {
                $rows->push($this->sourceBag($order, self::SUMBER_ANALIS, $row));
            }
        }
        foreach (Subkontrak::where('no_sampel', $order->no_sampel)->where('parameter', $parameter)->where('is_approve', 1)->get() as $row) {
            $rows->push($this->sourceBag($order, self::SUMBER_SUBKONTRAK, $row));
        }

        return $rows;
    }

    private function setLhps(array $source, bool $approved, ?string $actor, $nab = null): void
    {
        $now = Carbon::now();
        $model = $source['model'];
        $model->lhps = $approved ? 1 : 0;
        if (Schema::hasColumn($model->getTable(), 'approved_tc_by')) {
            $model->approved_tc_by = $approved ? $actor : null;
            $model->approved_tc_at = $approved ? $now : null;
        }
        if (Schema::hasColumn($model->getTable(), 'updated_by')) {
            $model->updated_by = $actor;
            $model->updated_at = $now;
        }
        if ($nab !== null && $nab !== '' && Schema::hasColumn($model->getTable(), 'evaluasi_tc')) {
            $evaluasi = is_array($model->evaluasi_tc) ? $model->evaluasi_tc : [];
            $evaluasi['nab'] = $nab;
            $model->evaluasi_tc = $evaluasi;
        }
        $model->save();
        $this->syncLegacyHeader($source, $approved);
    }

    private function rejectSource(array $source, ?string $actor, ?string $note): void
    {
        $now = Carbon::now();
        $model = $source['model'];
        if ($source['sumber_hasil'] === self::SUMBER_SUBKONTRAK) {
            $model->is_approve = 0;
            $model->is_active = 0;
        } else {
            $model->is_approved = 0;
        }
        $model->lhps = 0;
        if (Schema::hasColumn($model->getTable(), 'approved_tc_by')) {
            $model->approved_tc_by = null;
            $model->approved_tc_at = null;
        }
        if (Schema::hasColumn($model->getTable(), 'rejected_by')) {
            $model->rejected_by = $actor;
            $model->rejected_at = $now;
            $model->notes_reject = $note;
        }
        if (Schema::hasColumn($model->getTable(), 'updated_by')) {
            $model->updated_by = $actor;
            $model->updated_at = $now;
        }
        $model->save();
        $this->syncLegacyReject($source, $actor, $note);
    }

    private function syncLegacyHeader(array $source, bool $approved): void
    {
        $header = $this->legacyHeader($source);
        if (!$header || !Schema::hasColumn($header->getTable(), 'lhps')) {
            return;
        }
        $header->lhps = $approved ? 1 : 0;
        $header->save();
    }

    private function syncLegacyReject(array $source, ?string $actor, ?string $note): void
    {
        $header = $this->legacyHeader($source);
        if (!$header) {
            return;
        }
        if (Schema::hasColumn($header->getTable(), 'is_approved')) {
            $header->is_approved = 0;
        }
        if (Schema::hasColumn($header->getTable(), 'is_approve')) {
            $header->is_approve = 0;
        }
        if (Schema::hasColumn($header->getTable(), 'lhps')) {
            $header->lhps = 0;
        }
        if (Schema::hasColumn($header->getTable(), 'rejected_by')) {
            $header->rejected_by = $actor;
            $header->rejected_at = Carbon::now();
            $header->notes_reject = $note;
        }
        if ($source['sumber_hasil'] === self::SUMBER_SUBKONTRAK && Schema::hasColumn($header->getTable(), 'is_active')) {
            $header->is_active = 0;
        }
        $header->save();
    }

    private function legacyHeader(array $source)
    {
        $model = $source['model'];
        $type = $model->legacy_header_type ?? null;
        $id = $model->legacy_header_id ?? null;
        if ($source['sumber_hasil'] === self::SUMBER_SUBKONTRAK) {
            return $model;
        }
        if (!$type || !$id) {
            return $this->guessLegacyHeader($source);
        }

        $map = [
            'lingkungan_header' => LingkunganHeader::class,
            'directlain_header' => DirectLainHeader::class,
            'partikulat_header' => PartikulatHeader::class,
            'dustfall_header' => DustFallHeader::class,
            'microbio_header' => MicrobioHeader::class,
            'debu_personal_header' => DebuPersonalHeader::class,
        ];
        if (!isset($map[$type])) {
            return null;
        }

        return $map[$type]::find($id);
    }

    private function guessLegacyHeader(array $source)
    {
        $metode = $source['model']->kode_menu ?? $source['model']->jenis_analisa ?? null;
        $map = [
            'LINGKUNGAN_HIDUP' => LingkunganHeader::class,
            'LINGKUNGAN_KERJA' => LingkunganHeader::class,
            'SPEKTRO UV-VIS' => LingkunganHeader::class,
            'ICP' => LingkunganHeader::class,
            'GRAVIMETRI' => LingkunganHeader::class,
            'DIRECT_LAIN' => DirectLainHeader::class,
            'PARTIKULAT_METER' => PartikulatHeader::class,
            'DUSTFALL' => DustFallHeader::class,
            'MIKROBIOLOGI UDARA' => MicrobioHeader::class,
            'DEBU PERSONAL' => DebuPersonalHeader::class,
        ];
        if (!$metode || !isset($map[$metode])) {
            return null;
        }

        return $map[$metode]::where('no_sampel', $source['no_sampel'])
            ->where('parameter', $source['parameter'])
            ->where('is_active', 1)
            ->orderByDesc('id')
            ->first();
    }

    private function writeKoreksiField(array $source, string $field, $nilai, $faktor, ?string $actor): void
    {
        if ($source['sumber_hasil'] === self::SUMBER_SUBKONTRAK) {
            return;
        }
        $model = $source['model'];
        $koreksi = $this->jsonArray($model->hasil_analisa_koreksi);
        $koreksi[$field] = $nilai;
        $model->hasil_analisa_koreksi = $koreksi;
        if (Schema::hasColumn($model->getTable(), 'input_koreksi')) {
            $model->input_koreksi = $faktor;
        }
        $model->updated_by = $actor;
        $model->updated_at = Carbon::now();
        $model->save();

        $header = $this->legacyHeader($source);
        if ($header && $header->getTable() === 'lingkungan_header') {
            $ws = WsValueUdara::where('id_lingkungan_header', $header->id)->where('is_active', 1)->first();
            if ($ws && Schema::hasColumn('ws_value_udara', $field)) {
                $ws->{$field} = $nilai;
                $ws->save();
            }
            $lingkungan = WsValueLingkungan::where('lingkungan_header_id', $header->id)->where('is_active', 1)->first();
            if ($lingkungan) {
                $index = (int) str_replace('f_koreksi_', '', $field);
                $col = $index <= 1 ? 'f_koreksi_c' : 'f_koreksi_c' . ($index - 1);
                if (Schema::hasColumn('ws_value_lingkungan', $col)) {
                    $lingkungan->{$col} = $nilai;
                    $lingkungan->save();
                }
            }
        }
    }

    private function legacyFallbackSource(OrderDetail $order, Request $request): ?array
    {
        $type = (string) $request->data_type;
        $map = [
            'lingkungan' => [LingkunganHeader::class, self::SUMBER_ANALIS],
            'direct' => [DirectLainHeader::class, self::SUMBER_DIRECT],
            'partikulat' => [PartikulatHeader::class, self::SUMBER_DIRECT],
            'dustfall' => [DustFallHeader::class, self::SUMBER_ANALIS],
            'microbio' => [MicrobioHeader::class, self::SUMBER_ANALIS],
            'debu_personal' => [DebuPersonalHeader::class, self::SUMBER_ANALIS],
        ];
        if (!isset($map[$type]) || !$request->id) {
            return null;
        }

        [$class, $sumber] = $map[$type];
        $header = $class::where('id', $request->id)->where('no_sampel', $order->no_sampel)->first();
        if (!$header) {
            return null;
        }

        if ($sumber === self::SUMBER_DIRECT) {
            $direct = HasilDirectUdara::where('legacy_header_type', $header->getTable())
                ->where('legacy_header_id', $header->id)
                ->where('id_order_detail', $order->id)
                ->where('is_active', 1)
                ->first();
            if ($direct) {
                return $this->sourceBag($order, self::SUMBER_DIRECT, $direct);
            }
        }

        $analyst = HasilAnalisaUdara::where('legacy_header_type', $header->getTable())
            ->where('legacy_header_id', $header->id)
            ->where('id_order_detail', $order->id)
            ->where('sumber_analisa', 'ANALIS')
            ->where('is_active', 1)
            ->first();
        if ($analyst) {
            return $this->sourceBag($order, self::SUMBER_ANALIS, $analyst);
        }

        return null;
    }

    private function jsonArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
