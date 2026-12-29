<?php

namespace App\Http\Controllers\api;

use App\Models\HistoryAppReject;
use App\Models\OrderDetail;
use App\Models\SampelDiantar;
use App\Models\LhpsAirHeader;
use App\Models\HistoryWsValueAir;
use App\Models\TqcApproval;
use App\Services\TqcBakuMutuValidationService;
use App\Models\WsFinalApprovalHeader;
use App\Models\WsFinalApprovalDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class TqcAirController extends Controller
{
    private const MENU = TqcApproval::MENU_AIR;
    /**
     * true  = preview TQC Air: Hasil hanya dari ws_final_approval_detail
     * false = kembali ke logic lama (worksheet + lapangan)
     * Setelah disetujui tinggal biarkan true, lalu hapus method backup.
     */
    private const USE_WS_FINAL_APPROVAL_PREVIEW = true;

    public function index(Request $request)
    {
        $data = OrderDetail::with('wsValueAir', 'dataLapanganAir')
            ->where('is_active', true)
            ->where('status', 1)
            ->where('kategori_2', '1-Air')
            ->orderBy('id', 'desc')
            ->get();

        $data->each(function ($item) {
            $query = SampelDiantar::with('detail')
                ->where('no_order', $item->no_order);

            if (!empty($item->periode)) {
                $query->where('periode_kontrak', $item->periode);
            }

            $item->setRelation(
                'sampelDiantar',
                $query->first()
            );
        });

        return Datatables::of($data)->make(true);
    }

    /**
     * Preview validasi baku mutu untuk form approval per No. LHP.
     */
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

            $service = new TqcBakuMutuValidationService();
            $result = $service->validateByNoLhp($noLhp, '1-Air');

            if (empty($result['sample_ids'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Tidak ada sampel TQC Air siap approve untuk No. LHP tersebut.',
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

    /**
     * Detail hasil pengujian + baku mutu untuk satu sampel.
     */
    public function detailHasil(Request $request)
    {
        try {
            $order = OrderDetail::with('wsValueAir', 'dataLapanganAir')
                ->where('is_active', true)
                ->where('no_sampel', $request->no_sampel)
                ->first();

            if (!$order) {
                return response()->json([
                    'status' => false,
                    'message' => 'Data sampel tidak ditemukan.',
                ], 404);
            }

            $service = new TqcBakuMutuValidationService();
            $validation = $service->validateOrderDetail($order);
            $tren = $this->buildTrenData($order);

            return response()->json([
                'status' => true,
                'data' => [
                    'order' => [
                        'id' => $order->id,
                        'no_sampel' => $order->no_sampel,
                        'no_lhp' => $order->cfr,
                        'nama_perusahaan' => $order->nama_perusahaan,
                        'konsultan' => $order->konsultan,
                        'no_quotation' => $order->no_quotation,
                        'no_order' => $order->no_order,
                        'kategori_1' => $order->kategori_1,
                        'kategori_2' => $order->kategori_2,
                        'kategori_3' => $order->kategori_3,
                        'parameter' => json_decode($order->parameter ?? '[]', true),
                        'regulasi' => $validation['regulasi'],
                    ],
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

    /**
     * Approve per No. LHP dengan validasi baku mutu + transaksi atomik.
     */
    public function approveData(Request $request)
    {
        DB::beginTransaction();
        try {
            $noLhp = trim((string) ($request->no_lhp ?? $request->cfr ?? ''));
            $keterangan = isset($request->keterangan) ? trim((string) $request->keterangan) : '';

            if ($noLhp === '') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'No. LHP wajib diisi.',
                ], 422);
            }

            $samples = OrderDetail::where('is_active', true)
                ->where('status', 1)
                ->where('kategori_2', '1-Air')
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

            $service = new TqcBakuMutuValidationService();
            $validation = $service->validateByNoLhp($noLhp, '1-Air');

            if ($validation['requires_keterangan'] && $keterangan === '') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Keterangan wajib diisi karena terdapat parameter yang melampaui baku mutu.',
                ], 422);
            }

            // Kunci approval aktif yang sudah ada (cegah race condition)
            TqcApproval::where('no_lhp', $noLhp)
                ->where('menu', self::MENU)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            TqcApproval::deactivateActive($noLhp, self::MENU, null);

            $first = $samples->first();
            $now = Carbon::now();

            TqcApproval::create([
                'no_lhp' => $noLhp,
                'kategori_2' => $first->kategori_2,
                'kategori_3' => $first->kategori_3,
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
                'message' => 'Data TQC No. LHP ' . $noLhp . ' berhasil diapprove (' . $samples->count() . ' sampel).',
                'data' => [
                    'no_lhp' => $noLhp,
                    'is_melebihi_baku_mutu' => $validation['is_melebihi_baku_mutu'],
                    'sample_count' => $samples->count(),
                ],
            ]);
        } catch (\Illuminate\Database\QueryException $qe) {
            DB::rollBack();

            // Unique constraint bentrok = request bersamaan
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

            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Data tidak ditemukan.',
            ], 404);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $th->getMessage()
            ]);
        }
    }

    public function trenData(Request $request)
    {
        try {
            $data_order = OrderDetail::where('no_sampel', $request->no_sampel)
                ->where('is_active', true)
                ->first();

            if ($data_order == null) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Data tidak ditemukan',
                ], 404);
            }

            $data = $this->buildTrenData($data_order);

            return response()->json([
                'status' => 'true',
                'data' => $data
            ], 201);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => 'error',
                'message' => 'Terjadi kesalahan ' . $th->getMessage()
            ]);
        }
    }

    /**
     * Preview TQC Air dari snapshot WS Final.
     * Hasil diambil hanya dari ws_final_approval_detail.
     */
    private function buildTrenDataFromWsFinalApproval(OrderDetail $dataOrder): array
    {
        $dataLhps = LhpsAirHeader::with('lhpsAirDetail')
            ->where('nama_pelanggan', $dataOrder->nama_perusahaan)
            ->where('sub_kategori', explode('-', $dataOrder->kategori_3)[1] ?? '')
            ->where('deskripsi_titik', 'like', '%' . $dataOrder->keterangan_1 . '%')
            ->whereNotNull('tanggal_sampling')
            ->when($dataOrder->tanggal_terima != null, fn($query) => $query->where('tanggal_sampling', '<=', $dataOrder->tanggal_terima))
            ->where('is_active', true)
            ->get();

        $header = $this->findWsFinalApprovalHeader($dataOrder);
        $snapshot = [];
        if ($header) {
            $details = WsFinalApprovalDetail::where('ws_final_approval_header_id', $header->id)
                ->where('no_sampel', $dataOrder->no_sampel)
                ->whereNotNull('snapshot')
                ->when(
                    Schema::hasColumn('ws_final_approval_detail', 'is_active'),
                    fn ($query) => $query->where('is_active', true)
                )
                ->orderBy('id')
                ->get();

            foreach ($details as $detail) {
                $content = $detail->snapshot;
                if (is_string($content)) {
                    $content = json_decode($content, true);
                } elseif (is_object($content)) {
                    $content = json_decode(json_encode($content), true);
                }

                if (!is_array($content) || $content === []) {
                    continue;
                }

                $snapshotParameter = trim((string) ($content['parameter'] ?? ''));
                if ($snapshotParameter === '') {
                    $snapshotParameter = trim((string) ($detail->parameter_lab ?? ''));
                }
                $row = [
                    'content' => $content,
                    'approved_by' => $detail->approved_by,
                ];
                foreach ([$snapshotParameter, trim((string) ($detail->parameter_lab ?? ''))] as $name) {
                    $key = mb_strtolower($name);
                    if ($key !== '') {
                        $snapshot[$key] = $row;
                    }
                }
            }
        }

        $data = [];
        foreach (json_decode($dataOrder->parameter ?? '[]', true) ?: [] as $value) {
            $parameter = explode(';', $value)[1] ?? $value;
            $key = mb_strtolower(trim((string) $parameter));
            $snapshotRow = $snapshot[$key] ?? null;
            $content = $snapshotRow['content'] ?? [];

            $hasilValue = $content['hasil'] ?? '';
            $hasil = is_array($hasilValue) ? json_encode($hasilValue, JSON_UNESCAPED_UNICODE) : trim((string) $hasilValue);

            $decoded = null;
            if (is_array($hasilValue)) {
                $decoded = $hasilValue;
            } elseif ($hasil !== '' && ($hasil[0] === '[' || $hasil[0] === '{')) {
                $parsed = json_decode($hasil, true);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            }

            $addBy = trim((string) ($content['analyst'] ?? ''));
            $approveBy = $snapshotRow ? trim((string) ($snapshotRow['approved_by'] ?? '')) : '';

            $trend = [];
            if ($dataLhps->isNotEmpty()) {
                foreach ($dataLhps as $value3) {
                    if ($value3->lhpsAirDetail != null) {
                        foreach ($value3->lhpsAirDetail as $value4) {
                            if ($value4->parameter_lab == $parameter) {
                                array_push($trend, $value4->hasil_uji);
                            }
                        }
                    }
                }
            }

            array_push($data, (object) [
                'no_sample' => $dataOrder->no_sampel,
                'parameter' => $snapshotRow ? ($content['parameter'] ?? $parameter) : $parameter,
                'add_by' => $addBy,
                'approve_by' => $approveBy,
                'hasil1' => $decoded ? '' : $hasil,
                'hasil2' => '',
                'hasil3' => '',
                'hasil_koreksi' => '',
                'trend_hasil' => $trend,
                'hasil_json' => $decoded
            ]);
        }

        return $data;
    }

    private function buildTrenData(OrderDetail $data_order): array
    {
        if (self::USE_WS_FINAL_APPROVAL_PREVIEW && $data_order->kategori_2 === '1-Air') {
            return (int) $data_order->status === 1
                ? $this->buildTrenDataFromWsFinalApproval($data_order)
                : [];
        }

        $data_order->loadMissing(['wsValueAir', 'dataLapanganAir']);
        $dataLhps = LhpsAirHeader::with('lhpsAirDetail')
            ->where('nama_pelanggan', $data_order->nama_perusahaan)
            ->where('sub_kategori', explode('-', $data_order->kategori_3)[1] ?? '')
            ->where('deskripsi_titik', 'like', '%' . $data_order->keterangan_1 . '%')
            ->whereNotNull('tanggal_sampling')
            ->when($data_order->tanggal_terima != null, fn($query) => $query->where('tanggal_sampling', '<=', $data_order->tanggal_terima))
            ->where('is_active', true)
            ->get();

        $data = [];
        $parameterList = json_decode($data_order->parameter ?? '[]', true) ?: [];

        foreach ($parameterList as $value) {
            $hasil1 = '';
            $hasil2 = '';
            $hasil3 = '';
            $add_by = '';
            $approve_by = '';
            $hasil_koreksi = '';
            $hasil_json = '';

            $parameter = explode(';', $value)[1] ?? explode(';', $value)[0];
            if ($data_order->wsValueAir != null) {
                foreach ($data_order->wsValueAir as $value2) {
                    if ($value2->id_colorimetri != null && $value2->colorimetri && $value2->colorimetri->parameter == $parameter && $value2->colorimetri->lhps == 1) {
                        $hasil1 = $value2->hasil;
                        $hasil2 = $value2->hasil_2;
                        $hasil3 = $value2->hasil_3;
                        $hasil_koreksi = $value2->faktor_koreksi;
                        $add_by = $value2->colorimetri->created_by;
                        $approve_by = $value2->colorimetri->approved_by;
                        $hasil_json = $value2->hasil_json;
                    } else if ($value2->id_gravimetri != null && $value2->gravimetri && $value2->gravimetri->parameter == $parameter && $value2->gravimetri->lhps == 1) {
                        $hasil1 = $value2->hasil;
                        $hasil2 = $value2->hasil_2;
                        $hasil3 = $value2->hasil_3;
                        $hasil_koreksi = $value2->faktor_koreksi;
                        $add_by = $value2->gravimetri->created_by;
                        $approve_by = $value2->gravimetri->approved_by;
                        $hasil_json = $value2->hasil_json;
                    } else if ($value2->id_titrimetri != null && $value2->titrimetri && $value2->titrimetri->parameter == $parameter && $value2->titrimetri->lhps == 1) {
                        $hasil1 = $value2->hasil;
                        $hasil2 = $value2->hasil_2;
                        $hasil3 = $value2->hasil_3;
                        $hasil_koreksi = $value2->faktor_koreksi;
                        $add_by = $value2->titrimetri->created_by;
                        $approve_by = $value2->titrimetri->approved_by;
                        $hasil_json = $value2->hasil_json;
                    } else if ($value2->id_subkontrak != null && $value2->subkontrak && $value2->subkontrak->parameter == $parameter && $value2->subkontrak->lhps == 1) {
                        $hasil1 = $value2->hasil;
                        $hasil2 = $value2->hasil_2;
                        $hasil3 = $value2->hasil_3;
                        $hasil_koreksi = $value2->faktor_koreksi;
                        $add_by = $value2->subkontrak->created_by;
                        $approve_by = $value2->subkontrak->approved_by;
                        $hasil_json = $value2->hasil_json;
                    }
                }
            }

            if ($data_order->dataLapanganAir != null) {
                if ($parameter == 'Suhu' || $parameter == 'Suhu (NA)') {
                    $hasil1 = $data_order->dataLapanganAir->suhu_air;
                } else if ($parameter == 'pH') {
                    $hasil1 = $data_order->dataLapanganAir->ph;
                }
            }

            $trend = [];
            if ($dataLhps->isNotEmpty()) {
                foreach ($dataLhps as $value3) {
                    if ($value3->lhpsAirDetail != null) {
                        foreach ($value3->lhpsAirDetail as $value4) {
                            if ($value4->parameter_lab == $parameter) {
                                $trend[] = $value4->hasil_uji;
                            }
                        }
                    }
                }
            }

            $data[] = (object) [
                'no_sample' => $data_order->no_sampel,
                'parameter' => $parameter,
                'add_by' => $add_by,
                'approve_by' => $approve_by,
                'hasil1' => $hasil1,
                'hasil2' => $hasil2,
                'hasil3' => $hasil3,
                'hasil_koreksi' => $hasil_koreksi,
                'trend_hasil' => $trend,
                'hasil_json' => $hasil_json != '' ? json_decode($hasil_json, true) : null
            ];
        }

        return $data;
    }

    private function findWsFinalApprovalHeader(OrderDetail $dataOrder)
    {
        $hasNoSampel = Schema::hasColumn('ws_final_approval_header', 'no_sampel');
        $hasNoLhp = Schema::hasColumn('ws_final_approval_header', 'no_lhp');

        if ($hasNoSampel && !empty($dataOrder->no_sampel)) {
            $header = WsFinalApprovalHeader::where('no_sampel', $dataOrder->no_sampel)->first();
            if ($header) {
                return $header;
            }
        }

        if ($hasNoLhp && !empty($dataOrder->cfr)) {
            $header = WsFinalApprovalHeader::where('no_lhp', $dataOrder->cfr)->first();
            if ($header) {
                return $header;
            }
        }

        if ($hasNoLhp && !empty($dataOrder->no_sampel) && $dataOrder->no_sampel !== $dataOrder->cfr) {
            return WsFinalApprovalHeader::where('no_lhp', $dataOrder->no_sampel)->first();
        }

        return null;
    }

    public function getHistoryHasil(Request $request)
    {
        $data = HistoryWsValueAir::where('no_sampel', $request->no_sampel)
            ->where('parameter', $request->parameter)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'data' => $data,
            'success' => true,
            'message' => 'Data berhasil diambil'
        ], 200);
    }
}
