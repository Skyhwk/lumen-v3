<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterKaryawan;
use App\Models\SuratPeringatanDisipliner;
use App\Services\DisiplinerPdfFixingService;
use App\Services\GenerateQrDocumentSuratPeringatan;
use App\Services\SuratPeringatanDocumentService;
use App\Services\BakInvestigasiService;
use App\Services\SuratPeringatanWorkflowService;
use App\Support\QrDocumentsStorage;
use App\Services\SuratGantiRugiSpawnService;
use App\Support\DisiplinerSanksiJenis;
use App\Support\SuratPeringatanListField;
use App\Support\SuratPeringatanStatus;
use App\Support\Terbilang;
use App\Support\SuratPeringatanTtdBasahStorage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Yajra\Datatables\Datatables;

class SuratPeringatanController extends Controller
{
  /** @var SuratPeringatanWorkflowService */
    private $workflow;

    public function __construct(Request $request, SuratPeringatanWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    public function index(Request $request)
    {
        try {
            $workflowTab = strtolower(trim((string) $request->input('workflow_tab', 'pembuatan')));
            $query = $this->baseQuery($workflowTab === 'rekap_all');

            $periode = (int) $request->input('periode', date('Y'));
            if ($periode >= 2000) {
                $query->whereYear('spd.created_at', $periode);
            }

            $this->workflow->applyWorkflowTabFilter($query, $workflowTab);

            $jenis = strtoupper(trim((string) ($request->input('jenis_peringatan') ?? $request->input('warning_type') ?? '')));
            if (in_array($jenis, ['SP1', 'SP2', 'SP3'], true)) {
                $query->where('spd.jenis_peringatan', $jenis);
            }

            if ($request->filled('status')) {
                $query->where('spd.status', strtolower(trim((string) $request->status)));
            }

            $this->applyIndexColumnSearchOnQuery($query, $request);
            $this->applyIndexOrderOnQuery($query, $request);

            $data = $query->get()->map(fn ($row) => $this->toApiPayload($row));
            $data = $this->applyIndexCollectionColumnSearch($data, $request);

            return Datatables::of($data)->make(true);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 500);
        }
    }

    public function detail(Request $request)
    {
        try {
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $this->toApiPayload($record),
            ], 200);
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

