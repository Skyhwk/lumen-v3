<?php

namespace App\Http\Controllers\api;

use App\Models\DetailLingkunganHidup;
use App\Models\DirectLainHeader;
use App\Models\HistoryAppReject;
use App\Models\LingkunganHeader;
use App\Models\OrderDetail;
use App\Models\Subkontrak;
use App\Models\PartikulatHeader;
use App\Models\LhpsLingDetail;
use App\Models\LhpsLingHeader;
use App\Models\Parameter;
use App\Models\TemplateSatuan;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use App\Services\MdlUdaraService;
use App\Services\TqcUlhBakuMutuValidationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Yajra\DataTables\DataTables;

class TqcUdaraLingkunganHidupController extends Controller
{
    private const MENU = TqcApproval::MENU_ULH;

    public function index(Request $request)
    {
        $service = new TqcUlhBakuMutuValidationService();

        $data = $service->queryUlhSamples()
            ->select(
                'cfr',
                DB::raw('MAX(id) as max_id'),
                DB::raw('MAX(nama_perusahaan) as nama_perusahaan'),
                DB::raw('MAX(no_quotation) as no_quotation'),
                DB::raw('MAX(no_order) as no_order'),
                DB::raw('COUNT(DISTINCT no_sampel) as jumlah_sampel'),
                DB::raw('GROUP_CONCAT(DISTINCT no_sampel ORDER BY no_sampel SEPARATOR ", ") as no_sampel'),
                DB::raw('MAX(kategori_3) as kategori_3'),
                DB::raw('MIN(tanggal_sampling) as tanggal_sampling'),
                DB::raw('MIN(tanggal_terima) as tanggal_terima'),
                DB::raw('MAX(kategori_1) as kategori_1'),
                DB::raw('MAX(konsultan) as konsultan'),
                DB::raw('MAX(regulasi) as regulasi')
            )
            ->groupBy('cfr')
            ->orderByDesc(DB::raw('MAX(id)'));

        return DataTables::of($data)
            ->filter(function ($query) {
                foreach (request('columns', []) as $col) {
                    $name = $col['data'] ?? null;
                    $search = $col['search']['value'] ?? null;

                    if (!$search) {
                        continue;
                    }

                    if (in_array($name, ['no_sampel', 'kategori_3', 'tanggal_sampling', 'tanggal_terima'], true)) {
                        $query->whereRaw("EXISTS (
                            SELECT 1 FROM order_detail od
                            WHERE od.cfr = order_detail.cfr
                            AND od.is_active = 1
                            AND od.status = 1
                            AND od.kategori_3 = ?
                            AND od.{$name} LIKE ?
                        )", [TqcApproval::KATEGORI_3_ULH, "%{$search}%"]);
                    }
                }
            })
            ->make(true);
    }

