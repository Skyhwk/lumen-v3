<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\DendaKaryawan;
use App\Models\MasterKaryawan;
use App\Models\SuratPernyataanGantiRugiDisipliner;
use App\Services\SuratGantiRugiDocumentService;
use App\Services\SuratGantiRugiSpawnService;
use App\Services\SuratGantiRugiWorkflowService;
use App\Support\SuratGantiRugiReference;
use App\Support\SuratGantiRugiStatus;
use App\Support\Terbilang;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Yajra\Datatables\Datatables;

class SuratGantiRugiController extends Controller
{
    /** @var SuratGantiRugiWorkflowService */
    private $workflow;

    public function __construct(Request $request, SuratGantiRugiWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    public function index(Request $request)
    {
        try {
            $query = $this->baseQuery();
            $periode = (int) $request->input('periode', date('Y'));
            if ($periode >= 2000) {
                $query->whereYear('gr.created_at', $periode);
            }

            $tab = strtolower(trim((string) $request->input('workflow_tab', 'pembuatan')));
            $this->workflow->applyWorkflowTabFilter($query, $tab);

            $this->applyIndexColumnSearchOnQuery($query, $request);
            $this->applyIndexOrderOnQuery($query, $request);

            $data = $query->get()->map(fn ($row) => $this->toApiPayload($row));

            if ($tab === 'todo') {
                $external = $this->workflow->externalTodoCandidateRows($periode)
                    ->map(fn ($row) => (array) $row);
                $data = $data->merge($external);
            }

            $data = $this->applyIndexCollectionColumnSearch($data, $request);

            return Datatables::of($data)->make(true);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 500);
        }
    }

    public function tabCounts(Request $request)
    {
        $periode = (int) $request->input('periode', date('Y'));

        return response()->json([
            'success' => true,
            'data' => $this->workflow->tabCounts($periode),
        ], 200);
    }

    public function nextNomor(Request $request)
    {
        try {
            return response()->json([
                'success' => true,
                'data' => app(SuratGantiRugiSpawnService::class)->generateNextNomor(
                    $this->parseTanggalTerbitInput($request->input('tanggal_terbit'))
                ),
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 500);
        }
    }

    public function store(Request $request)
    {
        DB::beginTransaction();
        try {
            $payload = $this->validateManualPayload($request);
            if ($payload instanceof \Illuminate\Http\JsonResponse) {
                DB::rollBack();

                return $payload;
            }

            $now = Carbon::now('Asia/Jakarta');
            $nomorData = $this->resolveNomorSuratData($request, null, true);
            $unique = $this->assertNomorUnique($nomorData['nomor_surat']);
            if ($unique !== true) {
                DB::rollBack();

                return $unique;
            }

            $letter = new SuratPernyataanGantiRugiDisipliner();
            $letter->fill(array_merge([
                'karyawan_id' => $payload['karyawan_id'],
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'harga_dasar_barang' => $payload['harga_dasar_barang'],
                'persentase_ganti_rugi' => $payload['persentase_ganti_rugi'],
                'nominal_ganti_rugi' => $payload['nominal_ganti_rugi'],
                'status' => SuratGantiRugiStatus::DRAFT,
                'source' => 'manual',
                'created_by' => $this->karyawan,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ], $payload['meta']));
            $letter->timestamps = false;
            $letter->save();
            $letter->timestamps = true;

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Dokumen ganti rugi berhasil dibuat sebagai draf.',
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function update(Request $request, SuratGantiRugiDocumentService $documentService)
    {
        DB::beginTransaction();
        try {
            $letter = SuratPernyataanGantiRugiDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen ganti rugi tidak ditemukan.',
                ], 404);
            }

            if (!$this->canEditManual($letter)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen hanya dapat diubah pada tab Pembuatan (draf) atau To-do.',
                ], 422);
            }

            $payload = $this->validateManualPayload($request);
            if ($payload instanceof \Illuminate\Http\JsonResponse) {
                DB::rollBack();

                return $payload;
            }

            $nomorData = $this->resolveNomorSuratData($request, $letter, true);
            $unique = $this->assertNomorUnique($nomorData['nomor_surat'], (int) $letter->id);
            if ($unique !== true) {
                DB::rollBack();

                return $unique;
            }

            $isTodo = strtolower(trim((string) $letter->status)) === SuratGantiRugiStatus::TODO;
            $karyawanId = $isTodo ? (int) $letter->karyawan_id : $payload['karyawan_id'];