    public function employeeHistory(Request $request)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
        ]);

        $karyawanId = (int) $request->karyawan_id;

        $items = $this->baseQuery()
            ->where('spd.karyawan_id', $karyawanId)
            ->orderByDesc('spd.tanggal_terbit')
            ->orderByDesc('spd.id')
            ->get()
            ->map(fn ($row) => $this->toApiPayload($row));

        return response()->json([
            'success' => true,
            'data' => $items,
            'suggested_type' => app(SuratPeringatanDocumentService::class)->suggestJenisPeringatan($karyawanId),
        ], 200);
    }

    public function suggestType(Request $request)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
        ]);

        $karyawanId = (int) $request->karyawan_id;
        $service = app(SuratPeringatanDocumentService::class);
        $suggested = $service->suggestJenisPeringatan($karyawanId);

        return response()->json([
            'success' => true,
            'data' => [
                'suggested_type' => $suggested,
                'id_surat_sebelumnya' => $service->resolveIdSuratSebelumnya($karyawanId, $suggested),
            ],
        ], 200);
    }

    public function nextNomor(Request $request)
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->workflow->generateNextNomorSurat('SP1', false),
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
            $validation = $this->validatePayload($request);
            if ($validation !== true) {
                DB::rollBack();

                return $validation;
            }

            $karyawanId = (int) $request->karyawan_id;
            if (!$this->employeeExists($karyawanId)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Data karyawan tidak ditemukan.',
                ], 404);
            }

            $now = Carbon::now('Asia/Jakarta');
            $nomorData = $this->resolveNomorSuratData($request);
            $unique = $this->assertNomorSuratUnique($nomorData['nomor_surat']);
            if ($unique !== true) {
                DB::rollBack();

                return $unique;
            }
            $documentService = app(SuratPeringatanDocumentService::class);
            $jenisPeringatan = $this->resolveJenisPeringatan($request);
            $documentService->assertCanIssue($jenisPeringatan, $karyawanId);

            $letter = new SuratPeringatanDisipliner();
            $dasarItems = SuratPeringatanListField::decode($request->input('dasar_penerbitan'));
            $fill = [
                'karyawan_id' => $karyawanId,
                'jenis_peringatan' => $jenisPeringatan,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'tanggal_terbit' => $this->resolveTanggalSuratInput($request),
                'tanggal_kejadian' => $this->parseDateOnlyInput($request->input('tanggal_kejadian')),
                'jenis_pelanggaran' => $dasarItems !== [] ? mb_substr($dasarItems[0], 0, 150) : null,
                'uraian_pelanggaran' => SuratPeringatanListField::encode($request->input('uraian_pelanggaran')) ?: null,
                'catatan_hrd' => trim((string) ($request->input('catatan_hrd') ?? $request->input('catatan') ?? '')) ?: null,
                'masa_berlaku_bulan' => $this->resolveMasaBerlakuBulan($request),
                'id_surat_sebelumnya' => $documentService->resolveIdSuratSebelumnya($karyawanId, $jenisPeringatan),
                'status' => SuratPeringatanStatus::DRAFT,
                'created_by' => $this->karyawan,
                'is_active' => true,
                'created_at' => $now,
            ];
            if (Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')) {
                $fill['dasar_penerbitan'] = SuratPeringatanListField::encode($request->input('dasar_penerbitan')) ?: null;
            }
            if (Schema::hasColumn('surat_peringatan_disipliner', 'source')) {
                $fill['source'] = 'manual';
            }
            $letter->fill($fill);
            $letter->fill($this->sanksiAttributesFromRequest($request));
            $letter->timestamps = false;
            $letter->save();
            $letter->timestamps = true;
            app(SuratGantiRugiSpawnService::class)->syncFromSuratPeringatan($letter, $this->karyawan);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat peringatan berhasil dibuat. Ajukan ke SPV dari tab Pembuatan.',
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

    public function update(Request $request, SuratPeringatanDocumentService $documentService)
    {
        DB::beginTransaction();

        try {
            $this->validate($request, [
                'id' => 'required|integer',
            ]);

            $letter = SuratPeringatanDisipliner::query()
                ->where('id', (int) $request->id)
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            if (!$this->workflow->canStaffEdit((string) $letter->status)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak dapat diubah setelah diajukan ke verifikasi SPV.',
                ], 422);
            }

            $strict = !in_array((string) $letter->status, [SuratPeringatanStatus::TODO], true);
            $validation = $this->validatePayload($request, (int) $letter->id, $strict);
            if ($validation !== true) {
                DB::rollBack();

                return $validation;
            }

            $karyawanId = (int) $request->karyawan_id;
            if (!$this->employeeExists($karyawanId)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Data karyawan tidak ditemukan.',
                ], 404);
            }

            $now = Carbon::now('Asia/Jakarta');
            $nomorData = $this->resolveNomorSuratData($request, $letter);
            $unique = $this->assertNomorSuratUnique($nomorData['nomor_surat'], (int) $letter->id);
            if ($unique !== true) {
                DB::rollBack();

                return $unique;
            }
            $documentService = app(SuratPeringatanDocumentService::class);
            $jenisPeringatan = $this->resolveJenisPeringatan($request, (string) $letter->jenis_peringatan);
            $documentService->assertCanIssue($jenisPeringatan, $karyawanId, (int) $letter->id);

            $dasarItems = SuratPeringatanListField::decode($request->input('dasar_penerbitan'));
            $fill = [
                'karyawan_id' => $karyawanId,
                'jenis_peringatan' => $jenisPeringatan,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'tanggal_terbit' => $this->resolveTanggalSuratInput($request, $letter),
                'tanggal_kejadian' => $this->parseDateOnlyInput($request->input('tanggal_kejadian')),
                'jenis_pelanggaran' => $dasarItems !== [] ? mb_substr($dasarItems[0], 0, 150) : null,
                'uraian_pelanggaran' => SuratPeringatanListField::encode($request->input('uraian_pelanggaran')) ?: null,
                'catatan_hrd' => trim((string) ($request->input('catatan_hrd') ?? $request->input('catatan') ?? '')) ?: null,
                'masa_berlaku_bulan' => $this->resolveMasaBerlakuBulan($request, (int) ($letter->masa_berlaku_bulan ?: 0)),
                'id_surat_sebelumnya' => $documentService->resolveIdSuratSebelumnya($karyawanId, $jenisPeringatan),
                'updated_by' => $this->karyawan,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')) {
                $fill['dasar_penerbitan'] = SuratPeringatanListField::encode($request->input('dasar_penerbitan')) ?: null;
            }
            $letter->fill($fill);
            $letter->fill($this->sanksiAttributesFromRequest($request));
            $letter->save();
            app(SuratGantiRugiSpawnService::class)->syncFromSuratPeringatan($letter, $this->karyawan);

            $documentService->invalidateStoredPdf($letter);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat peringatan berhasil diperbarui.',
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

    public function submit(Request $request)
    {
        DB::beginTransaction();

        try {
            $letter = $this->findLetterModel($this->resolveId($request));
            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            if (!$this->workflow->canStaffSubmit((string) $letter->status)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak dapat diajukan pada status ini.',
                ], 422);
            }

            $validation = $this->validatePayload($this->requestFromLetter($letter, $request), (int) $letter->id);
            if ($validation !== true) {
                DB::rollBack();

                return $validation;
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratPeringatanStatus::MENUNGGU_VERIFIKASI;
            if (Schema::hasColumn('surat_peringatan_disipliner', 'submitted_by')) {
                $letter->submitted_by = $this->karyawan;
            }
            if (Schema::hasColumn('surat_peringatan_disipliner', 'submitted_at')) {
                $letter->submitted_at = $now;
            }
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat peringatan diajukan ke verifikasi SPV.',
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

    public function verify(Request $request)
    {
        DB::beginTransaction();

        try {
            $this->workflow->assertCanVerify($this->grade);
            $letter = $this->findLetterModel($this->resolveId($request));
            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            if ($letter->status !== SuratPeringatanStatus::MENUNGGU_VERIFIKASI) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak dalam antre verifikasi SPV.',
                ], 422);
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratPeringatanStatus::MENUNGGU_PENGESAHAN;
            if (Schema::hasColumn('surat_peringatan_disipliner', 'verified_by')) {
                $letter->verified_by = $this->karyawan;
            }
            if (Schema::hasColumn('surat_peringatan_disipliner', 'verified_at')) {
                $letter->verified_at = $now;
            }
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Data surat peringatan berhasil diverifikasi SPV.',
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

    public function void(Request $request, SuratPeringatanDocumentService $documentService)
    {
        $this->validate($request, [
            'id' => 'required|integer',
            'reason' => 'nullable|string|max:500',
        ]);

        DB::beginTransaction();

        try {
            $letter = $this->findLetterModel($this->resolveId($request));
            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            $status = (string) $letter->status;
            $reason = trim((string) ($request->input('reason') ?? $request->input('notes') ?? ''));

            if (SuratPeringatanStatus::isPostPengesahan($status)) {
                $this->workflow->assertCanVoidManager($this->grade, $status);
            } elseif (in_array($status, [
                SuratPeringatanStatus::MENUNGGU_VERIFIKASI,
                SuratPeringatanStatus::MENUNGGU_PENGESAHAN,
            ], true)) {
                $this->workflow->assertCanVoidSpv($this->grade, $status);
            } else {
                throw new \RuntimeException('Anda tidak berhak void surat peringatan pada status ini.');
            }

            if ($reason === '') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Alasan void wajib diisi.',
                ], 422);
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratPeringatanStatus::VOID;
            $letter->is_active = false;
            $letter->void_by = $this->karyawan;
            $letter->void_at = $now;
            $letter->void_reason = $reason;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();
            $documentService->invalidateStoredPdf($letter);
            app(SuratGantiRugiSpawnService::class)->voidFromSuratPeringatan((int) $letter->id, $this->karyawan);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat peringatan di-void dan diarsipkan (nomor surat tetap terkunci).',
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function approve(
        Request $request,
        SuratPeringatanDocumentService $documentService,
        GenerateQrDocumentSuratPeringatan $qrService
    ) {
        $this->validate($request, [
            'id' => 'required|integer',
            'tanggal_terbit' => 'required|date',
        ]);

        DB::beginTransaction();

        try {
            $this->workflow->assertCanApproveManager($this->grade);
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            $letter = SuratPeringatanDisipliner::query()
                ->where('id', $record->id)
                ->where('is_active', true)
                ->first();

            if ($letter === null || $letter->status !== SuratPeringatanStatus::MENUNGGU_PENGESAHAN) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak dapat disahkan (belum diverifikasi SPV).',
                ], 422);
            }

            $qrFile = $qrService->sync($letter, $record, $this->karyawan);

            $svgPath = QrDocumentsStorage::svgPath($qrFile);
            if (!is_file($svgPath)) {
                throw new \RuntimeException('QR tidak tersimpan di: ' . $svgPath);
            }

            $signer = $this->resolveSignerFromCurrentUser();
            $tanggalTerbit = Carbon::parse((string) $request->input('tanggal_terbit'))
                ->timezone('Asia/Jakarta')
                ->format('Y-m-d');

            $now = Carbon::now('Asia/Jakarta');
            $bulan = (int) ($letter->masa_berlaku_bulan ?: SuratPeringatanDocumentService::DEFAULT_MASA_BERLAKU_BULAN);
            $validity = SuratPeringatanDocumentService::computeValidityRange($tanggalTerbit, $bulan);

            $letter->file_qr = $qrFile;
            $letter->status = SuratPeringatanStatus::KELENGKAPAN_DOKUMEN;
            $letter->tanggal_terbit = $tanggalTerbit;
            $letter->masa_berlaku_bulan = $bulan;
            $letter->tanggal_berlaku_mulai = $validity['mulai'];
            $letter->tanggal_berlaku_selesai = $validity['selesai'];
            $letter->published_by = $this->karyawan;
            if (Schema::hasColumn('surat_peringatan_disipliner', 'published_at')) {
                $letter->published_at = $now;
            }
            $letter->nama_penandatangan = $signer['nama'] ?: null;
            $letter->jabatan_penandatangan = $signer['jabatan'] ?: null;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();
            $letter->refresh();
            app(SuratGantiRugiSpawnService::class)->syncFromSuratPeringatan($letter, $this->karyawan);

            $documentService->invalidateStoredPdf($letter);
            $documentService->generateAndStorePdf($letter->fresh(), $record);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat peringatan berhasil disahkan. Lanjutkan unduh TTD basah di tab Kelengkapan Dokumen.',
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

    public function repairQr(
        Request $request,
        GenerateQrDocumentSuratPeringatan $qrService,
        SuratPeringatanDocumentService $documentService
    ) {
        try {
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            $letter = SuratPeringatanDisipliner::query()
                ->where('id', $record->id)
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            $linked = trim((string) ($letter->file_qr ?? ''));
            if ($linked !== '' && GenerateQrDocumentSuratPeringatan::ensurePublicSvgForFile($linked)) {
                $svgPath = QrDocumentsStorage::svgPath($linked);

                return response()->json([
                    'success' => true,
                    'message' => 'QR sudah ada; tidak dibuat ulang.',
                    'data' => [
                        'file_qr' => $linked,
                        'svg_path' => $svgPath,
                    ],
                ], 200);
            }

            $qrFile = $qrService->sync($letter, $record, $this->karyawan);
            $svgPath = QrDocumentsStorage::svgPath($qrFile);

            if (!is_file($svgPath)) {
                return response()->json([
                    'success' => false,
                    'message' => 'QR gagal disimpan ke: ' . $svgPath,
                ], 422);
            }

            $letter->file_qr = $qrFile;
            $letter->save();
            $documentService->invalidateStoredPdf($letter);

            return response()->json([
                'success' => true,
                'message' => 'QR berhasil disimpan.',
                'data' => [
                    'file_qr' => $qrFile,
                    'svg_path' => $svgPath,
                ],
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function destroy(Request $request, SuratPeringatanDocumentService $documentService)
    {
        DB::beginTransaction();

        try {
            $record = SuratPeringatanDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($record === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            if (!$this->workflow->canStaffDelete((string) $record->status)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak dapat dihapus setelah diverifikasi SPV.',
                ], 422);
            }

            $documentService->invalidateStoredPdf($record);

            if (Schema::hasTable('bak_investigasi_surat_sanksi')) {
                DB::table('bak_investigasi_surat_sanksi')
                    ->where('jenis', BakInvestigasiService::JENIS_SP)
                    ->where('surat_id', (int) $record->id)
                    ->delete();
            }

            if (Schema::hasColumn('bak_investigasi', 'sanksi_surat_peringatan_id')) {
                DB::table('bak_investigasi')
                    ->where('sanksi_surat_peringatan_id', (int) $record->id)
                    ->update(['sanksi_surat_peringatan_id' => null]);
            }

            $record->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat peringatan dihapus permanen dari sistem.',
            ], 200);
        } catch (\Throwable $ex) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 500);
        }
    }

    public function rerenderPdf(Request $request, DisiplinerPdfFixingService $fixingService)
    {
        try {
            $this->validate($request, [
                'id' => 'required|integer',
            ]);

            $data = $fixingService->regenerate(DisiplinerPdfFixingService::JENIS_SP, (int) $request->id);

            return response()->json([
                'success' => true,
                'message' => 'PDF surat peringatan berhasil di-render ulang.',
                'data' => $data,
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function uploadTtdBasah(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer',
        ]);

        try {
            $letter = $this->findLetterModel($this->resolveId($request));
            if ($letter === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            if ($letter->status !== SuratPeringatanStatus::KELENGKAPAN_DOKUMEN) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unggah TTD basah hanya pada tab Kelengkapan Dokumen (setelah pengesahan Manager).',
                ], 422);
            }

            $files = $request->file('arsip');
            if ($files === null) {
                $files = $request->file('arsip_ttd_basah');
            }
            if ($files === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pilih file arsip (PDF/gambar).',
                ], 422);
            }

            if (!is_array($files)) {
                $files = [$files];
            }

            $nomor = (string) $letter->nomor_surat;
            $karyawanId = (int) $letter->karyawan_id;
            $dir = SuratPeringatanTtdBasahStorage::publicDirectoryForKaryawan($karyawanId);
            $stored = SuratPeringatanTtdBasahStorage::decodeList($letter->arsip_ttd_basah);
            $now = Carbon::now('Asia/Jakarta')->format('YmdHis');
            $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '_', $nomor);

            foreach ($files as $file) {
                if ($file === null || !$file->isValid()) {
                    continue;
                }
                $ext = strtolower($file->getClientOriginalExtension() ?: 'pdf');
                if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Format file tidak didukung. Gunakan PDF atau gambar.',
                    ], 422);
                }
                $targetName = $safeNumber . '-HASIL-TTD-' . $now . '-' . Str::random(4) . '.' . $ext;
                $file->move($dir, $targetName);
                $stored[] = $targetName;
            }

            $stored = array_values(array_unique($stored));
            if ($stored === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tidak ada file valid yang diunggah.',
                ], 422);
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->arsip_ttd_basah = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $letter->status = SuratPeringatanStatus::ISSUED;
            if (Schema::hasColumn('surat_peringatan_disipliner', 'kelengkapan_by')) {
                $letter->kelengkapan_by = $this->karyawan;
            }
            if (Schema::hasColumn('surat_peringatan_disipliner', 'kelengkapan_at')) {
                $letter->kelengkapan_at = $now;
            }
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();

            return response()->json([
                'success' => true,
                'message' => 'Dokumen TTD basah diunggah. Surat pindah ke Dokumen Rilis.',
                'released' => true,
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function deleteTtdBasahFile(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer',
            'file_name' => 'required|string|max:255',
        ]);

        try {
            $letter = $this->findLetterModel($this->resolveId($request));
            if ($letter === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            if ($letter->status !== SuratPeringatanStatus::KELENGKAPAN_DOKUMEN) {
                return response()->json([
                    'success' => false,
                    'message' => 'File TTD basah tidak dapat dihapus setelah dokumen rilis.',
                ], 422);
            }

            $fileName = SuratPeringatanTtdBasahStorage::normalizeStoredName((string) $request->input('file_name'));
            $stored = SuratPeringatanTtdBasahStorage::decodeList($letter->arsip_ttd_basah);
            if (!in_array($fileName, $stored, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File arsip tidak ditemukan.',
                ], 404);
            }

            $abs = SuratPeringatanTtdBasahStorage::resolveAbsolutePath(
                (int) $letter->karyawan_id,
                (string) $letter->nomor_surat,
                $fileName
            );
            if ($abs !== '' && is_file($abs)) {
                @unlink($abs);
            }

            $stored = array_values(array_filter($stored, static fn ($n) => $n !== $fileName));
            $letter->arsip_ttd_basah = json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = Carbon::now('Asia/Jakarta');
            $letter->save();

            return response()->json([
                'success' => true,
                'message' => 'File arsip dihapus.',
                'data' => $this->toApiPayload($this->findActiveRecord($letter->id)),
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 422);
        }
    }

    public function printPdf(Request $request, SuratPeringatanDocumentService $documentService)
    {
        try {
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat peringatan tidak ditemukan.',
                ], 404);
            }

            $letter = SuratPeringatanDisipliner::query()->find($record->id);

            if (!empty($letter->file_qr)) {
                GenerateQrDocumentSuratPeringatan::ensurePublicSvgForFile($letter->file_qr);
            }

            $variant = strtolower(trim((string) $request->input('variant', 'digital')));
            if ($variant === 'arsip') {
                $fileName = SuratPeringatanTtdBasahStorage::normalizeStoredName((string) $request->input('file_name'));
                if ($fileName === '') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Nama file arsip wajib.',
                    ], 422);
                }

                $stored = SuratPeringatanTtdBasahStorage::decodeList($letter->arsip_ttd_basah ?? null);
                if (!in_array($fileName, $stored, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'File arsip tidak terdaftar pada surat ini.',
                    ], 404);
                }

                $abs = SuratPeringatanTtdBasahStorage::resolveAbsolutePath(
                    (int) $letter->karyawan_id,
                    (string) $letter->nomor_surat,
                    $fileName
                );
                if ($abs === '' || !is_file($abs) || filesize($abs) <= 0) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Berkas arsip tidak ditemukan di server.',
                    ], 404);
                }

                $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $mimeMap = [
                    'pdf' => 'application/pdf',
                    'jpg' => 'image/jpeg',
                    'jpeg' => 'image/jpeg',
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                ];
                $mime = $mimeMap[$ext] ?? 'application/octet-stream';
                $relative = SuratPeringatanTtdBasahStorage::resolveRelativePath(
                    (int) $letter->karyawan_id,
                    (string) $letter->nomor_surat,
                    $fileName
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Berkas arsip siap.',
                    'data' => base64_encode((string) file_get_contents($abs)),
                    'pdf_ready' => $ext === 'pdf',
                    'file_ready' => true,
                    'variant' => 'arsip',
                    'content_type' => $mime,
                    'file_name' => $fileName,
                    'file_path' => $relative,
                ], 200);
            }

            if ($variant === 'manual') {
                $pdfBinary = $documentService->resolveManualPdfBinary($letter, $record);
                $letter->refresh();

                return response()->json([
                    'success' => true,
                    'message' => 'PDF TTD basah siap.',
                    'data' => base64_encode($pdfBinary),
                    'pdf_ready' => true,
                    'variant' => 'manual',
                    'file_name' => $letter->nama_berkas_manual ?: ($letter->nomor_surat . '-TTD-BASAH.pdf'),
                    'file_path' => $letter->file_path_manual,
                ], 200);
            }

            $pdfBinary = $documentService->resolvePdfBinary($letter, $record);
            $letter->refresh();

            return response()->json([
                'success' => true,
                'message' => 'PDF surat peringatan siap.',
                'data' => base64_encode($pdfBinary),
                'pdf_ready' => true,
                'variant' => 'digital',
                'file_name' => $letter->nama_berkas ?: ($letter->nomor_surat . '.pdf'),
                'file_path' => $letter->file_path,
                'file_path_manual' => $letter->file_path_manual ?? null,
                'nama_berkas_manual' => $letter->nama_berkas_manual ?? null,
            ], 200);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => $ex->getMessage(),
            ], 500);
        }
    }

    /**
     * Filter kolom DataTables (Collection engine tidak punya filterColumn).
     * Tanggal kejadian + kolom DB; sisanya (mis. dasar_penerbitan_label) difilter Yajra di koleksi.
     */
    private function applyIndexOrderOnQuery($query, Request $request): void
    {
        $order = $request->input('order');
        if (!is_array($order) || $order === []) {
            $query->orderByDesc('spd.tanggal_kejadian')->orderByDesc('spd.id');

            return;
        }

        $first = $order[0] ?? null;
        if (!is_array($first)) {
            $query->orderByDesc('spd.tanggal_kejadian')->orderByDesc('spd.id');

            return;
        }

        $orderColIndex = (int) ($first['column'] ?? -1);
        $orderDir = strtolower((string) ($first['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $columns = $request->input('columns', []);
        $colDef = is_array($columns[$orderColIndex] ?? null) ? $columns[$orderColIndex] : [];
        $name = trim((string) ($colDef['name'] ?? $colDef['data'] ?? ''));

        $map = [
            'nomor_surat' => 'spd.nomor_surat',
            'status' => 'spd.status',
            'jenis_peringatan' => 'spd.jenis_peringatan',
            'tanggal_kejadian' => 'spd.tanggal_kejadian',
            'nama_karyawan' => 'mk.nama_lengkap',
            'divisi' => 'md.nama_divisi',
            'dibuat_oleh_label' => 'spd.created_by',
            'created_at' => 'spd.created_at',
            'dasar_penerbitan_label' => Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')
                ? 'spd.dasar_penerbitan'
                : 'spd.uraian_pelanggaran',
        ];

        if ($name !== '' && isset($map[$name])) {
            $query->orderBy($map[$name], $orderDir);

            return;
        }

        $query->orderByDesc('spd.tanggal_kejadian')->orderByDesc('spd.id');
    }

    /**
     * Filter kolom pada koleksi payload (setelah decorate), agar search/sort sesuai tampilan grid.
     *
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
            if ($name === 'tanggal_kejadian') {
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
            case 'dasar_penerbitan_label':
                $items = is_array($row['dasar_penerbitan'] ?? null)
                    ? $row['dasar_penerbitan']
                    : SuratPeringatanListField::decode($row['dasar_penerbitan'] ?? $row['dasar_penerbitan_label'] ?? '');
                $haystack = implode(' ', array_map('strval', $items));
                break;
            case 'jenis_peringatan':
                $haystack = (string) ($row['jenis_peringatan'] ?? $row['jenis_peringatan_label'] ?? '');
                break;
            case 'tanggal_kejadian':
                $haystack = trim(
                    (string) ($row['tanggal_kejadian'] ?? '') . ' ' . (string) ($row['tanggal_kejadian_label'] ?? '')
                );
                break;
            case 'created_at':
                $haystack = trim(
                    (string) ($row['created_at'] ?? '') . ' ' . (string) ($row['created_at_label'] ?? '')
                );
                break;
            case 'nama_karyawan':
                $haystack = trim(
                    (string) ($row['nama_karyawan'] ?? '') . ' ' . (string) ($row['nama_lengkap'] ?? '') . ' ' . (string) ($row['nik_karyawan'] ?? '')
                );
                break;
            case 'divisi':
                $haystack = (string) ($row['divisi'] ?? '');
                break;
            case 'status':
                $status = strtolower(trim((string) ($row['status'] ?? '')));
                if ($needle === $status) {
                    return true;
                }
                $haystack = trim(
                    $status . ' ' . (string) ($row['status_label'] ?? '')
                );
                break;
            default:
                $val = $row[$name] ?? '';
                if (is_array($val)) {
                    $haystack = implode(' ', array_map('strval', $val));
                } else {
                    $haystack = (string) $val;
                }
        }

        return mb_stripos($haystack, $needle) !== false;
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
                case 'tanggal_kejadian':
                    if (preg_match('/^(\d{4})-(\d{2})$/', $search, $ym)) {
                        $query->where('spd.tanggal_kejadian', 'like', $ym[1] . '-' . $ym[2] . '-%');
                    } elseif (preg_match('/^(\d{4}-\d{2}-\d{2})/', $search, $ymd)) {
                        $query->whereDate('spd.tanggal_kejadian', substr($ymd[1], 0, 10));
                    } else {
                        $query->where('spd.tanggal_kejadian', 'like', '%' . $search . '%');
                    }
                    break;
                case 'nomor_surat':
                    $query->where('spd.nomor_surat', 'like', '%' . $search . '%');
                    break;
                case 'jenis_peringatan':
                    $query->where('spd.jenis_peringatan', 'like', '%' . $search . '%');
                    break;
                case 'dasar_penerbitan_label':
                    if (Schema::hasColumn('surat_peringatan_disipliner', 'dasar_penerbitan')) {
                        $query->where('spd.dasar_penerbitan', 'like', '%' . $search . '%');
                    } else {
                        $query->where('spd.uraian_pelanggaran', 'like', '%' . $search . '%');
                    }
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
                case 'dibuat_oleh_label':
                    $query->where('spd.created_by', 'like', '%' . $search . '%');
                    break;
                case 'created_at':
                    $query->where('spd.created_at', 'like', '%' . $search . '%');
                    break;
            }
        }
    }

    private function baseQuery(bool $rekapAll = false)
    {
        $query = SuratPeringatanDisipliner::query()
            ->from('surat_peringatan_disipliner as spd')
            ->leftJoin('master_karyawan as mk', 'spd.karyawan_id', '=', 'mk.id')
            ->leftJoin('master_divisi as md', 'mk.id_department', '=', 'md.id');

        if ($rekapAll) {
            $query->whereIn('spd.status', SuratPeringatanStatus::rekapAllStatuses());
        } else {
            $query->where('spd.is_active', true);
        }

        $query->select(
                'spd.id',
                'spd.karyawan_id',
                'spd.jenis_peringatan',
                'spd.nomor_surat',
                'spd.tanggal_kejadian',
                'spd.jenis_pelanggaran',
                'spd.uraian_pelanggaran',
                'spd.catatan_hrd',
                'spd.bentuk_sanksi',
                'spd.masa_berlaku_bulan',
                'spd.tanggal_berlaku_mulai',
                'spd.tanggal_berlaku_selesai',
                'spd.status',
                'spd.nama_berkas',
                'spd.file_path',
                'spd.file_size',
                'spd.tanggal_terbit',
                'spd.file_qr',
                'spd.nama_penandatangan',
                'spd.jabatan_penandatangan',
                'spd.created_by',
                'spd.updated_by',
                'spd.published_by',
                'spd.created_at',
                'spd.updated_at',
                'mk.nik_karyawan',
                'mk.nama_lengkap',
                'mk.department',
                'mk.jabatan',
                'md.nama_divisi'
            );

        foreach ([
            'dasar_penerbitan',
            'dengan_sanksi',
            'jenis_sanksi',
            'sanksi_lainnya_text',
            'harga_dasar_barang',
            'persentase_ganti_rugi',
            'nominal_ganti_rugi',
            'surat_ganti_rugi_id',
            'nama_berkas_manual',
            'file_path_manual',
            'source',
            'bak_investigasi_id',
            'submitted_by',
            'submitted_at',
            'verified_by',
            'verified_at',
            'void_by',
            'void_at',
            'void_reason',
            'arsip_ttd_basah',
            'published_at',
            'kelengkapan_by',
            'kelengkapan_at',
        ] as $col) {
            if (Schema::hasColumn('surat_peringatan_disipliner', $col)) {
                $query->addSelect('spd.' . $col);
            }
        }

        return $query;
    }

    private function findActiveRecord($id)
    {
        if ((int) $id <= 0) {
            return null;
        }

        return $this->baseQuery()->where('spd.id', (int) $id)->first();
    }

    private function decorate($item)
    {
        if ($item === null) {
            return null;
        }

        $item->nama_karyawan = $item->nama_lengkap ?: '-';
        $item->divisi = $item->nama_divisi ?: ($item->department ?: '-');
        $item->status_label = SuratPeringatanStatus::label($item->status);
        $stub = new SuratPeringatanDisipliner();
        $stub->status = $item->status;
        $caps = $this->workflow->capabilityFlags($stub, $this->grade);
        foreach ($caps as $key => $value) {
            $item->{$key} = $value;
        }
        $arsipNames = SuratPeringatanTtdBasahStorage::decodeList($item->arsip_ttd_basah ?? null);
        $item->arsip_ttd_basah_items = SuratPeringatanTtdBasahStorage::expandForApi(
            (int) ($item->karyawan_id ?? 0),
            (string) $item->nomor_surat,
            $arsipNames
        );
        $item->has_arsip_ttd_basah = $arsipNames !== [];
        $tanggalKejadian = $this->formatDateOnlyForApi(
            $item->getRawOriginal('tanggal_kejadian') ?? $item->tanggal_kejadian
        );
        $item->tanggal_kejadian_label = $tanggalKejadian
            ? $this->formatIndoLongDateLabel($tanggalKejadian)
            : '-';
        $item->tanggal_kejadian = $tanggalKejadian;
        $rawDasar = $item->getRawOriginal('dasar_penerbitan') ?? $item->dasar_penerbitan ?? null;
        if ($rawDasar === null || $rawDasar === '') {
            $rawDasar = $item->getRawOriginal('jenis_pelanggaran') ?? $item->jenis_pelanggaran ?? '';
        }
        $rawUraian = $item->getRawOriginal('uraian_pelanggaran') ?? $item->uraian_pelanggaran;
        $dasarItems = SuratPeringatanListField::decode($rawDasar);
        $uraianItems = SuratPeringatanListField::decode($rawUraian);

        $item->jenis_peringatan = strtoupper(trim((string) ($item->jenis_peringatan ?? 'SP1'))) ?: 'SP1';
        $item->jenis_peringatan_label = $item->jenis_peringatan;
        $item->dasar_penerbitan = $dasarItems;
        $item->uraian_pelanggaran = $uraianItems;
        $item->dasar_penerbitan_label = $dasarItems !== [] ? implode(' · ', $dasarItems) : '-';
        $item->uraian_pelanggaran_label = $uraianItems !== [] ? implode(' · ', $uraianItems) : '-';
        $item->catatan_hrd = (string) ($item->catatan_hrd ?? '');
        $item->masa_berlaku_bulan = (int) ($item->masa_berlaku_bulan ?: SuratPeringatanDocumentService::DEFAULT_MASA_BERLAKU_BULAN);
        $item->dengan_sanksi = (bool) ($item->dengan_sanksi ?? false);
        $item->nominal_ganti_rugi_label = $item->nominal_ganti_rugi
            ? Terbilang::formatRp($item->nominal_ganti_rugi)
            : null;
        $item->nominal_ganti_rugi_terbilang = $item->nominal_ganti_rugi
            ? Terbilang::rupiah($item->nominal_ganti_rugi)
            : null;
        $item->has_document = !empty($item->file_path);
        $item->has_qr = !empty($item->file_qr);
        $item->can_approve = (bool) ($item->can_approve ?? false);
        $item->dibuat_oleh_label = trim((string) ($item->created_by ?? '')) ?: '-';
        $updatedBy = trim((string) ($item->updated_by ?? ''));
        $item->was_edited = $updatedBy !== '';
        $item->diubah_oleh_label = $item->was_edited ? $updatedBy : '-';
        $item->diterbitkan_oleh_label = trim((string) ($item->published_by ?? '')) ?: '-';
        $item->kelengkapan_oleh_label = trim((string) ($item->kelengkapan_by ?? '')) ?: null;
        $item->created_at_label = $item->created_at
            ? Carbon::parse($item->created_at)->timezone('Asia/Jakarta')->format('d-m-Y H:i')
            : '-';
        $item->updated_at_label = $item->was_edited && $item->updated_at
            ? Carbon::parse($item->updated_at)->timezone('Asia/Jakarta')->format('d-m-Y H:i')
            : '-';
        $item->submitted_at_label = $item->submitted_at
            ? Carbon::parse($item->submitted_at)->timezone('Asia/Jakarta')->format('d-m-Y H:i')
            : null;
        $item->verified_at_label = $item->verified_at
            ? Carbon::parse($item->verified_at)->timezone('Asia/Jakarta')->format('d-m-Y H:i')
            : null;
        $issuedAt = $item->published_at ?? null;
        if (!$issuedAt && SuratPeringatanStatus::isPostPengesahan((string) ($item->status ?? '')) && !empty($item->published_by)) {
            $issuedAt = $item->updated_at ?? null;
        }
        $item->issued_at = $issuedAt
            ? Carbon::parse($issuedAt)->timezone('Asia/Jakarta')->format('Y-m-d H:i:s')
            : null;
        $item->issued_at_label = $issuedAt
            ? Carbon::parse($issuedAt)->timezone('Asia/Jakarta')->format('d-m-Y H:i')
            : null;
        $kelengkapanAt = $item->kelengkapan_at ?? null;
        $item->kelengkapan_at = $kelengkapanAt
            ? Carbon::parse($kelengkapanAt)->timezone('Asia/Jakarta')->format('Y-m-d H:i:s')
            : null;
        $item->kelengkapan_at_label = $kelengkapanAt
            ? Carbon::parse($kelengkapanAt)->timezone('Asia/Jakarta')->format('d-m-Y H:i')
            : null;
        $item->diajukan_oleh_label = trim((string) ($item->submitted_by ?? '')) ?: null;
        $item->diverifikasi_oleh_label = trim((string) ($item->verified_by ?? '')) ?: null;

        return $item;
    }

    /** Normalisasi baris untuk API / DataTables (tanggal tanpa ISO UTC yang geser hari). */
    private function toApiPayload($item): ?array
    {
        if ($item === null) {
            return null;
        }

        $this->decorate($item);
        $tanggalKejadian = $this->formatDateOnlyForApi($item->getRawOriginal('tanggal_kejadian'));

        $payload = $item->toArray();
        $payload['tanggal_kejadian'] = $tanggalKejadian;
        $payload['tanggal_terbit'] = $this->formatDateOnlyForApi(
            $item->getRawOriginal('tanggal_terbit') ?? $item->tanggal_terbit ?? null
        );
        $payload['tanggal_berlaku_mulai'] = $this->formatDateOnlyForApi(
            $item->getRawOriginal('tanggal_berlaku_mulai') ?? $item->tanggal_berlaku_mulai ?? null
        );
        $payload['tanggal_berlaku_selesai'] = $this->formatDateOnlyForApi(
            $item->getRawOriginal('tanggal_berlaku_selesai') ?? $item->tanggal_berlaku_selesai ?? null
        );

        return $payload;
    }

    private function validatePayload(Request $request, ?int $excludeLetterId = null, bool $strict = true)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
            'tanggal_terbit' => 'nullable|date',
            'tanggal_kejadian' => 'nullable|date',
            'jenis_peringatan' => 'nullable|string|max:10',
            'dasar_penerbitan' => 'nullable',
            'uraian_pelanggaran' => 'nullable',
            'catatan_hrd' => 'nullable|string',
            'masa_berlaku_bulan' => 'nullable|integer|min:1|max:60',
            'nomor_surat' => 'nullable|string|max:100',
            'document_number' => 'nullable|string|max:100',
        ]);

        if ($strict) {
            $jenis = $this->resolveJenisPeringatan($request);
            if (!in_array($jenis, ['SP1', 'SP2', 'SP3'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jenis peringatan wajib diisi (SP1/SP2/SP3).',
                ], 422);
            }

            if (SuratPeringatanListField::decode($request->input('dasar_penerbitan')) === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dasar penerbitan surat peringatan wajib diisi.',
                ], 422);
            }

            if (SuratPeringatanListField::decode($request->input('uraian_pelanggaran')) === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Uraian pelanggaran wajib diisi.',
                ], 422);
            }

            if ($this->resolveMasaBerlakuBulan($request) < 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'Masa berlaku wajib diisi (bulan).',
                ], 422);
            }

            if ($this->parseDateOnlyInput($request->input('tanggal_terbit')) === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tanggal surat wajib diisi.',
                ], 422);
            }

            $sanksiError = $this->validateSanksiPayload($request);
            if ($sanksiError !== true) {
                return $sanksiError;
            }
        }

        if (!$this->workflow->usesAutoNomorSurat()) {
            $nomorSurat = trim((string) ($request->nomor_surat ?? $request->document_number ?? ''));
            if ($nomorSurat === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Nomor surat wajib diisi.',
                ], 422);
            }

            if ($this->nomorSuratSudahDipakai($nomorSurat, $excludeLetterId)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nomor surat sudah digunakan (termasuk arsip void). Gunakan nomor lain.',
                ], 422);
            }
        }

        return true;
    }

    private function validateSanksiPayload(Request $request)
    {
        $denganSanksi = $this->requestFlag($request, 'dengan_sanksi');
        if (!$denganSanksi) {
            return true;
        }

        $jenisList = DisiplinerSanksiJenis::decode($request->input('jenis_sanksi'));
        if ($jenisList === []) {
            return response()->json([
                'success' => false,
                'message' => 'Pilih jenis sanksi: Ganti rugi dan/atau Lainnya.',
            ], 422);
        }

        if (DisiplinerSanksiJenis::hasLainnya($jenisList)
            && trim((string) $request->input('sanksi_lainnya_text', '')) === ''
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Isian sanksi lainnya wajib diisi.',
            ], 422);
        }

        if (DisiplinerSanksiJenis::hasGantiRugi($jenisList)) {
            $harga = $this->parseMoneyInput($request->input('harga_dasar_barang'));
            $persen = (float) str_replace(',', '.', (string) $request->input('persentase_ganti_rugi', 0));
            if ($harga <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Harga dasar barang wajib diisi.',
                ], 422);
            }
            if ($persen < 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Persentase ganti rugi tidak boleh negatif.',
                ], 422);
            }
        }

        return true;
    }

    private function sanksiAttributesFromRequest(Request $request): array
    {
        if (!Schema::hasColumn('surat_peringatan_disipliner', 'dengan_sanksi')) {
            return [];
        }

        $denganSanksi = $this->requestFlag($request, 'dengan_sanksi');
        $jenis = $denganSanksi ? DisiplinerSanksiJenis::encode($request->input('jenis_sanksi')) : null;
        $hasGantiRugi = $denganSanksi && DisiplinerSanksiJenis::hasGantiRugi($jenis);
        $hasLainnya = $denganSanksi && DisiplinerSanksiJenis::hasLainnya($jenis);
        $harga = $hasGantiRugi ? $this->parseMoneyInput($request->input('harga_dasar_barang')) : null;
        $persen = $hasGantiRugi
            ? (float) str_replace(',', '.', (string) $request->input('persentase_ganti_rugi', 0))
            : null;
        $nominal = ($harga && $persen) ? round($harga * $persen / 100, 0) : null;

        return [
            'dengan_sanksi' => $denganSanksi,
            'jenis_sanksi' => $jenis,
            'sanksi_lainnya_text' => $hasLainnya
                ? trim((string) $request->input('sanksi_lainnya_text', ''))
                : null,
            'harga_dasar_barang' => $harga,
            'persentase_ganti_rugi' => $persen,
            'nominal_ganti_rugi' => $nominal,
        ];
    }

    private function requestFlag(Request $request, string $key): bool
    {
        $raw = $request->input($key, false);
        if (is_bool($raw)) {
            return $raw;
        }

        return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }

    private function parseMoneyInput($value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        $raw = preg_replace('/[^0-9]/', '', (string) $value);

        return $raw === '' ? 0.0 : (float) $raw;
    }

    private function parseDateOnlyInput($value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            return $m[1];
        }

        return Carbon::parse($raw)->timezone('Asia/Jakarta')->format('Y-m-d');
    }

    private function resolveTanggalSuratInput(Request $request, ?SuratPeringatanDisipliner $letter = null): string
    {
        $parsed = $this->parseDateOnlyInput($request->input('tanggal_terbit'));
        if ($parsed !== null) {
            return $parsed;
        }

        if ($letter !== null) {
            $existing = $this->formatDateOnlyForApi(
                $letter->getRawOriginal('tanggal_terbit') ?? $letter->tanggal_terbit ?? null
            );
            if ($existing !== null && $existing !== '') {
                return $existing;
            }
        }

        return Carbon::now('Asia/Jakarta')->format('Y-m-d');
    }

    private function formatDateOnlyForApi($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->timezone('Asia/Jakarta')->format('Y-m-d');
        }

        $raw = trim((string) $value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            return $m[1];
        }

        return Carbon::parse($raw)->timezone('Asia/Jakarta')->format('Y-m-d');
    }

    private function formatIndoLongDateLabel(string $ymd): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $ymd, $m)) {
            $ymd = $m[1];
        }

        return Carbon::createFromFormat('Y-m-d', $ymd, 'Asia/Jakarta')
            ->locale('id')
            ->translatedFormat('j F Y');
    }

    private function resolveNomorSuratData(Request $request, ?SuratPeringatanDisipliner $existing = null): array
    {
        $lock = DB::transactionLevel() > 0;

        if ($this->workflow->usesAutoNomorSurat()) {
            if ($existing === null) {
                return $this->workflow->generateNextNomorSurat(
                    $this->resolveJenisPeringatan($request),
                    $lock
                );
            }

            $existingNomor = trim((string) ($existing->nomor_surat ?? ''));
            $prefix = $this->workflow->buildNomorPrefix();
            if ($existingNomor !== '' && strpos($existingNomor, $prefix) === 0) {
                return $this->workflow->metaFromExistingNomor($existingNomor);
            }

            return $this->workflow->generateNextNomorSurat(
                (string) ($existing->jenis_peringatan ?? 'SP1'),
                $lock
            );
        }

        $nomorSurat = trim((string) ($request->nomor_surat ?? $request->document_number ?? ''));
        $year = (int) Carbon::now('Asia/Jakarta')->format('Y');
        $urutan = 0;
        if (preg_match('/ISL-10-SPRG-\d{2}(\d{4})$/', $nomorSurat, $matches)) {
            $urutan = (int) $matches[1];
        } elseif (preg_match('/(\d{1,6})$/', $nomorSurat, $matches)) {
            $urutan = (int) $matches[1];
        }

        return [
            'nomor_surat' => $nomorSurat,
            'tahun_nomor' => $year,
            'urutan_nomor' => max(0, $urutan),
        ];
    }

    private function assertNomorSuratUnique(string $nomor, int $exceptId = 0)
    {
        if ($nomor === '') {
            return response()->json([
                'success' => false,
                'message' => 'Nomor surat wajib diisi.',
            ], 422);
        }

        if ($this->nomorSuratSudahDipakai($nomor, $exceptId > 0 ? $exceptId : null)) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor surat sudah digunakan (termasuk arsip void).',
            ], 422);
        }

        return true;
    }

    private function resolveSignerFromCurrentUser(): array
    {
        if (!$this->user_id) {
            return ['nama' => '', 'jabatan' => ''];
        }

        $signer = MasterKaryawan::query()
            ->where('id', (int) $this->user_id)
            ->first();

        if ($signer === null) {
            return ['nama' => '', 'jabatan' => ''];
        }

        $namaRaw = trim((string) ($signer->nama_lengkap ?? ''));
        $nama = $namaRaw !== ''
            ? Str::title(mb_strtolower($namaRaw, 'UTF-8'))
            : '';

        return [
            'nama' => $nama,
            'jabatan' => trim((string) ($signer->jabatan ?? '')),
        ];
    }

    private function employeeExists(int $karyawanId): bool
    {
        return MasterKaryawan::query()
            ->where('id', $karyawanId)
            ->where('is_active', true)
            ->exists();
    }

    private function resolveId(Request $request): int
    {
        return (int) ($request->input('id') ?: $request->input('letter_id') ?: 0);
    }

    private function findLetterModel(int $id): ?SuratPeringatanDisipliner
    {
        if ($id <= 0) {
            return null;
        }

        return SuratPeringatanDisipliner::query()
            ->where('id', $id)
            ->where('is_active', true)
            ->first();
    }

    private function nomorSuratSudahDipakai(string $nomorSurat, ?int $excludeLetterId = null): bool
    {
        $nomor = trim($nomorSurat);
        if ($nomor === '') {
            return false;
        }

        $query = SuratPeringatanDisipliner::query()->where('nomor_surat', $nomor);
        if ($excludeLetterId !== null) {
            $query->where('id', '!=', $excludeLetterId);
        }

        return $query->exists();
    }

    private function requestFromLetter(SuratPeringatanDisipliner $letter, Request $incoming): Request
    {
        $merged = new Request(array_merge($incoming->all(), [
            'karyawan_id' => $incoming->input('karyawan_id', $letter->karyawan_id),
            'jenis_peringatan' => $incoming->input('jenis_peringatan', $letter->jenis_peringatan),
            'tanggal_terbit' => $incoming->input('tanggal_terbit', $letter->tanggal_terbit),
            'tanggal_kejadian' => $incoming->input('tanggal_kejadian', $letter->tanggal_kejadian),
            'dasar_penerbitan' => $incoming->input('dasar_penerbitan', $letter->dasar_penerbitan),
            'uraian_pelanggaran' => $incoming->input('uraian_pelanggaran', $letter->uraian_pelanggaran),
            'catatan_hrd' => $incoming->input('catatan_hrd', $letter->catatan_hrd),
            'masa_berlaku_bulan' => $incoming->input('masa_berlaku_bulan', $letter->masa_berlaku_bulan),
            'nomor_surat' => $incoming->input('nomor_surat', $letter->nomor_surat),
            'dengan_sanksi' => $incoming->input('dengan_sanksi', $letter->dengan_sanksi),
            'jenis_sanksi' => $incoming->input('jenis_sanksi', $letter->jenis_sanksi),
            'sanksi_lainnya_text' => $incoming->input('sanksi_lainnya_text', $letter->sanksi_lainnya_text),
            'harga_dasar_barang' => $incoming->input('harga_dasar_barang', $letter->harga_dasar_barang),
            'persentase_ganti_rugi' => $incoming->input('persentase_ganti_rugi', $letter->persentase_ganti_rugi),
        ]));

        return $merged;
    }

    private function resolveJenisPeringatan(Request $request, ?string $fallback = null): string
    {
        $raw = strtoupper(trim((string) ($request->input('jenis_peringatan') ?? $request->input('warning_type') ?? $fallback ?? '')));

        return in_array($raw, ['SP1', 'SP2', 'SP3'], true) ? $raw : 'SP1';
    }

    private function resolveMasaBerlakuBulan(Request $request, int $fallback = 0): int
    {
        $raw = $request->input('masa_berlaku_bulan');
        if ($raw === null || $raw === '') {
            return $fallback > 0 ? $fallback : SuratPeringatanDocumentService::DEFAULT_MASA_BERLAKU_BULAN;
        }

        $bulan = (int) $raw;
        if ($bulan < 1) {
            return SuratPeringatanDocumentService::DEFAULT_MASA_BERLAKU_BULAN;
        }

        return min(60, $bulan);
    }
}
