<?php

namespace App\Http\Controllers\api;

use App\Helpers\HelperSatuan;
use App\Http\Controllers\Controller;
use App\Models\DataLapanganEmisiCerobong;
use App\Models\EmisiCerobongHeader;
use App\Models\HistoryAppReject;
use App\Models\IsokinetikHeader;
use App\Models\MasterBakumutu;
use App\Models\MdlEmisi;
use App\Models\OrderDetail;
use App\Models\TqcApproval;
use App\Services\TqcEmisiBakuMutuValidationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\DataTables;

class TqcEmisiSumberTidakBergerakIsokinetikController extends Controller
{
    private const MENU = TqcApproval::MENU_EMISI_ISO;

    public function index()
    {
        $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);

        $data = $service->querySamples()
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
                            AND od.kategori_2 = ?
                            AND (
                                od.kategori_3 = ?
                                OR (od.kategori_3 = ? AND od.parameter LIKE '%Iso-%')
                            )
                            AND od.{$name} LIKE ?
                        )", [
                            TqcApproval::KATEGORI_2_EMISI,
                            TqcApproval::KATEGORI_3_EMISI_ISO,
                            TqcApproval::KATEGORI_3_EMISI_STB,
                            "%{$search}%",
                        ]);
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
                return response()->json(['status' => false, 'message' => 'No. LHP wajib diisi.'], 422);
            }

            $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);
            $result = $service->validateByNoLhp($noLhp);

            if (empty($result['sample_ids'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Tidak ada sampel TQC Emisi Isokinetik siap approve untuk No. LHP tersebut.',
                ], 404);
            }

            return response()->json(['status' => true, 'data' => $result]);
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
                return response()->json(['status' => false, 'message' => 'No. LHP wajib diisi.'], 422);
            }

            $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);
            $validation = $service->validateByNoLhp($noLhp);

            if (empty($validation['sample_ids'])) {
                return response()->json(['status' => false, 'message' => 'Data tidak ditemukan.'], 404);
            }

            return response()->json([
                'status' => true,
                'data' => [
                    'validation' => $validation,
                    'tren' => $this->buildTrenByNoLhp($noLhp),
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
        return response()->json([
            'data' => $this->buildTrenByNoLhp((string) $noLhp),
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    private function buildTrenByNoLhp(string $noLhp): array
    {
        $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);
        $orderDetails = $service->querySamples()->where('cfr', $noLhp)->get();

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $lapangan = DataLapanganEmisiCerobong::where('no_sampel', $orderDetail->no_sampel)->first();
            $header = IsokinetikHeader::where('no_sampel', $orderDetail->no_sampel)->first()
                ?: EmisiCerobongHeader::where('no_sampel', $orderDetail->no_sampel)->first();

            $data[] = array_merge($orderDetail->toArray(), [
                'history' => [],
                'hasil' => null,
                'sampler' => optional($lapangan)->created_by,
                'approved_by' => optional($header)->approved_by,
                'titik_sampling' => $orderDetail->keterangan_1
                    ?: optional($lapangan)->titik_koordinat
                    ?: optional($lapangan)->keterangan
                    ?: '-',
                'data_lapangan_emisi_cerobong' => $lapangan,
            ]);
        }

        return $data;
    }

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
        $noLhp = trim((string) ($request->no_lhp ?? $request->cfr ?? ''));

        if ($noLhp === '' && $request->filled('no_sampel_list')) {
            $list = is_array($request->no_sampel_list) ? $request->no_sampel_list : [];
            $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);
            $first = $service->querySamples()->whereIn('no_sampel', $list)->first();
            $noLhp = $first->cfr ?? '';
        }

        return $this->approveByNoLhp($request, $noLhp);
    }

    private function approveByNoLhp(Request $request, string $noLhp)
    {
        DB::beginTransaction();
        try {
            $keterangan = isset($request->keterangan) ? trim((string) $request->keterangan) : '';

            if ($noLhp === '') {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'No. LHP wajib diisi.'], 422);
            }

            $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);
            $samples = $service->querySamples()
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
            $first = $samples->first();

            TqcApproval::create([
                'no_lhp' => $noLhp,
                'kategori_2' => TqcApproval::KATEGORI_2_EMISI,
                'kategori_3' => $first->kategori_3 ?? TqcApproval::KATEGORI_3_EMISI_ISO,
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
                'message' => 'Data TQC Emisi Isokinetik No. LHP ' . $noLhp . ' berhasil diapprove (' . $samples->count() . ' sampel).',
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
            $list = is_array($request->no_sampel_list) ? $request->no_sampel_list : [];
            if (empty($list)) {
                DB::rollBack();
                return response()->json(['message' => 'Pilih sampel untuk direject.', 'success' => false], 422);
            }

            $service = new TqcEmisiBakuMutuValidationService(TqcEmisiBakuMutuValidationService::MODE_ISO);
            $ids = $service->querySamples()->whereIn('no_sampel', $list)->pluck('id');

            OrderDetail::whereIn('id', $ids)->update(['status' => 0]);

            DB::commit();
            return response()->json(['message' => 'Data berhasil direject.', 'success' => true], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Terjadi kesalahan ' . $th->getMessage(),
                'success' => false,
            ], 500);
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
                    'message' => 'Data tqc no sample ' . $data->no_sampel . ' berhasil direject',
                ]);
            }
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $th->getMessage(),
            ]);
        }
    }

    public function detail(Request $request)
    {
        try {
            $parameter = OrderDetail::where('no_sampel', $request->no_sampel)
                ->where('is_active', true)
                ->first()->parameter;

            $parameterArray = json_decode($parameter, true);
            $parameterNames = array_map(function ($param) {
                $parts = explode(';', $param);
                return trim(end($parts));
            }, $parameterArray);

            $cerobong = EmisiCerobongHeader::with(['ws_value_cerobong'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approved', 1)
                ->where('status', 0)
                ->whereIn('parameter', $parameterNames)
                ->get();

            $isokinetik = IsokinetikHeader::with(['ws_value'])
                ->where('no_sampel', $request->no_sampel)
                ->where('is_approved', 1)
                ->where('status', 0)
                ->whereIn('parameter', $parameterNames)
                ->get();

            $data = $cerobong->merge($isokinetik);

            $id_regulasi = $request->regulasi;
            $getSatuan = new HelperSatuan;

            $parameters = collect(json_decode($parameter))->map(fn($item) => ['id' => explode(';', $item)[0], 'parameter' => explode(';', $item)[1]]);
            $mdlEmisi = MdlEmisi::whereIn('parameter_id', $parameters->pluck('id'))->get();

            $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlEmisi) {
                if ($hasilUji && $hasilUji !== '-' && !str_contains($hasilUji, '<')) {
                    $colToSearch = 'C' . ($index ?: 1);
                    $mdlRow = $mdlEmisi->where('parameter_id', $parameterId)->whereNotNull($colToSearch)->first();
                    if ($mdlRow && (float) $mdlRow->$colToSearch > (float) $hasilUji) {
                        $hasilUji = '<' . $mdlRow->$colToSearch;
                    }
                }
                return $hasilUji;
            };

            foreach ($data as $item) {
                $dataLapangan = DataLapanganEmisiCerobong::where('no_sampel', $item->no_sampel)
                    ->select('waktu_pengambilan')
                    ->first();
                $bakuMutu = MasterBakumutu::where('id_parameter', $item->id_parameter)
                    ->where('id_regulasi', $id_regulasi)
                    ->where('is_active', 1)
                    ->select('baku_mutu', 'satuan', 'method', 'nama_header')
                    ->first();
                $item->durasi = $dataLapangan->waktu_pengambilan ?? null;
                $item->satuan = $bakuMutu->satuan ?? null;
                $item->baku_mutu = $bakuMutu->baku_mutu ?? null;
                $item->method = $bakuMutu->method ?? null;
                $item->nama_header = $bakuMutu->nama_header ?? null;

                $index = $getSatuan->emisi($item->satuan);
                $ws = $item->ws_value_cerobong ?? $item->ws_value ?? null;
                if (!$ws) {
                    $item->nilai_uji = '-';
                    continue;
                }

                $ws = $ws->toArray();
                $nilai = null;

                if ($index === null || $index === '') {
                    for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
                        $key = $i === 0 ? 'f_koreksi_c' : "f_koreksi_c$i";
                        if (!empty($ws[$key])) {
                            $nilai = $ws[$key];
                            break;
                        }
                    }
                    if (empty($nilai)) {
                        for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
                            $key = $i === 0 ? 'C' : "C$i";
                            if ($i === 3) {
                                $nilai = !empty($ws[$key]) ? $ws[$key] : ($ws['C3_persen'] ?? null);
                            } elseif (!empty($ws[$key])) {
                                $nilai = $ws[$key];
                            }
                            if (!empty($nilai)) {
                                break;
                            }
                        }
                    }
                    if (empty($nilai) && !empty($ws['hasil_isokinetik'])) {
                        $nilai = $ws['hasil_isokinetik'];
                    }
                    $nilai = $nilai ?? '-';
                } else {
                    $nilai = $ws["f_koreksi_c$index"] ?? $ws["C$index"] ?? '-';
                }

                $item->nilai_uji = $getHasilUji($index, $item->id_parameter, $nilai);
            }

            return Datatables::of($data)->make(true);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 401);
        }
    }

    public function detailLapangan(Request $request)
    {
        try {
            $data = DataLapanganEmisiCerobong::where('no_sampel', $request->no_sampel)->first();
            if ($data) {
                return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
            }
            return response()->json(['message' => 'Data lapangan tidak ditemukan', 'success' => false, 'status' => 404]);
        } catch (\Exception $ex) {
            return response()->json(['message' => $ex->getMessage(), 'success' => false], 500);
        }
    }
}