            $letter->fill(array_merge([
                'karyawan_id' => $karyawanId,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'harga_dasar_barang' => $payload['harga_dasar_barang'],
                'persentase_ganti_rugi' => $payload['persentase_ganti_rugi'],
                'nominal_ganti_rugi' => $payload['nominal_ganti_rugi'],
                'updated_by' => $this->karyawan,
                'updated_at' => Carbon::now('Asia/Jakarta'),
            ], $payload['meta']));
            if ($isTodo
                && Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'todo_dilengkapi_at')
                && empty($letter->todo_dilengkapi_at)
            ) {
                $letter->todo_dilengkapi_at = Carbon::now('Asia/Jakarta');
            }
            $letter->save();
            $documentService->invalidateStoredPdf($letter);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Dokumen ganti rugi berhasil diperbarui.',
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function destroy(Request $request, SuratGantiRugiDocumentService $documentService)
    {
        DB::beginTransaction();
        try {
            $letter = SuratPernyataanGantiRugiDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen ganti rugi tidak ditemukan.',
                ], 404);
            }

            if (!$this->canDeleteManual($letter)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Hanya draf pembuatan dokumen yang dapat dihapus.',
                ], 422);
            }

            $documentService->invalidateStoredPdf($letter);
            $letter->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Draf dokumen ganti rugi dihapus.',
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function printPdf(Request $request, SuratGantiRugiDocumentService $documentService)
    {
        try {
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen ganti rugi tidak ditemukan.',
                ], 404);
            }

            $letter = SuratPernyataanGantiRugiDisipliner::query()->find($record->id);
            $variant = strtolower(trim((string) $request->input('variant', 'digital')));
            if ($variant === 'arsip') {
                return $this->respondArsipKesanggupan($letter);
            }

            $advance = $this->requestBool($request, 'advance');
            $status = strtolower(trim((string) $letter->status));

            if ($advance) {
                if ($status === SuratGantiRugiStatus::TODO && !$this->isTodoDilengkapi($letter)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Lengkapi isi dokumen di tab To-do terlebih dahulu sebelum unduh atau cetak.',
                    ], 422);
                }
                if (!in_array($status, [
                    SuratGantiRugiStatus::DRAFT,
                    SuratGantiRugiStatus::TODO,
                    SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN,
                    SuratGantiRugiStatus::TERBIT,
                    SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                    SuratGantiRugiStatus::DENDA_TERBIT,
                ], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Dokumen pada status ini tidak dapat diunduh atau dicetak.',
                    ], 422);
                }
            }

            if (trim((string) ($letter->tanggal_terbit ?? '')) === '') {
                $letter->tanggal_terbit = Carbon::now('Asia/Jakarta')->format('Y-m-d');
                $letter->timestamps = false;
                $letter->save();
                $letter->timestamps = true;
            }
            $documentService->generateAndStorePdf($letter, $record);
            $pdfBinary = $documentService->readPdfBinary($letter->fresh());
            $letter->refresh();

            $advanced = false;
            if ($advance && in_array((string) $letter->status, [
                SuratGantiRugiStatus::DRAFT,
                SuratGantiRugiStatus::TODO,
            ], true)) {
                $letter->status = SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN;
                $letter->updated_by = $this->karyawan;
                $letter->updated_at = Carbon::now('Asia/Jakarta');
                $letter->save();
                $advanced = true;
            }

            return response()->json([
                'success' => true,
                'message' => $advanced
                    ? 'PDF siap. Dokumen pindah ke tab Menunggu kesanggupan.'
                    : 'PDF surat pernyataan ganti rugi siap.',
                'data' => base64_encode($pdfBinary),
                'pdf_ready' => true,
                'status_advanced' => $advanced,
                'file_name' => $letter->nama_berkas ?: ($letter->nomor_surat . '.pdf'),
                'file_path' => $letter->file_path,
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 500);
        }
    }

    public function void(Request $request)
    {
        $reason = trim((string) ($request->input('reason') ?? $request->input('notes') ?? ''));
        if ($reason === '') {
            return response()->json([
                'success' => false,
                'message' => 'Alasan void wajib diisi.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $letter = SuratPernyataanGantiRugiDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen ganti rugi tidak ditemukan.',
                ], 404);
            }

            $status = strtolower(trim((string) $letter->status));
            if (!in_array($status, [
                SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN,
                SuratGantiRugiStatus::TERBIT,
                SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                SuratGantiRugiStatus::DENDA_TERBIT,
            ], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Void tidak tersedia untuk status dokumen ini.',
                ], 422);
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratGantiRugiStatus::VOID;
            if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'void_reason')) {
                $letter->void_reason = mb_substr($reason, 0, 500);
                $letter->void_by = $this->karyawan;
                $letter->void_at = $now;
            }
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Dokumen ganti rugi di-void.',
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function saveKesanggupan(Request $request, SuratGantiRugiDocumentService $documentService)
    {
        DB::beginTransaction();
        try {
            $letter = SuratPernyataanGantiRugiDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen ganti rugi tidak ditemukan.',
                ], 404);
            }

            if ((int) ($letter->denda_karyawan_id ?? 0) > 0) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Kesanggupan tidak dapat diubah setelah denda terbit.',
                ], 422);
            }

            $status = strtolower(trim((string) $letter->status));
            if ($status !== SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Input kesanggupan hanya pada tab Menunggu kesanggupan.',
                ], 422);
            }

            $sumber = strtolower(trim((string) $request->input('sumber_pembayaran', '')));
            $metode = strtolower(trim((string) $request->input('metode_pembayaran', '')));
            if (!in_array($sumber, ['upah', 'non_upah', 'pribadi'], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Sumber pembayaran wajib dipilih.',
                ], 422);
            }
            if (!in_array($metode, ['penuh', 'bertahap'], true)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Cara pembayaran wajib dipilih (penuh / bertahap).',
                ], 422);
            }

            $bulanUpah = trim((string) $request->input('bulan_upah', ''));
            if ($sumber === 'upah' && !preg_match('/^\d{4}-\d{2}$/', $bulanUpah)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Bulan efektif pemotongan wajib diisi jika sumber pembayaran Upah.',
                ], 422);
            }

            $tenor = 1;
            $tanggalMulaiBertahap = null;
            $tanggalAkhirBertahap = null;
            $tahapanNormalized = [];
            $totalNominal = (float) ($letter->nominal_ganti_rugi ?? 0);

            if ($metode === 'penuh') {
                $cara = strtolower(trim((string) $request->input('cara_bayar_penuh', '')));
                if (!in_array($cara, ['tunai', 'transfer'], true)) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Pilih metode bayar penuh: tunai atau transfer.',
                    ], 422);
                }
                $tanggalPenuh = trim((string) $request->input('tanggal_bayar_penuh', ''));
                if ($tanggalPenuh === '') {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Tanggal bayar penuh wajib diisi.',
                    ], 422);
                }
            } else {
                $tenor = max(1, (int) $request->input('tenor', 1));
                $tanggalMulaiBertahap = trim((string) $request->input('tanggal_mulai_bertahap', ''));
                $tanggalAkhirBertahap = trim((string) $request->input('tanggal_akhir_bertahap', ''));
                if ($tanggalMulaiBertahap === '' || $tanggalAkhirBertahap === '') {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Tanggal mulai dan akhir pembayaran bertahap wajib diisi.',
                    ], 422);
                }

                $tahapanResult = $this->normalizeKesanggupanTahapan($request->input('tahapan'), $tenor, $totalNominal);
                if ($tahapanResult instanceof \Illuminate\Http\JsonResponse) {
                    DB::rollBack();

                    return $tahapanResult;
                }
                $tahapanNormalized = $tahapanResult;
            }

            $nominalPotongan = $totalNominal;
            $bulanMulai = '';
            if ($metode === 'bertahap' && $tahapanNormalized !== []) {
                $sum = 0.0;
                foreach ($tahapanNormalized as $row) {
                    $sum += (float) ($row['nominal'] ?? 0);
                }
                $nominalPotongan = $tenor > 0 ? round($sum / $tenor, 0) : round($sum, 0);
            }
            if ($sumber === 'upah') {
                $bulanMulai = $bulanUpah;
            } elseif ($metode === 'bertahap' && $tahapanNormalized !== []) {
                $firstTanggal = trim((string) ($tahapanNormalized[0]['tanggal'] ?? ''));
                $bulanMulai = $firstTanggal !== '' ? substr($firstTanggal, 0, 7) : '';
            }
            if ($bulanMulai === '') {
                $bulanMulai = Carbon::now('Asia/Jakarta')->format('Y-m');
            }

            $arsipResult = $this->storeKesanggupanArsip($request, $letter);
            if ($arsipResult instanceof \Illuminate\Http\JsonResponse) {
                DB::rollBack();

                return $arsipResult;
            }

            $letter->sumber_pembayaran = $sumber;
            $letter->bulan_upah = $sumber === 'upah' ? $bulanUpah : null;
            $letter->metode_pembayaran = $metode;
            $letter->cara_bayar_penuh = $metode === 'penuh'
                ? strtolower(trim((string) $request->input('cara_bayar_penuh', 'tunai')))
                : null;
            $letter->tanggal_bayar_penuh = $metode === 'penuh'
                ? ($request->input('tanggal_bayar_penuh') ?: null)
                : null;
            $letter->tanggal_mulai_bertahap = $metode === 'bertahap' ? $tanggalMulaiBertahap : null;
            $letter->tanggal_akhir_bertahap = $metode === 'bertahap' ? $tanggalAkhirBertahap : null;
            $letter->tenor = $tenor;
            $letter->bulan_mulai_pemotongan = $bulanMulai;
            $letter->nominal_potongan = $nominalPotongan;
            $letter->tahapan_json = $metode === 'bertahap' && $tahapanNormalized !== []
                ? json_encode($tahapanNormalized, JSON_UNESCAPED_UNICODE)
                : null;
            $letter->catatan_kesanggupan = trim((string) $request->input('catatan_kesanggupan', '')) ?: null;
            $letter->status = SuratGantiRugiStatus::TERBIT;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = Carbon::now('Asia/Jakarta');
            $letter->save();

            $documentService->invalidateStoredPdf($letter);

            $dendaCreated = false;
            if ($sumber === 'upah' && (int) ($letter->denda_karyawan_id ?? 0) === 0) {
                $this->createDendaFromLetter($letter);
                $dendaCreated = true;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $dendaCreated
                    ? 'Kesanggupan tersimpan dan dokumen masuk tab Rilis (denda karyawan terbit dengan bulan efektif pemotongan yang sama).'
                    : 'Kesanggupan karyawan berhasil disimpan. Dokumen masuk tab Rilis.',
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function createDenda(Request $request)
    {
        DB::beginTransaction();
        try {
            $letter = SuratPernyataanGantiRugiDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Dokumen ganti rugi tidak ditemukan.',
                ], 404);
            }

            if (strtolower(trim((string) ($letter->sumber_pembayaran ?? ''))) !== 'upah') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Denda karyawan hanya dibuat jika sumber pembayaran adalah Upah.',
                ], 422);
            }

            if ($letter->status !== SuratGantiRugiStatus::KESANGGUPAN_DIISI) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Isi kesanggupan karyawan terlebih dahulu sebelum membuat denda.',
                ], 422);
            }

            if ((int) ($letter->denda_karyawan_id ?? 0) > 0) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Denda untuk dokumen ini sudah terbit.',
                ], 422);
            }

            $this->createDendaFromLetter($letter);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Denda karyawan berhasil dibuat dari kesanggupan ganti rugi.',
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    private function baseQuery()
    {
        $query = SuratPernyataanGantiRugiDisipliner::query()
            ->from('surat_pernyataan_ganti_rugi_disipliner as gr')
            ->leftJoin('master_karyawan as mk', 'gr.karyawan_id', '=', 'mk.id')
            ->leftJoin('master_divisi as md', 'mk.id_department', '=', 'md.id')
            ->leftJoin('surat_teguran_disipliner as std', 'gr.surat_teguran_id', '=', 'std.id')
            ->where('gr.is_active', true);

        $select = [
            'gr.*',
            'mk.nik_karyawan',
            'mk.nama_lengkap',
            'mk.department',
            'mk.jabatan',
            'md.nama_divisi',
            'std.nomor_surat as nomor_surat_teguran',
            'std.tanggal_terbit as st_tanggal_terbit',
        ];

        if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')) {
            $query->leftJoin('surat_peringatan_disipliner as spd', 'gr.surat_peringatan_id', '=', 'spd.id');
            $select[] = 'spd.tanggal_terbit as sp_tanggal_terbit';
        }

        return $query->select($select);
    }

    private function findActiveRecord(int $id)
    {
        if ($id <= 0) {
            return null;
        }

        return $this->baseQuery()->where('gr.id', $id)->first();
    }

    private function toApiPayload($item): ?array
    {
        if ($item === null) {
            return null;
        }

        $nominal = (float) ($item->nominal_ganti_rugi ?? 0);
        $item->status_label = SuratGantiRugiStatus::label($item->status);
        $item->status_workflow_label = SuratGantiRugiStatus::workflowLabel($item->status);
        $item->nama_karyawan = $item->nama_lengkap ?: '-';
        $item->divisi = $item->nama_divisi ?: ($item->department ?: '-');
        $item->jabatan = trim((string) ($item->jabatan ?? $item->positionName ?? '')) ?: '-';
        $item->objek_ganti_rugi_label = $this->resolveObjekGantiRugiLabel($item);
        $item->nominal_label = Terbilang::formatRp($nominal);
        $item->dibuat_oleh_label = trim((string) ($item->created_by ?? '')) ?: '-';
        $updatedBy = trim((string) ($item->updated_by ?? ''));
        $item->was_edited = $updatedBy !== '';
        $item->diubah_oleh_label = $item->was_edited ? $updatedBy : '-';
        $item->nominal_terbilang = Terbilang::rupiah($nominal);
        $status = strtolower(trim((string) ($item->status ?? '')));
        $todoDilengkapi = $this->isTodoDilengkapi($item);
        $item->todo_dilengkapi = $todoDilengkapi;
        $item->can_input_kesanggupan = $status === SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN
            && (int) ($item->denda_karyawan_id ?? 0) === 0;
        $item->can_create_denda = false;
        $item->has_denda = (int) ($item->denda_karyawan_id ?? 0) > 0;
        $item->can_edit = $this->canEditManual($item);
        $item->can_delete = $this->canDeleteManual($item);
        $item->can_print = $status === SuratGantiRugiStatus::DRAFT
            || ($status === SuratGantiRugiStatus::TODO && $todoDilengkapi)
            || in_array($status, [
                SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN,
                SuratGantiRugiStatus::TERBIT,
                SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                SuratGantiRugiStatus::DENDA_TERBIT,
            ], true);
        $item->can_void = ($status === SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN
                && (int) ($item->denda_karyawan_id ?? 0) === 0)
            || in_array($status, [
                SuratGantiRugiStatus::TERBIT,
                SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                SuratGantiRugiStatus::DENDA_TERBIT,
            ], true);
        $item->has_arsip_kesanggupan = trim((string) ($item->arsip_kesanggupan_path ?? '')) !== '';
        $item->can_view_pdf = $item->can_print;
        $item->from_st_sp = SuratGantiRugiReference::isFromSuratDisipliner($item);
        $item->todo_source_label = $this->resolveTodoSourceLabel($item);
        $caseCode = trim((string) ($item->case_code ?? ''));
        if ($caseCode === '') {
            $caseCode = SuratGantiRugiReference::caseCodeFromInvestigasiId((int) ($item->bak_investigasi_id ?? 0)) ?? '';
        }
        $item->case_code = $caseCode !== '' ? $caseCode : null;
        $item->investigasi_id = (int) ($item->bak_investigasi_id ?? 0) ?: null;
        $item->case_code_label = $item->case_code ?: '-';

        $tahapan = $item->tahapan_json ?? null;
        if (is_string($tahapan) && $tahapan !== '') {
            $decoded = json_decode($tahapan, true);
            $item->tahapan = is_array($decoded) ? $decoded : [];
        } else {
            $item->tahapan = [];
        }

        $terbitYmd = \App\Support\DisiplinerCalendarDate::ymdFromModel($item, 'tanggal_terbit');
        $linkedYmd = $this->resolveLinkedParentIssueYmd($item);
        if ($linkedYmd !== null) {
            $this->repairLinkedTanggalTerbitIfNeeded($item, $linkedYmd);
            $terbitYmd = $linkedYmd;
        }

        $payload = $item->toArray();
        unset($payload['st_tanggal_terbit'], $payload['sp_tanggal_terbit']);

        if ($terbitYmd !== null && $terbitYmd !== '') {
            $terbit = Carbon::createFromFormat('Y-m-d', $terbitYmd, 'Asia/Jakarta')->locale('id')->startOfDay();
            $payload['tanggal_terbit'] = $terbitYmd;
            $payload['tanggal_terbit_label'] = $terbit->translatedFormat('d F Y');
        } else {
            $payload['tanggal_terbit'] = null;
            $payload['tanggal_terbit_label'] = '-';
        }

        return $payload;
    }

    private function applyIndexOrderOnQuery($query, Request $request): void
    {
        $order = $request->input('order');
        if (!is_array($order) || $order === []) {
            $query->orderByDesc('gr.created_at')->orderByDesc('gr.id');

            return;
        }

        $first = $order[0] ?? null;
        if (!is_array($first)) {
            $query->orderByDesc('gr.created_at')->orderByDesc('gr.id');

            return;
        }

        $orderColIndex = (int) ($first['column'] ?? -1);
        $orderDir = strtolower((string) ($first['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $columns = $request->input('columns', []);
        $colDef = is_array($columns[$orderColIndex] ?? null) ? $columns[$orderColIndex] : [];
        $name = trim((string) ($colDef['name'] ?? $colDef['data'] ?? ''));

        $map = [
            'todo_source_label' => 'gr.source',
            'nomor_surat' => 'gr.nomor_surat',
            'nomor_surat_teguran' => 'std.nomor_surat',
            'case_code' => 'gr.case_code',
            'nama_karyawan' => 'mk.nama_lengkap',
            'divisi' => 'md.nama_divisi',
            'perihal' => 'gr.perihal',
            'objek_ganti_rugi_label' => 'gr.jenis_objek_ganti_rugi',
            'nominal_ganti_rugi' => 'gr.nominal_ganti_rugi',
            'status' => 'gr.status',
            'tanggal_terbit' => 'gr.tanggal_terbit',
            'dibuat_oleh_label' => 'gr.created_by',
            'diubah_oleh_label' => 'gr.updated_by',
            'created_at' => 'gr.created_at',
            'updated_at' => 'gr.updated_at',
        ];

        if ($name !== '' && isset($map[$name])) {
            $query->orderBy($map[$name], $orderDir);

            return;
        }

        $query->orderByDesc('gr.created_at')->orderByDesc('gr.id');
    }

    private function applyIndexColumnSearchOnQuery($query, Request $request): void
    {
        $columns = $request->input('columns', []);
        if (!is_array($columns)) {
            return;
        }

        foreach ($columns as $col) {
            if (!is_array($col)) {
                continue;
            }

            $name = trim((string) ($col['name'] ?? $col['data'] ?? ''));
            $search = trim((string) ($col['search']['value'] ?? ''));
            if ($name === '' || $search === '') {
                continue;
            }

            switch ($name) {
                case 'tanggal_terbit':
                case 'created_at':
                case 'updated_at':
                    if ($name === 'tanggal_terbit') {
                        $column = 'gr.tanggal_terbit';
                    } elseif ($name === 'updated_at') {
                        $column = 'gr.updated_at';
                    } else {
                        $column = 'gr.created_at';
                    }
                    if (preg_match('/^(\d{4})-(\d{2})$/', $search, $ym)) {
                        $query->whereYear($column, (int) $ym[1])
                            ->whereMonth($column, (int) $ym[2]);
                    } elseif (preg_match('/^(\d{4}-\d{2}-\d{2})/', $search, $ymd)) {
                        $query->whereDate($column, substr($ymd[1], 0, 10));
                    } else {
                        $query->where($column, 'like', '%' . $search . '%');
                    }
                    break;
                case 'nomor_surat':
                    $query->where('gr.nomor_surat', 'like', '%' . $search . '%');
                    break;
                case 'todo_source_label':
                    $query->where(function ($q) use ($search) {
                        $like = '%' . $search . '%';
                        $q->where('gr.source', 'like', $like)
                            ->orWhere('std.nomor_surat', 'like', $like);
                    });
                    break;
                case 'nomor_surat_teguran':
                    $query->where('std.nomor_surat', 'like', '%' . $search . '%');
                    break;
                case 'case_code':
                    $query->where(function ($q) use ($search) {
                        $q->where('gr.case_code', 'like', '%' . $search . '%');
                    });
                    break;
                case 'nama_karyawan':
                    $query->where(function ($q) use ($search) {
                        $like = '%' . $search . '%';
                        $q->where('mk.nama_lengkap', 'like', $like)
                            ->orWhere('mk.nik_karyawan', 'like', $like);
                    });
                    break;
                case 'divisi':
                    $query->where(function ($q) use ($search) {
                        $like = '%' . $search . '%';
                        $q->where('md.nama_divisi', 'like', $like)
                            ->orWhere('mk.department', 'like', $like);
                    });
                    break;
                case 'perihal':
                    $query->where('gr.perihal', 'like', '%' . $search . '%');
                    break;
                case 'objek_ganti_rugi_label':
                    $query->where(function ($q) use ($search) {
                        $like = '%' . $search . '%';
                        $q->where('gr.jenis_objek_ganti_rugi', 'like', $like)
                            ->orWhere('gr.jenis_aset', 'like', $like)
                            ->orWhere('gr.nomor_aset', 'like', $like)
                            ->orWhere('gr.uraian_objek_lainnya', 'like', $like);
                    });
                    break;
                case 'dibuat_oleh_label':
                    $query->where('gr.created_by', 'like', '%' . $search . '%');
                    break;
                case 'diubah_oleh_label':
                    $query->where('gr.updated_by', 'like', '%' . $search . '%');
                    break;
                case 'nominal_ganti_rugi':
                    $digits = preg_replace('/[^0-9]/', '', $search);
                    if ($digits !== '') {
                        $query->where('gr.nominal_ganti_rugi', 'like', '%' . $digits . '%');
                    }
                    break;
                case 'status':
                    $needle = strtolower(trim($search));
                    $query->where(function ($q) use ($needle, $search) {
                        $like = '%' . $search . '%';
                        $q->where('gr.status', 'like', $like);
                        if (str_contains($needle, 'rilis') || str_contains($needle, 'terbit') || str_contains($needle, 'denda')) {
                            $q->orWhereIn('gr.status', [
                                SuratGantiRugiStatus::TERBIT,
                                SuratGantiRugiStatus::KESANGGUPAN_DIISI,
                                SuratGantiRugiStatus::DENDA_TERBIT,
                            ]);
                        }
                        if (str_contains($needle, 'draft') || str_contains($needle, 'to-do') || str_contains($needle, 'todo')) {
                            $q->orWhereIn('gr.status', [SuratGantiRugiStatus::DRAFT, SuratGantiRugiStatus::TODO]);
                        }
                        if (str_contains($needle, 'kesanggupan') || str_contains($needle, 'menunggu')) {
                            $q->orWhere('gr.status', SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN);
                        }
                    });
                    break;
                default:
                    break;
            }
        }
    }

  /**
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>|null>  $rows
     * @return \Illuminate\Support\Collection<int, array<string, mixed>|null>
     */
    private function applyIndexCollectionColumnSearch($rows, Request $request)
    {
        $columns = $request->input('columns', []);
        if (!is_array($columns)) {
            return $rows;
        }

        $filters = [];
        foreach ($columns as $col) {
            if (!is_array($col)) {
                continue;
            }
            $name = trim((string) ($col['name'] ?? $col['data'] ?? ''));
            $search = trim((string) ($col['search']['value'] ?? ''));
            if ($name === '' || $search === '') {
                continue;
            }
            $filters[] = ['name' => $name, 'search' => $search];
        }

        if ($filters === []) {
            return $rows;
        }

        return $rows->filter(function ($row) use ($filters) {
            if (!is_array($row)) {
                return false;
            }
            foreach ($filters as $filter) {
                if (!$this->indexRowMatchesColumnSearch($row, $filter['name'], $filter['search'])) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /** @param  array<string, mixed>  $row */
    private function indexRowMatchesColumnSearch(array $row, string $name, string $search): bool
    {
        $needle = mb_strtolower($search);
        if ($needle === '') {
            return true;
        }

        $haystack = '';
        switch ($name) {
            case 'todo_source_label':
                $haystack = (string) ($row['todo_source_label'] ?? $row['nomor_surat_sumber'] ?? '');
                break;
            case 'nomor_surat_teguran':
                $haystack = (string) ($row['nomor_surat_teguran'] ?? '');
                break;
            case 'case_code':
            case 'case_code_label':
                $haystack = (string) ($row['case_code'] ?? $row['case_code_label'] ?? '');
                break;
            case 'status':
                $haystack = trim(
                    strtolower((string) ($row['status'] ?? '')) . ' '
                    . (string) ($row['status_label'] ?? '') . ' '
                    . (string) ($row['status_workflow_label'] ?? '')
                );
                break;
            case 'nominal_ganti_rugi':
                $haystack = trim((string) ($row['nominal_ganti_rugi'] ?? '') . ' ' . (string) ($row['nominal_label'] ?? ''));
                break;
            case 'tanggal_terbit':
            case 'created_at':
            case 'updated_at':
                if (preg_match('/^(\d{4})-(\d{2})$/', $search, $ym)) {
                    $haystack = (string) ($row[$name] ?? '');
                    if ($haystack === '') {
                        return false;
                    }
                    try {
                        $dt = Carbon::parse($haystack, 'Asia/Jakarta');

                        return (int) $dt->format('Y') === (int) $ym[1]
                            && (int) $dt->format('m') === (int) $ym[2];
                    } catch (\Throwable $ex) {
                        return strpos($haystack, $search) === 0;
                    }
                }
                if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $search, $ymd)) {
                    $haystack = (string) ($row[$name] ?? '');
                    return strpos($haystack, substr($ymd[1], 0, 10)) === 0;
                }
                $haystack = trim(
                    (string) ($row[$name] ?? '') . ' ' . (string) ($row['tanggal_terbit_label'] ?? '')
                );
                break;
            case 'nomor_surat':
                $haystack = (string) ($row['nomor_surat'] ?? '');
                break;
            case 'nama_karyawan':
                $haystack = trim(
                    (string) ($row['nama_karyawan'] ?? '') . ' ' . (string) ($row['nik_karyawan'] ?? '')
                );
                break;
            case 'divisi':
                $haystack = (string) ($row['divisi'] ?? '');
                break;
            case 'perihal':
                $haystack = (string) ($row['perihal'] ?? '');
                break;
            case 'objek_ganti_rugi_label':
                $haystack = trim(
                    (string) ($row['objek_ganti_rugi_label'] ?? '') . ' '
                    . (string) ($row['jenis_aset'] ?? '') . ' '
                    . (string) ($row['nomor_aset'] ?? '') . ' '
                    . (string) ($row['uraian_objek_lainnya'] ?? '')
                );
                break;
            case 'dibuat_oleh_label':
                $haystack = (string) ($row['dibuat_oleh_label'] ?? $row['created_by'] ?? '');
                break;
            case 'diubah_oleh_label':
                $haystack = (string) ($row['diubah_oleh_label'] ?? $row['updated_by'] ?? '');
                break;
            default:
                $val = $row[$name] ?? '';
                $haystack = is_array($val) ? implode(' ', $val) : (string) $val;
        }

        return mb_stripos($haystack, $needle) !== false;
    }

    /**
     * @param mixed $input
     * @return array|\Illuminate\Http\JsonResponse
     */
    private function normalizeKesanggupanTahapan($input, int $tenor, float $totalNominal)
    {
        unset($totalNominal);

        if (!is_array($input) || $input === []) {
            return response()->json([
                'success' => false,
                'message' => 'Isi tabel tahapan pembayaran bertahap.',
            ], 422);
        }

        $rows = [];
        foreach ($input as $idx => $row) {
            if (!is_array($row)) {
                continue;
            }
            $no = (int) ($row['tahapan'] ?? ($idx + 1));
            $nominal = $this->parseMoney($row['nominal'] ?? 0);
            $tanggal = trim((string) ($row['tanggal'] ?? ''));
            if ($nominal <= 0 || $tanggal === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Tahapan ' . $no . ': nominal dan tanggal wajib diisi.',
                ], 422);
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $tanggal)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tahapan ' . $no . ': format tanggal tidak valid.',
                ], 422);
            }
            $rows[] = [
                'tahapan' => $no,
                'nominal' => $nominal,
                'tanggal' => substr($tanggal, 0, 10),
            ];
        }

        if (count($rows) !== $tenor) {
            return response()->json([
                'success' => false,
                'message' => 'Jumlah baris tahapan harus sama dengan lama pembayaran (bulan).',
            ], 422);
        }

        usort($rows, static fn ($a, $b) => $a['tahapan'] <=> $b['tahapan']);

        return $rows;
    }

    private function canEditManual($item): bool
    {
        if ($item === null) {
            return false;
        }

        $status = strtolower(trim((string) ($item->status ?? '')));

        return in_array($status, [SuratGantiRugiStatus::DRAFT, SuratGantiRugiStatus::TODO], true)
            && (int) ($item->denda_karyawan_id ?? 0) === 0;
    }

    private function canDeleteManual($item): bool
    {
        if ($item === null) {
            return false;
        }

        $status = strtolower(trim((string) ($item->status ?? '')));

        return $status === SuratGantiRugiStatus::DRAFT
            && (int) ($item->denda_karyawan_id ?? 0) === 0;
    }

    private function isTodoDilengkapi($item): bool
    {
        if ($item === null) {
            return false;
        }

        if (trim((string) ($item->todo_dilengkapi_at ?? '')) !== '') {
            return true;
        }

        return trim((string) ($item->jenis_objek_ganti_rugi ?? '')) !== '';
    }

    private function storeKesanggupanArsip(Request $request, SuratPernyataanGantiRugiDisipliner $letter)
    {
        $file = $request->file('arsip_kesanggupan');
        $existing = trim((string) ($letter->arsip_kesanggupan_path ?? ''));

        if ($file === null) {
            if ($existing !== '') {
                return true;
            }

            return response()->json([
                'success' => false,
                'message' => 'Wajib lampirkan PDF surat yang sudah diisi dan ditandatangani karyawan.',
            ], 422);
        }

        if (!$file->isValid()) {
            return response()->json([
                'success' => false,
                'message' => 'Berkas arsip tidak valid.',
            ], 422);
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: '');
        $mime = strtolower((string) $file->getMimeType());
        if ($ext !== 'pdf' && $mime !== 'application/pdf') {
            return response()->json([
                'success' => false,
                'message' => 'Arsip kesanggupan harus berupa PDF.',
            ], 422);
        }

        if ((int) $file->getSize() > 10 * 1024 * 1024) {
            return response()->json([
                'success' => false,
                'message' => 'Ukuran PDF arsip maksimal 10 MB.',
            ], 422);
        }

        $relativeDir = 'dokumen/disipliner/ganti-rugi/' . (int) $letter->karyawan_id;
        $dir = public_path(str_replace('/', DIRECTORY_SEPARATOR, $relativeDir));
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return response()->json([
                'success' => false,
                'message' => 'Folder arsip ganti rugi gagal dibuat.',
            ], 422);
        }

        $originalName = $file->getClientOriginalName() ?: 'arsip-kesanggupan.pdf';
        $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $letter->nomor_surat) ?: 'ganti-rugi';
        $fileName = $safeNumber . '-ARSIP-KESANGGUPAN-' . Carbon::now('Asia/Jakarta')->format('YmdHis') . '-' . Str::random(4) . '.pdf';
        $file->move($dir, $fileName);

        if ($existing !== '') {
            $old = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $existing));
            if (is_file($old)) {
                @unlink($old);
            }
        }

        if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'arsip_kesanggupan_path')) {
            $letter->arsip_kesanggupan_path = $relativeDir . '/' . $fileName;
            $letter->arsip_kesanggupan_name = $originalName;
        }

        return true;
    }

    private function respondArsipKesanggupan($letter)
    {
        $relative = trim((string) ($letter->arsip_kesanggupan_path ?? ''));
        if ($relative === '') {
            return response()->json([
                'success' => false,
                'message' => 'Arsip PDF kesanggupan belum dilampirkan.',
            ], 404);
        }

        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative));
        if (!is_file($fullPath)) {
            return response()->json([
                'success' => false,
                'message' => 'Berkas arsip kesanggupan tidak ditemukan di server.',
            ], 404);
        }

        $binary = file_get_contents($fullPath);
        if ($binary === false || $binary === '') {
            return response()->json([
                'success' => false,
                'message' => 'Berkas arsip tidak dapat dibaca.',
            ], 500);
        }

        return response()->json([
            'success' => true,
            'pdf_ready' => true,
            'file_ready' => true,
            'content_type' => 'application/pdf',
            'data' => base64_encode($binary),
            'file_name' => $letter->arsip_kesanggupan_name ?: basename($relative),
            'file_path' => $relative,
        ], 200);
    }

    /**
     * @return array| \Illuminate\Http\JsonResponse
     */
    private function validateManualPayload(Request $request)
    {
        $karyawanId = (int) $request->input('karyawan_id');
        if ($karyawanId <= 0 || MasterKaryawan::query()->find($karyawanId) === null) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih karyawan terlebih dahulu.',
            ], 422);
        }

        $harga = $this->parseMoney($request->input('harga_dasar_barang'));
        $persen = (float) str_replace(',', '.', (string) $request->input('persentase_ganti_rugi', 0));
        if ($harga <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Harga dasar barang wajib diisi.',
            ], 422);
        }
        if ($persen <= 0 || $persen > 100) {
            return response()->json([
                'success' => false,
                'message' => 'Persentase ganti rugi harus antara 1 dan 100.',
            ], 422);
        }

        $punyaCase = $this->requestBool($request, 'punya_case_code');
        $caseCode = trim((string) $request->input('case_code', ''));
        if ($punyaCase && $caseCode === '') {
            return response()->json([
                'success' => false,
                'message' => 'Case Code wajib diisi jika memiliki nomor case.',
            ], 422);
        }

        $jenisObjek = strtolower(trim((string) $request->input('jenis_objek_ganti_rugi', '')));
        if (!in_array($jenisObjek, ['aset', 'lainnya'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih objek ganti rugi: Aset atau Lainnya.',
            ], 422);
        }

        $jenisAset = null;
        $nomorAset = null;
        $uraianLainnya = null;
        if ($jenisObjek === 'aset') {
            $jenisAset = trim((string) $request->input('jenis_aset', ''));
            $nomorAset = trim((string) $request->input('nomor_aset', ''));
            if ($jenisAset === '' || $nomorAset === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Jenis aset dan nomor aset wajib diisi.',
                ], 422);
            }
        } else {
            $uraianLainnya = trim((string) $request->input('uraian_objek_lainnya', ''));
            if ($uraianLainnya === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Uraian ganti rugi (lainnya) wajib diisi.',
                ], 422);
            }
        }

        if ($jenisObjek === 'aset') {
            $perihal = SuratGantiRugiReference::PERIHAL_OBJEK_ASET;
        } else {
            $perihal = trim((string) $request->input('perihal', ''));
            if ($perihal === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Perihal wajib diisi untuk objek Lainnya.',
                ], 422);
            }
            if (mb_strlen($perihal) > 255) {
                return response()->json([
                    'success' => false,
                    'message' => 'Perihal maksimal 255 karakter.',
                ], 422);
            }
        }

        $tanggalTerbit = trim((string) $request->input('tanggal_terbit', ''));
        if ($tanggalTerbit === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $tanggalTerbit)) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal terbit wajib diisi (format tanggal valid).',
            ], 422);
        }
        $tanggalTerbit = substr($tanggalTerbit, 0, 10);

        return [
            'karyawan_id' => $karyawanId,
            'harga_dasar_barang' => $harga,
            'persentase_ganti_rugi' => $persen,
            'nominal_ganti_rugi' => round($harga * $persen / 100, 0),
            'meta' => [
                'tanggal_terbit' => $tanggalTerbit,
                'perihal' => $perihal,
                'punya_case_code' => $punyaCase,
                'case_code' => $punyaCase ? $caseCode : null,
                'jenis_objek_ganti_rugi' => $jenisObjek,
                'jenis_aset' => $jenisObjek === 'aset' ? $jenisAset : null,
                'nomor_aset' => $jenisObjek === 'aset' ? $nomorAset : null,
                'uraian_objek_lainnya' => $jenisObjek === 'lainnya' ? $uraianLainnya : null,
            ],
        ];
    }

    private function requestBool(Request $request, string $key): bool
    {
        $raw = $request->input($key, false);
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_numeric($raw)) {
            return (int) $raw === 1;
        }

        $s = strtolower(trim((string) $raw));

        return in_array($s, ['1', 'true', 'yes', 'ya', 'on'], true);
    }

    private function resolveNomorSuratData(Request $request, $existing = null, bool $allocateWithLock = false): array
    {
        $spawn = app(SuratGantiRugiSpawnService::class);
        $issue = $this->parseTanggalTerbitInput($request->input('tanggal_terbit'));
        $lock = $allocateWithLock || DB::transactionLevel() > 0;

        if ($existing === null) {
            return $spawn->generateNextNomor($issue, $lock);
        }

        $existingNomor = trim((string) ($existing->nomor_surat ?? ''));
        $prefix = $spawn->buildNomorPrefix($issue);

        if ($existingNomor !== '' && strpos($existingNomor, $prefix) === 0) {
            return $spawn->metaFromExistingNomor($existingNomor, $issue);
        }

        return $spawn->generateNextNomor($issue, $lock);
    }

    private function assertNomorUnique(string $nomor, int $exceptId = 0)
    {
        $query = SuratPernyataanGantiRugiDisipliner::query()->where('nomor_surat', $nomor);
        if ($exceptId > 0) {
            $query->where('id', '!=', $exceptId);
        }
        if ($query->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor surat sudah digunakan. Gunakan nomor lain.',
            ], 422);
        }

        return true;
    }

    private function parseTanggalTerbitInput($value): ?Carbon
    {
        $raw = trim((string) $value);
        if ($raw === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) {
            return null;
        }

        try {
            return Carbon::parse(substr($raw, 0, 10), 'Asia/Jakarta');
        } catch (\Throwable $th) {
            return null;
        }
    }

    private function resolveId(Request $request): int
    {
        return (int) ($request->input('id') ?: $request->input('letter_id') ?: 0);
    }

    private function parseMoney($value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        $raw = preg_replace('/[^0-9]/', '', (string) $value);

        return $raw === '' ? 0.0 : (float) $raw;
    }

    private function resolveLinkedParentIssueYmd($item): ?string
    {
        if ((int) ($item->surat_teguran_id ?? 0) > 0) {
            $stDate = $item->getAttributes()['st_tanggal_terbit']
                ?? $item->st_tanggal_terbit
                ?? null;
            $ymd = \App\Support\DisiplinerCalendarDate::ymdFromValue($stDate);
            if ($ymd !== null) {
                return $ymd;
            }
        }
        if ((int) ($item->surat_peringatan_id ?? 0) > 0) {
            $spDate = $item->getAttributes()['sp_tanggal_terbit']
                ?? $item->sp_tanggal_terbit
                ?? null;
            $ymd = \App\Support\DisiplinerCalendarDate::ymdFromValue($spDate);
            if ($ymd !== null) {
                return $ymd;
            }
        }

        return null;
    }

    private function repairLinkedTanggalTerbitIfNeeded($item, string $linkedYmd): void
    {
        $current = \App\Support\DisiplinerCalendarDate::ymdFromModel($item, 'tanggal_terbit');
        if ($current === $linkedYmd) {
            return;
        }

        $id = (int) ($item->id ?? 0);
        if ($id <= 0) {
            return;
        }

        $gr = SuratPernyataanGantiRugiDisipliner::query()->where('id', $id)->where('is_active', true)->first();
        if ($gr === null) {
            return;
        }

        if (app(SuratGantiRugiSpawnService::class)->reconcileLinkedIssueDate($gr, $linkedYmd)) {
            $item->tanggal_terbit = $gr->getRawOriginal('tanggal_terbit') ?? $linkedYmd;
        }
    }

    private function resolveObjekGantiRugiLabel($item): string
    {
        $jenis = strtolower(trim((string) ($item->jenis_objek_ganti_rugi ?? '')));
        if ($jenis === 'lainnya') {
            $uraian = trim((string) ($item->uraian_objek_lainnya ?? ''));

            return $uraian !== '' ? $uraian : 'Lainnya';
        }

        if ($jenis === 'aset') {
            $aset = trim((string) ($item->jenis_aset ?? ''));
            $nomor = trim((string) ($item->nomor_aset ?? ''));
            if ($aset !== '' && $nomor !== '') {
                return $aset . ' / ' . $nomor;
            }
            if ($aset !== '') {
                return $aset;
            }
            if ($nomor !== '') {
                return $nomor;
            }

            return 'Aset';
        }

        return '-';
    }

    private function resolveTodoSourceLabel($item): string
    {
        $source = strtolower(trim((string) ($item->source ?? '')));
        if ($source === 'st' || (int) ($item->surat_teguran_id ?? 0) > 0) {
            return 'Surat Teguran';
        }
        if ($source === 'sp' || (int) ($item->surat_peringatan_id ?? 0) > 0) {
            return 'Surat Peringatan';
        }
        if ($source === 'investigasi' || ((int) ($item->bak_investigasi_id ?? 0) > 0 && (int) ($item->surat_teguran_id ?? 0) === 0)) {
            return 'Investigasi Awal';
        }

        return 'Manual';
    }

    private function resolveNomorSt(int $stId): string
    {
        if ($stId <= 0) {
            return '-';
        }

        return (string) (DB::table('surat_teguran_disipliner')->where('id', $stId)->value('nomor_surat') ?: '-');
    }

    private function createDendaFromLetter(SuratPernyataanGantiRugiDisipliner $letter): DendaKaryawan
    {
        $karyawan = MasterKaryawan::query()->find($letter->karyawan_id);
        if ($karyawan === null) {
            throw new \RuntimeException('Data karyawan tidak ditemukan.');
        }

        $total = (float) ($letter->nominal_ganti_rugi ?? 0);
        $tenor = max(1, (int) ($letter->tenor ?? 1));
        $potongan = (float) ($letter->nominal_potongan ?? 0);
        if ($potongan <= 0) {
            $potongan = round($total / $tenor, 0);
        }

        $bulanMulai = trim((string) ($letter->bulan_upah ?: $letter->bulan_mulai_pemotongan ?: ''));
        if ($bulanMulai === '') {
            throw new \RuntimeException('Bulan efektif pemotongan wajib diisi untuk membuat denda karyawan.');
        }

        $nomorSt = $this->resolveNomorSt((int) $letter->surat_teguran_id);
        $keterangan = 'Ganti rugi ' . $letter->nomor_surat
            . ' — potong dari upah, bulan efektif ' . $bulanMulai;
        if ($nomorSt !== '-' && $nomorSt !== '') {
            $keterangan .= ' (ST terkait: ' . $nomorSt . ')';
        }

        $denda = new DendaKaryawan();
        $denda->status = 'ONGOING';
        $denda->created_by = $this->karyawan;
        $denda->created_at = date('Y-m-d H:i:s');
        $denda->is_active = true;
        $denda->id_karyawan = $karyawan->id;
        $denda->nik_karyawan = $karyawan->nik_karyawan;
        $denda->karyawan = $karyawan->nama_lengkap;
        $denda->total_denda = $total;
        $denda->tenor = $tenor;
        $denda->bulan_mulai_pemotongan = $bulanMulai;
        $denda->nominal_potongan = $potongan;
        $denda->sisa_tenor = $tenor;
        $denda->sisa_denda = $total;
        $denda->keterangan = $keterangan;
        $denda->kode_denda = $this->generateKodeDenda();
        if (Schema::hasColumn('denda_karyawan', 'source_type')) {
            $denda->source_type = 'ganti_rugi';
            $denda->source_id = $letter->id;
            $denda->surat_ganti_rugi_id = $letter->id;
        }
        $denda->save();

        $letter->denda_karyawan_id = $denda->id;
        $letter->bulan_mulai_pemotongan = $bulanMulai;
        $letter->status = SuratGantiRugiStatus::DENDA_TERBIT;
        $letter->updated_by = $this->karyawan;
        $letter->updated_at = Carbon::now('Asia/Jakarta');
        $letter->save();

        return $denda;
    }

    private function generateKodeDenda(): string
    {
        $latest = DendaKaryawan::query()->orderByDesc('kode_denda')->value('kode_denda');
        $lastNumber = 0;
        if ($latest && preg_match('/(\d{6})$/', $latest, $matches)) {
            $lastNumber = (int) $matches[1];
        }
        $roman = [
            '01' => 'I', '02' => 'II', '03' => 'III', '04' => 'IV', '05' => 'V', '06' => 'VI',
            '07' => 'VII', '08' => 'VIII', '09' => 'IX', '10' => 'X', '11' => 'XI', '12' => 'XII',
        ];

        return sprintf(
            'ISL/DND/%s-%s/%s',
            date('y'),
            $roman[date('m')],
            str_pad((string) ($lastNumber + 1), 6, '0', STR_PAD_LEFT)
        );
    }
}