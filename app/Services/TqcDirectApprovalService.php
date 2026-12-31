<?php

namespace App\Services;

use App\Models\HistoryAppReject;
use App\Models\OrderDetail;
use App\Models\TqcApproval;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class TqcDirectApprovalService
{
    private string $menu;
    private TqcDirectBakuMutuValidationService $validation;
    private $karyawan;

    public function __construct(string $menu, $karyawan = null)
    {
        $this->menu = $menu;
        $this->karyawan = $karyawan;
        $this->validation = new TqcDirectBakuMutuValidationService();
    }

    public function index()
    {
        $cfg = $this->validation->menuConfig($this->menu);
        $data = $this->validation->querySamples($this->menu)
            ->select(
                'cfr',
                DB::raw('MAX(id) as max_id'),
                DB::raw('MAX(nama_perusahaan) as nama_perusahaan'),
                DB::raw('MAX(no_quotation) as no_quotation'),
                DB::raw('MAX(no_order) as no_order'),
                DB::raw('COUNT(DISTINCT no_sampel) as jumlah_sampel'),
                DB::raw('GROUP_CONCAT(DISTINCT no_sampel ORDER BY no_sampel SEPARATOR ", ") as no_sampel'),
                DB::raw('MAX(kategori_2) as kategori_2'),
                DB::raw('GROUP_CONCAT(DISTINCT kategori_3 SEPARATOR ", ") as kategori_3'),
                DB::raw('MIN(tanggal_sampling) as tanggal_sampling'),
                DB::raw('MIN(tanggal_terima) as tanggal_terima'),
                DB::raw('MAX(kategori_1) as kategori_1'),
                DB::raw('MAX(konsultan) as konsultan'),
                DB::raw('MAX(regulasi) as regulasi'),
                DB::raw('MAX(parameter) as parameter')
            )
            ->groupBy('cfr')
            ->orderByDesc(DB::raw('MAX(id)'));

        $kategori3 = $cfg['kategori_3'] ?? [];

        return Datatables::of($data)
            ->filter(function ($query) use ($kategori3, $cfg) {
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
                            AND od.{$name} LIKE ?
                        )", [$cfg['kategori_2'], "%{$search}%"]);
                    }
                }
            })
            ->make(true);
    }

    public function previewApproval(Request $request)
    {
        try {
            $noLhp = $this->resolveNoLhp($request);
            if ($noLhp === '') {
                return response()->json(['status' => false, 'message' => 'No. LHP wajib diisi.'], 422);
            }

            $result = $this->validation->validateByNoLhp($noLhp, $this->menu, $this->resolveNoSampelList($request));
            if (empty($result['sample_ids'])) {
                return response()->json([
                    'status' => false,
                    'message' => 'Tidak ada sampel TQC siap approve untuk data tersebut.',
                ], 404);
            }

            return response()->json(['status' => true, 'data' => $result]);
        } catch (\DomainException $error) {
            return response()->json(['status' => false, 'message' => $error->getMessage()], 422);
        } catch (\Throwable $th) {
            return response()->json(['status' => false, 'message' => 'Terjadi kesalahan: ' . $th->getMessage()], 500);
        }
    }

    public function detailHasil(Request $request, callable $trenBuilder)
    {
        try {
            $noLhp = $this->resolveNoLhp($request);
            if ($noLhp === '') {
                return response()->json(['status' => false, 'message' => 'No. LHP wajib diisi.'], 422);
            }

            $source = $this->menu === TqcApproval::MENU_EMISI_KENDARAAN
                ? null : new TqcDirectSnapshotService($noLhp, $this->menu);
            $validation = $this->validation->validateByNoLhp($noLhp, $this->menu, [], $source);
            if (empty($validation['sample_ids'])) {
                return response()->json(['status' => false, 'message' => 'Data tidak ditemukan.'], 404);
            }

            $tren = $trenBuilder($noLhp, $source);

            return response()->json([
                'status' => true,
                'data' => [
                    'validation' => $validation,
                    'tren' => $tren,
                ],
            ]);
        } catch (\DomainException $error) {
            return response()->json(['status' => false, 'message' => $error->getMessage()], 422);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => false,
                'message' => 'Terjadi kesalahan: ' . $th->getMessage(),
            ], 500);
        }
    }

    public function approveData(Request $request)
    {
        $noLhp = $this->resolveNoLhp($request);
        if ($noLhp === '' && $request->filled('id')) {
            $od = OrderDetail::where('id', $request->id)->first();
            $noLhp = $od->cfr ?? '';
        }

        return $this->approveSamples($request, $noLhp);
    }

    public function handleApproveSelected(Request $request)
    {
        $noLhp = $this->resolveNoLhp($request);
        $list = $this->resolveNoSampelList($request);
        if ($noLhp === '' && $list !== []) {
            $first = $this->validation->querySamples($this->menu)
                ->whereIn('no_sampel', $list)
                ->first();
            $noLhp = $first->cfr ?? '';
        }

        if (count($list) !== 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Approve hanya berlaku untuk 1 sampel.',
            ], 422);
        }

        return $this->approveSamples($request, $noLhp, $list);
    }

    public function handleRejectSelected(Request $request)
    {
        DB::beginTransaction();
        try {
            if (!$this->karyawan) {
                DB::rollBack();
                return response()->json(['message' => 'Sesi pengguna tidak valid.', 'success' => false], 401);
            }

            $list = $this->resolveNoSampelList($request);
            if (count($list) !== 1) {
                DB::rollBack();
                return response()->json(['message' => 'Reject hanya berlaku untuk 1 sampel.', 'success' => false], 422);
            }

            $samples = $this->validation->querySamples($this->menu)
                ->whereIn('no_sampel', $list)
                ->lockForUpdate()
                ->get();

            if ($samples->isEmpty()) {
                DB::rollBack();
                return response()->json(['message' => 'Sampel ' . $list[0] . ' tidak siap direject.', 'success' => false], 404);
            }

            foreach ($samples as $data) {
                $data->status = 0;
                $data->save();
                HistoryAppReject::insert([
                    'no_lhp' => $data->cfr,
                    'no_sampel' => $data->no_sampel,
                    'kategori_2' => $data->kategori_2,
                    'kategori_3' => $data->kategori_3,
                    'menu' => $this->menu,
                    'status' => 'rejected',
                    'rejected_at' => Carbon::now(),
                    'rejected_by' => $this->karyawan,
                ]);
            }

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

    public function rejectData(Request $request)
    {
        DB::beginTransaction();
        try {
            if (!$this->karyawan) {
                DB::rollBack();
                return response()->json(['message' => 'Sesi pengguna tidak valid.', 'success' => false], 401);
            }

            $list = $this->validation->querySamples($this->menu)
                ->where('cfr', $request->cfr ?? $request->no_lhp)
                ->pluck('no_sampel')
                ->unique()
                ->values()
                ->all();

            if ($list === []) {
                DB::rollBack();
                return response()->json(['message' => 'Tidak ada sampel untuk direject.', 'success' => false], 422);
            }

            $samples = $this->validation->querySamples($this->menu)
                ->whereIn('no_sampel', $list)
                ->lockForUpdate()
                ->get();

            foreach ($samples as $data) {
                $data->status = 0;
                $data->save();
                HistoryAppReject::insert([
                    'no_lhp' => $data->cfr,
                    'no_sampel' => $data->no_sampel,
                    'kategori_2' => $data->kategori_2,
                    'kategori_3' => $data->kategori_3,
                    'menu' => $this->menu,
                    'status' => 'rejected',
                    'rejected_at' => Carbon::now(),
                    'rejected_by' => $this->karyawan,
                ]);
            }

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

    private function approveSamples(Request $request, string $noLhp, array $noSampelList = [])
    {
        DB::beginTransaction();
        try {
            if (!$this->karyawan) {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'Sesi pengguna tidak valid.'], 401);
            }

            $keterangan = isset($request->keterangan) ? trim((string) $request->keterangan) : '';

            if ($noLhp === '') {
                DB::rollBack();
                return response()->json(['status' => 'error', 'message' => 'No. LHP wajib diisi.'], 422);
            }

            $sampleQuery = $this->validation->querySamples($this->menu)
                ->where('cfr', $noLhp)
                ->lockForUpdate();

            if ($noSampelList !== []) {
                $sampleQuery->whereIn('no_sampel', $noSampelList);
            }

            $samples = $sampleQuery->get();

            if ($samples->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => $noSampelList !== []
                        ? 'Sampel yang dipilih tidak siap approve.'
                        : 'Tidak ada sampel siap approve untuk No. LHP ' . $noLhp,
                ], 404);
            }

            if ($noSampelList !== []) {
                $found = $samples->pluck('no_sampel')->unique()->sort()->values()->all();
                $requested = collect($noSampelList)->unique()->sort()->values()->all();
                if ($found !== $requested) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Sebagian sampel tidak siap approve.',
                    ], 422);
                }
            }

            foreach ($samples as $sample) {
                if ((int) $sample->status !== 1 || !(int) $sample->is_active) {
                    DB::rollBack();
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Sampel ' . $sample->no_sampel . ' belum siap di-approve.',
                    ], 422);
                }
            }

            $validation = $this->validation->validateByNoLhp($noLhp, $this->menu, $noSampelList);

            if (!empty($validation['requires_keterangan']) && $keterangan === '') {
                DB::rollBack();
                return response()->json([
                    'status' => 'error',
                    'message' => 'Keterangan wajib diisi karena terdapat hasil yang tidak memenuhi persyaratan.',
                ], 422);
            }

            $first = $samples->first();
            $now = Carbon::now();

            foreach ($samples as $data) {
                $data->status = 2;
                $data->save();
                HistoryAppReject::insert([
                    'no_lhp' => $data->cfr,
                    'no_sampel' => $data->no_sampel,
                    'kategori_2' => $data->kategori_2,
                    'kategori_3' => $data->kategori_3,
                    'menu' => $this->menu,
                    'status' => 'approve',
                    'approved_at' => $now,
                    'approved_by' => $this->karyawan,
                ]);
            }

            $remaining = $this->validation->querySamples($this->menu)
                ->where('cfr', $noLhp)
                ->count();

            if ($remaining === 0) {
                TqcApproval::where('no_lhp', $noLhp)
                    ->where('menu', $this->menu)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->get();

                TqcApproval::deactivateActive($noLhp, $this->menu, null);

                TqcApproval::create([
                    'no_lhp' => $noLhp,
                    'kategori_2' => $first->kategori_2,
                    'kategori_3' => $first->kategori_3,
                    'menu' => $this->menu,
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
            }

            DB::commit();

            $approvedList = $samples->pluck('no_sampel')->unique()->values()->all();
            $message = count($approvedList) === 1
                ? 'Sampel ' . $approvedList[0] . ' berhasil diapprove.'
                : 'Data ' . $this->menu . ' No. LHP ' . $noLhp . ' berhasil diapprove (' . count($approvedList) . ' sampel).';

            return response()->json([
                'status' => 'success',
                'success' => true,
                'message' => $message,
                'data' => [
                    'no_lhp' => $noLhp,
                    'no_sampel_list' => $approvedList,
                    'is_melebihi_baku_mutu' => $validation['is_melebihi_baku_mutu'],
                    'sample_count' => count($approvedList),
                    'remaining_count' => $remaining,
                ],
            ]);
        } catch (\DomainException $error) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $error->getMessage()], 422);
        } catch (\Illuminate\Database\QueryException $qe) {
            DB::rollBack();
            if ((string) $qe->getCode() === '23000') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Approval untuk No. LHP ini sedang diproses. Silakan refresh dan coba lagi.',
                ], 409);
            }
            return response()->json(['status' => 'error', 'message' => 'Terjadi kesalahan ' . $qe->getMessage()], 500);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => 'Terjadi kesalahan ' . $th->getMessage()], 500);
        }
    }

    private function resolveNoLhp(Request $request): string
    {
        return trim((string) ($request->no_lhp ?? $request->cfr ?? ''));
    }

    private function resolveNoSampelList(Request $request): array
    {
        $list = $request->no_sampel_list ?? [];
        if (!is_array($list)) {
            $list = [];
        }

        if ($request->filled('no_sampel')) {
            $list[] = $request->no_sampel;
        }

        return array_values(array_unique(array_filter(array_map('strval', $list))));
    }
}