    public function previewApproval(Request $request)
    {
        try {
            $noLhp = trim((string) ($request->no_lhp ?? $request->cfr ?? ''));
            if ($noLhp === '') {
                return response()->json([
                    'status' => false,
                    'message' => 'No. LHP wajib diisi.',
                ], 422);
            }

            $service = new TqcUlhBakuMutuValidationService();
            $result = $service->validateByNoLhp($noLhp);

            if (empty($result['sample_ids'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Tidak ada sampel TQC ULH siap approve untuk No. LHP tersebut.',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'data' => $result,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan: ' . $th->getMessage(),
            ], 500);
        }
    }

    public function detailHasil(Request $request)
    {
        try {
            $noLhp = trim((string) ($request->no_lhp ?? $request->cfr ?? ''));
            if ($noLhp === '') {
                return response()->json([
                    'status' => false,
                    'message' => 'No. LHP wajib diisi.',
                ], 422);
            }

            $service = new TqcUlhBakuMutuValidationService();
            $validation = $service->validateByNoLhp($noLhp);

            if (empty($validation['sample_ids'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data tidak ditemukan.',
                ], 404);
            }

            $tren = $this->buildTrenByNoLhp($noLhp);

            return response()->json([
                'status' => true,
                'data' => [
                    'validation' => $validation,
                    'tren' => $tren,
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan: ' . $th->getMessage(),
                'line' => $th->getLine(),
            ], 500);
        }
    }

    public function getTrend(Request $request)
    {
        $noLhp = $request->cfr ?? $request->no_lhp;
        $data = $this->buildTrenByNoLhp($noLhp);

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    private function buildTrenByNoLhp(string $noLhp): array
    {
        $service = new TqcUlhBakuMutuValidationService();
        $orderDetails = $service->queryUlhSamples()
            ->where('cfr', $noLhp)
            ->orderBy('no_sampel')
            ->get()
            ->unique('no_sampel')
            ->values();

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $lingkunganHeader = LingkunganHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $lhpsHeaderIds = LhpsLingHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->pluck('id')->toArray();
            $lhpsDetail = LhpsLingDetail::whereIn('id_header', $lhpsHeaderIds)
                ->where('deskripsi_titik', $orderDetail->keterangan_1)
                ->pluck('hasil_uji')
                ->toArray();

            $titik = $orderDetail->keterangan_1
                ?: optional(DetailLingkunganHidup::where('no_sampel', $orderDetail->no_sampel)->first())->keterangan
                ?: '-';

            $data[] = array_merge(
                $orderDetail->toArray(),
                [
                    'history' => $lhpsDetail,
                    'hasil' => optional(WsValueUdara::where('no_sampel', $orderDetail->no_sampel)->orderByDesc('id')->first())->hasil1,
                    'analyst' => optional($lingkunganHeader)->created_by,
                    'approved_by' => optional($lingkunganHeader)->approved_by,
                    'titik' => $titik,
                    'titik_sampling' => $titik,
                ]
            );
        }

        return $data;
    }

    /**
     * Approve per No. LHP — jalur utama.
     * Juga menutup jalur lama approveData(id) / handleApproveSelected(list).
     */
    public function approveData(Request $request)
    {
        $noLhp = trim((string) ($request->no_lhp ?? $request->cfr ?? ''));

        if ($noLhp === '' && $request->filled('id')) {
            $od = OrderDetail::where('id', $request->id)->first();
            $noLhp = $od->cfr ?? '';
        }

        return $this->approveByNoLhp($request, $noLhp);
    }

    public function handleApproveSelected(Request $request)
    {
        DB::beginTransaction();
        try {
            $list = is_array($request->no_sampel_list) ? array_values(array_unique($request->no_sampel_list)) : [];
            if ($request->filled('no_sampel')) {
                $list = [trim((string) $request->no_sampel)];
            }
            if (count($list) !== 1) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Approve hanya berlaku untuk 1 sampel.',
                    'success' => false,
                ], 422);
            }

            $service = new TqcUlhBakuMutuValidationService();
            $samples = $service->queryUlhSamples()
                ->where('no_sampel', $list[0])
                ->lockForUpdate()
                ->get();

            if ($samples->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Sampel ' . $list[0] . ' tidak siap approve.',
                    'success' => false,
                ], 404);
            }

            $now = Carbon::now();
            foreach ($samples as $data) {
                $data->status = 2;
                $data->save();
                HistoryAppReject::insert([
                    'no_lhp' => $data->cfr,
                    'no_sampel' => $data->no_sampel,
                    'kategori_2' => $data->kategori_2,
                    'kategori_3' => $data->kategori_3,
                    'menu' => self::MENU,
                    'status' => 'approve',
                    'approved_at' => $now,
                    'approved_by' => $this->karyawan,
                ]);
            }

            DB::commit();
            return response()->json([
                'message' => 'Data berhasil diapprove.',
                'success' => true,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Terjadi kesalahan ' . $th->getMessage(),
                'success' => false,
            ], 500);
        }
    }

    private function approveByNoLhp(Request $request, string $noLhp)
    {
        DB::beginTransaction();
        try {
            $keterangan = isset($request->keterangan) ? trim((string) $request->keterangan) : '';

            if ($noLhp === '') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'No. LHP wajib diisi.',
                ], 422);
            }

            $service = new TqcUlhBakuMutuValidationService();
            $samples = $service->queryUlhSamples()
                ->where('cfr', $noLhp)
                ->lockForUpdate()
                ->get();

            if ($samples->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Tidak ada sampel siap approve untuk No. LHP ' . $noLhp,
                ], 404);
            }

            $validation = $service->validateByNoLhp($noLhp);

            if ($validation['requires_keterangan'] && $keterangan === '') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Keterangan wajib diisi karena terdapat parameter yang melampaui baku mutu.',
                ], 422);
            }

            TqcApproval::where('no_lhp', $noLhp)
                ->where('menu', self::MENU)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            TqcApproval::deactivateActive($noLhp, self::MENU, null);

            $now = Carbon::now();

            TqcApproval::create([
                'no_lhp' => $noLhp,
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => TqcApproval::KATEGORI_3_ULH,
                'menu' => self::MENU,
                'is_melebihi_baku_mutu' => (bool) $validation['is_melebihi_baku_mutu'],
                'detail_pelanggaran' => $validation['detail_pelanggaran'] ?: null,
                'keterangan' => $keterangan !== '' ? $keterangan : null,
                'approved_by' => $this->karyawan,
                'approved_at' => $now,
                'rejected_by' => null,
                'rejected_at' => null,
                'is_active' => true,
                'active_flag' => 1,
            ]);

            foreach ($samples as $data) {
                $data->status = 2;
                $data->save();

                HistoryAppReject::insert([
                    'no_lhp' => $data->cfr,
                    'no_sampel' => $data->no_sampel,
                    'kategori_2' => $data->kategori_2,
                    'kategori_3' => $data->kategori_3,
                    'menu' => self::MENU,
                    'status' => 'approve',
                    'approved_at' => $now,
                    'approved_by' => $this->karyawan,
                ]);
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'success' => true,
                'message' => 'Data TQC ULH No. LHP ' . $noLhp . ' berhasil diapprove (' . $samples->count() . ' sampel).',
                'data' => [
                    'no_lhp' => $noLhp,
                    'is_melebihi_baku_mutu' => $validation['is_melebihi_baku_mutu'],
                    'sample_count' => $samples->count(),
                ],
            ]);
        } catch (\Illuminate\Database\QueryException $qe) {
            DB::rollBack();
            if ((string) $qe->getCode() === '23000') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Approval untuk No. LHP ini sedang diproses. Silakan refresh dan coba lagi.',
                ], 409);
            }
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $qe->getMessage(),
            ], 500);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $th->getMessage(),
            ], 500);
        }
    }

    public function handleRejectSelected(Request $request)
    {
        DB::beginTransaction();
        try {
            $list = is_array($request->no_sampel_list) ? array_values(array_unique($request->no_sampel_list)) : [];
            if ($request->filled('no_sampel')) {
                $list = [trim((string) $request->no_sampel)];
            }
            if (count($list) !== 1) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Reject hanya berlaku untuk 1 sampel.',
                    'success' => false,
                ], 422);
            }

            $updated = OrderDetail::where('no_sampel', $list[0])
                ->where('kategori_3', TqcApproval::KATEGORI_3_ULH)
                ->where('status', 1)
                ->where('is_active', true)
                ->update(['status' => 0]);

            if ($updated < 1) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Sampel ' . $list[0] . ' tidak siap direject.',
                    'success' => false,
                ], 404);
            }

            DB::commit();
            return response()->json([
                'message' => 'Data berhasil direject.',
                'success' => true,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Terjadi kesalahan ' . $th->getMessage(),
                'success' => false,
            ], 500);
        }
    }

    /**
     * Preview hasil uji TQC Udara Ambient per no_sampel.
     *
     * Lookup Parameter, bakumutu, lapangan, dan template satuan
     * di-batch dulu (whereIn / keyBy), baru di-loop di memori.
     * Jangan query di dalam foreach — versi lama N+1 (~80 query) bikin endpoint >10 detik.
     *
     * Hasil WS diambil dari ws_udara / ws_value_linkungan. Kolom hasil mengikuti
     * template_satuan (kategori udara). MDL hanya untuk sumber non-subkontrak:
     * nilai subkontrak dari lab eksternal, jangan di-format "<MDL".
     */
    public function detail(Request $request)
    {
        try {
            $noSampel = $request->no_sampel;
            // Nama kolom approve tidak seragam antar tabel header.
            $selectWs = ['id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active'];
            $selectWsApproved = ['id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active'];
            $selectSubkontrak = ['id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'lhps as status', 'is_active'];

            $directData = DirectLainHeader::with(['ws_udara'])
                ->where('no_sampel', $noSampel)
                ->where('is_approve', 1)
                ->where('is_active', 1)
                ->where('status', 0)
                ->select($selectWs)
                ->addSelect(DB::raw("'direct' as data_type"))
                ->get();

            $lingkunganData = LingkunganHeader::with('ws_udara', 'ws_value_linkungan')
                ->where('no_sampel', $noSampel)
                ->where('is_approved', 1)
                ->where('is_active', 1)
                ->where('status', 0)
                ->select($selectWsApproved)
                ->addSelect(DB::raw("'lingkungan' as data_type"))
                ->get();

            $subkontrak = Subkontrak::with(['ws_value_linkungan'])
                ->where('no_sampel', $noSampel)
                ->where('is_approve', 1)
                ->where('is_active', 1)
                ->select($selectSubkontrak)
                ->addSelect(DB::raw("'subKontrak' as data_type"))
                ->get();

            $partikulat = PartikulatHeader::with(['ws_udara'])
                ->where('no_sampel', $noSampel)
                ->where('is_approve', 1)
                ->where('is_active', 1)
                ->select($selectWs)
                ->addSelect(DB::raw("'partikulat' as data_type"))
                ->get();

            $sourceLabels = [
                'lingkungan' => 'Lingkungan',
                'subKontrak' => 'Subkontrak',
                'direct' => 'Direct Lain',
                'partikulat' => 'Partikulat',
            ];

            $processedData = collect()
                ->merge($lingkunganData)
                ->merge($subkontrak)
                ->merge($directData)
                ->merge($partikulat)
                ->map(function ($item) use ($sourceLabels) {
                    $item->source = $sourceLabels[$item->data_type] ?? null;
                    return $item;
                });

            // Satu query per lookup, keyed by nama parameter — dipakai di loop tanpa DB.
            $parameterNames = $processedData->pluck('parameter')->filter()->unique()->values();
            // Direct/lingkungan biasanya sudah punya id_parameter; subkontrak/partikulat sering tidak.
            $missingParameterIds = $processedData
                ->filter(fn ($item) => empty($item->id_parameter))
                ->pluck('parameter')
                ->filter()
                ->unique()
                ->values();

            $parameterIdByName = $missingParameterIds->isEmpty()
                ? collect()
                : Parameter::where('id_kategori', 4)
                    ->where('is_active', true)
                    ->whereIn('nama_lab', $missingParameterIds)
                    ->pluck('id', 'nama_lab');

            $resolvedParameterIds = $processedData->map(function ($item) use ($parameterIdByName) {
                if (!empty($item->id_parameter)) {
                    return $item->id_parameter;
                }

                return $parameterIdByName[$item->parameter] ?? null;
            })->filter()->unique()->values();

            $mdlUdara = MdlUdaraService::loadForParameterIds($resolvedParameterIds);

            $durasiLapangan = $parameterNames->isEmpty()
                ? collect()
                : DetailLingkunganHidup::where('no_sampel', $noSampel)
                    ->whereIn('parameter', $parameterNames)
                    ->pluck('durasi_pengambilan', 'parameter');

            $bakuMutuByParameter = (new TqcUlhBakuMutuValidationService())->loadBakuMutuByParameter(
                $request->regulasi, $parameterNames, $durasiLapangan
            );

            // Ganti HelperSatuan::udara() per baris (1 query/satuan) dengan map satuan → column_number.
            $satuanColumnByName = TemplateSatuan::where('kategori', 'udara')
                ->where('is_active', true)
                ->get(['satuan', 'column_number'])
                ->pluck('column_number', 'satuan');

            $wsLingkunganMin = (int) config('column_ws.ws_value_lingkungan.min');
            $wsLingkunganMax = (int) config('column_ws.ws_value_lingkungan.max');
            $wsUdaraMin = (int) config('column_ws.ws_value_udara.min');
            $wsUdaraMax = (int) config('column_ws.ws_value_udara.max');

            foreach ($processedData as $item) {
                $bakuMutu = $bakuMutuByParameter->get($item->parameter);
                $parameterId = $item->id_parameter ?: ($parameterIdByName[$item->parameter] ?? null);

                $item->durasi = $durasiLapangan->get($item->parameter) ?? $bakuMutu->durasi_pengukuran ?? null;
                $item->satuan = $bakuMutu->satuan ?? null;
                $item->baku_mutu = $bakuMutu->baku_mutu ?? null;
                $item->method = $bakuMutu->method ?? null;
                $item->nama_header = $bakuMutu->nama_header ?? null;

                $hasil = $item->ws_udara ?? $item->ws_value_linkungan ?? null;
                if ($hasil == null) {
                    $item->nilai_uji = '-';
                    continue;
                }

                $index = $item->satuan !== null && $item->satuan !== ''
                    ? ($satuanColumnByName[$item->satuan] ?? null)
                    : null;
                $nilai = $this->pickNilaiUjiFromWs(
                    $hasil->toArray(),
                    $index,
                    $wsLingkunganMin,
                    $wsLingkunganMax,
                    $wsUdaraMin,
                    $wsUdaraMax
                );

                // Subkontrak: hasil lab luar, skip MDL. Sumber lain: angka di bawah MDL jadi "<{mdl}".
                $item->nilai_uji = $item->data_type === 'subKontrak'
                    ? $nilai
                    : MdlUdaraService::formatHasilUjiForDisplay($nilai, (int) ($index ?: 1), $parameterId, $mdlUdara);
            }

            return DataTables::of($processedData)->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    /**
     * Ambil satu nilai hasil dari baris WS (ws_udara / ws_value_lingkungan).
     *
     * Prioritas: faktor koreksi dulu, baru hasil mentah.
     * $index dari template_satuan.column_number (mg/m³=17, µg/m³=16, BDS=15).
     * Kalau satuan tidak ketemu, scan kolom C / hasil sampai ada yang terisi.
     * Fallback 15/16/17 mengikuti konvensi kolom lama, jangan diubah tanpa cek data historis.
     */
    private function pickNilaiUjiFromWs(array $hasil, $index, int $lingkunganMin, int $lingkunganMax, int $udaraMin, int $udaraMax)
    {
        $filled = function (array $row, string $key) {
            return isset($row[$key]) && $row[$key] !== null;
        };

        if ($index == null) {
            for ($i = $lingkunganMin; $i <= $lingkunganMax; $i++) {
                $key = $i === 0 ? 'f_koreksi_c' : "f_koreksi_c$i";
                if ($filled($hasil, $key)) {
                    return $hasil[$key];
                }
            }
            for ($i = $lingkunganMin; $i <= $lingkunganMax; $i++) {
                $key = $i === 0 ? 'C' : "C$i";
                if ($filled($hasil, $key)) {
                    return $hasil[$key];
                }
            }
            for ($i = $udaraMin; $i <= $udaraMax; $i++) {
                $key = "f_koreksi_$i";
                if ($filled($hasil, $key)) {
                    return $hasil[$key];
                }
            }
            for ($i = $udaraMin; $i <= $udaraMax; $i++) {
                $key = "hasil$i";
                if ($filled($hasil, $key)) {
                    return $hasil[$key];
                }
            }

            return null;
        }

        $candidates = [
            "f_koreksi_c$index",
            "C$index",
            "f_koreksi_$index",
            "hasil$index",
        ];

        if ((int) $index === 17) {
            $candidates = array_merge($candidates, ['f_koreksi_c2', 'C2', 'f_koreksi_2', 'hasil2']);
        } elseif ((int) $index === 16) {
            $candidates = array_merge($candidates, ['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1']);
        } elseif ((int) $index === 15) {
            $candidates = array_merge($candidates, ['f_koreksi_c3', 'C3', 'f_koreksi_3', 'hasil3']);
        } else {
            $candidates = array_merge($candidates, ['f_koreksi_c1', 'C1', 'f_koreksi_1', 'hasil1']);
        }

        foreach ($candidates as $key) {
            if ($filled($hasil, $key)) {
                return $hasil[$key];
            }
        }

        return '-';
    }

    public function detailLapangan(Request $request)
    {
        try {
            $data = DetailLingkunganHidup::where('no_sampel', $request->no_sampel)->first();
            if ($data) {
                return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
            }
            return response()->json(['message' => 'Data lapangan tidak ditemukan', 'success' => false, 'status' => 404]);
        } catch (\Exception $ex) {
            return response()->json(['message' => $ex->getMessage(), 'success' => false], 500);
        }
    }
}
