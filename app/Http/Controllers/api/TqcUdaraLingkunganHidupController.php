<?php

namespace App\Http\Controllers\api;

use App\Models\DetailLingkunganHidup;
use App\Models\DirectLainHeader;
use App\Models\HistoryAppReject;

use App\Models\LingkunganHeader;
use App\Models\PartikulatHeader;
use App\Models\MasterBakumutu;
use App\Models\OrderDetail;


use App\Models\Subkontrak;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Models\Parameter;
use App\Models\TemplateSatuan;
use App\Services\MdlUdaraService;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class TqcUdaraLingkunganHidupController extends Controller

{
    public function index(Request $request)
    {
        $data = OrderDetail::where('is_active', true)
            ->where('status', 1)
            ->where('kategori_2', '4-Udara')
            ->whereIn('kategori_3', ["11-Udara Ambient"])
            ->orderBy('tanggal_terima');

        return Datatables::of($data)->make(true);
    }

    public function approveData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = OrderDetail::where('id', $request->id)->first();
            if ($data) {
                $data->status = 2;
                $data->save();
                HistoryAppReject::insert([
                    'no_lhp' => $data->cfr,
                    'no_sampel' => $data->no_sampel,
                    'kategori_2' => $data->kategori_2,
                    'kategori_3' => $data->kategori_3,
                    'menu' => 'TQC Udara',
                    'status' => 'approve',
                    'approved_at' => Carbon::now(),
                    'approved_by' => $this->karyawan
                ]);
                DB::commit();
                return response()->json([
                    'status' => 'success',
                    'message' => 'Data tqc no sample ' . $data->no_sampel . ' berhasil diapprove'
                ]);
            }
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $th->getMessage()
            ]);
        }
    }

    public function rejectData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = OrderDetail::where('id', $request->id)->first();
            if ($data) {
                $data->status = 0;
                $data->save();
                DB::commit();
                return response()->json([
                    'status' => 'success',
                    'message' => 'Data tqc no sample ' . $data->no_sampel . ' berhasil direject'
                ]);
            }
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $th->getMessage()
            ]);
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
                ->where('status', 0)
                ->where('is_active', 1)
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
                ->select($selectSubkontrak)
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

            $bakuMutuByParameter = $parameterNames->isEmpty()
                ? collect()
                : MasterBakumutu::where('id_regulasi', $request->regulasi)
                    ->where('is_active', 1)
                    ->whereIn('parameter', $parameterNames)
                    ->get(['parameter', 'baku_mutu', 'satuan', 'method', 'nama_header'])
                    ->keyBy('parameter');

            $lapanganByParameter = $parameterNames->isEmpty()
                ? collect()
                : DetailLingkunganHidup::where('no_sampel', $noSampel)
                    ->whereIn('parameter', $parameterNames)
                    ->get(['parameter', 'durasi_pengambilan'])
                    ->keyBy('parameter');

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
                $dataLapangan = $lapanganByParameter->get($item->parameter);
                $parameterId = $item->id_parameter ?: ($parameterIdByName[$item->parameter] ?? null);

                $item->durasi = $dataLapangan->durasi_pengambilan ?? null;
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

            return Datatables::of($processedData)->make(true);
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
            } else {
                return response()->json(['message' => 'Data lapangan tidak ditemukan', 'success' => false, 'status' => 404]);
            }
        } catch (\Exception $ex) {
            dd($ex);
        }
    }

    public function handleApproveSelected(Request $request)
    {
        DB::beginTransaction();
        try {
            OrderDetail::whereIn('no_sampel', $request->no_sampel_list)
                ->update([
                    'status' => 2,
                ]);

            DB::commit();
            return response()->json([
                'message' => 'Data berhasil diapprove.',
                'success' => true,
                'status' => 200,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mengapprove data: ' . $th->getMessage(),
                'success' => false,
                'status' => 500,
            ], 500);
        }
    }

    public function handleRejectSelected(Request $request)
    {
        DB::beginTransaction();
        try {

            OrderDetail::whereIn('no_sampel', $request->no_sampel_list)
                ->update([
                    'status' => 0,
                ]);

            DB::commit();
            return response()->json([
                'message' => 'Data berhasil direject.',
                'success' => true,
                'status' => 200,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mereject data: ' . $th->getMessage(),
                'success' => false,
                'status' => 500,
            ], 500);
        }
    }
}
