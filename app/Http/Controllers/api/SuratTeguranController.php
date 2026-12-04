<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterKaryawan;
use App\Models\SuratTeguranDisipliner;
use App\Services\DisiplinerPdfFixingService;
use App\Services\GenerateQrDocumentSuratTeguran;
use App\Services\SuratTeguranDocumentService;
use App\Services\BakInvestigasiService;
use App\Services\SuratTeguranWorkflowService;
use App\Support\QrDocumentsStorage;
use App\Services\SuratGantiRugiSpawnService;
use App\Support\DisiplinerSanksiJenis;
use App\Support\SuratTeguranListField;
use App\Support\SuratTeguranStatus;
use App\Support\Terbilang;
use App\Support\SuratTeguranTtdBasahStorage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Yajra\Datatables\Datatables;

class SuratTeguranController extends Controller
{
  /** @var SuratTeguranWorkflowService */
    private $workflow;

    public function __construct(Request $request, SuratTeguranWorkflowService $workflow)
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
                $query->whereYear('std.created_at', $periode);
            }

            $this->workflow->applyWorkflowTabFilter($query, $workflowTab);

            if ($request->filled('status')) {
                $query->where('std.status', strtolower(trim((string) $request->status)));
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
                    'message' => 'Surat teguran tidak ditemukan.',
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

    public function nextNomor(Request $request)
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->workflow->generateNextNomorSurat(false),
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

            $nomorData = $this->resolveNomorSuratData($request);
            $unique = $this->assertNomorSuratUnique($nomorData['nomor_surat']);
            if ($unique !== true) {
                DB::rollBack();

                return $unique;
            }
            $now = Carbon::now('Asia/Jakarta');

            $letter = new SuratTeguranDisipliner();
            $letter->fill([
                'karyawan_id' => $karyawanId,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'perihal' => SuratTeguranListField::encodePerihal($request->input('perihal')),
                'tanggal_terbit' => $this->resolveTanggalSuratInput($request),
                'tanggal_kejadian' => $this->parseDateOnlyInput($request->input('tanggal_kejadian')),
                'uraian_pelanggaran' => SuratTeguranListField::encode($request->input('uraian_pelanggaran')) ?: null,
                'status' => SuratTeguranStatus::DRAFT,
                'source' => 'manual',
                'created_by' => $this->karyawan,
                'is_active' => true,
                'created_at' => $now,
            ]);
            $letter->fill($this->sanksiAttributesFromRequest($request));
            $letter->timestamps = false;
            $letter->save();
            $letter->timestamps = true;
            app(SuratGantiRugiSpawnService::class)->syncFromSuratTeguran($letter, $this->karyawan);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat teguran berhasil dibuat. Menunggu pengesahan.',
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

    public function update(Request $request, SuratTeguranDocumentService $documentService)
    {
        DB::beginTransaction();

        try {
            $this->validate($request, [
                'id' => 'required|integer',
            ]);

            $letter = SuratTeguranDisipliner::query()
                ->where('id', (int) $request->id)
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            if (!$this->workflow->canStaffEdit((string) $letter->status)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak dapat diubah setelah diajukan ke verifikasi SPV.',
                ], 422);
            }

            $strict = !in_array((string) $letter->status, [SuratTeguranStatus::TODO], true);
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

            $nomorData = $this->resolveNomorSuratData($request, $letter);
            $unique = $this->assertNomorSuratUnique($nomorData['nomor_surat'], (int) $letter->id);
            if ($unique !== true) {
                DB::rollBack();

                return $unique;
            }
            $now = Carbon::now('Asia/Jakarta');

            $letter->fill([
                'karyawan_id' => $karyawanId,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'perihal' => SuratTeguranListField::encodePerihal($request->input('perihal')),
                'tanggal_terbit' => $this->resolveTanggalSuratInput($request, $letter),
                'tanggal_kejadian' => $this->parseDateOnlyInput($request->input('tanggal_kejadian')),
                'uraian_pelanggaran' => SuratTeguranListField::encode($request->input('uraian_pelanggaran')) ?: null,
                'updated_by' => $this->karyawan,
                'updated_at' => $now,
            ]);
            $letter->fill($this->sanksiAttributesFromRequest($request));
            $letter->save();
            app(SuratGantiRugiSpawnService::class)->syncFromSuratTeguran($letter, $this->karyawan);

            $documentService->invalidateStoredPdf($letter);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat teguran berhasil diperbarui.',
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
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            if (!$this->workflow->canStaffSubmit((string) $letter->status)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak dapat diajukan pada status ini.',
                ], 422);
            }

            $validation = $this->validatePayload($this->requestFromLetter($letter, $request), (int) $letter->id);
            if ($validation !== true) {
                DB::rollBack();

                return $validation;
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratTeguranStatus::MENUNGGU_VERIFIKASI;
            $letter->submitted_by = $this->karyawan;
            $letter->submitted_at = $now;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat teguran diajukan ke verifikasi SPV.',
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
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            if ($letter->status !== SuratTeguranStatus::MENUNGGU_VERIFIKASI) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak dalam antre verifikasi SPV.',
                ], 422);
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratTeguranStatus::MENUNGGU_PENGESAHAN;
            $letter->verified_by = $this->karyawan;
            $letter->verified_at = $now;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Data surat teguran berhasil diverifikasi SPV.',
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

    public function void(Request $request, SuratTeguranDocumentService $documentService)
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
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            $status = (string) $letter->status;
            $reason = trim((string) ($request->input('reason') ?? $request->input('notes') ?? ''));

            if (SuratTeguranStatus::isPostPengesahan($status)) {
                $this->workflow->assertCanVoidManager($this->grade, $status);
            } elseif (in_array($status, [
                SuratTeguranStatus::MENUNGGU_VERIFIKASI,
                SuratTeguranStatus::MENUNGGU_PENGESAHAN,
            ], true)) {
                $this->workflow->assertCanVoidSpv($this->grade, $status);
            } else {
                throw new \RuntimeException('Anda tidak berhak void surat teguran pada status ini.');
            }

            if ($reason === '') {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Alasan void wajib diisi.',
                ], 422);
            }

            $now = Carbon::now('Asia/Jakarta');
            $letter->status = SuratTeguranStatus::VOID;
            $letter->is_active = false;
            $letter->void_by = $this->karyawan;
            $letter->void_at = $now;
            $letter->void_reason = $reason;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();
            $documentService->invalidateStoredPdf($letter);
            app(SuratGantiRugiSpawnService::class)->voidFromSuratTeguran((int) $letter->id, $this->karyawan);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat teguran di-void dan diarsipkan (nomor surat tetap terkunci).',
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
        SuratTeguranDocumentService $documentService,
        GenerateQrDocumentSuratTeguran $qrService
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
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            $letter = SuratTeguranDisipliner::query()
                ->where('id', $record->id)
                ->where('is_active', true)
                ->first();

            if ($letter === null || $letter->status !== SuratTeguranStatus::MENUNGGU_PENGESAHAN) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak dapat disahkan (belum diverifikasi SPV).',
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
            $letter->file_qr = $qrFile;
            $letter->status = SuratTeguranStatus::KELENGKAPAN_DOKUMEN;
            $letter->tanggal_terbit = $tanggalTerbit;
            $letter->published_by = $this->karyawan;
            if (Schema::hasColumn('surat_teguran_disipliner', 'published_at')) {
                $letter->published_at = $now;
            }
            $letter->nama_penandatangan = $signer['nama'] ?: null;
            $letter->jabatan_penandatangan = $signer['jabatan'] ?: null;
            $letter->updated_by = $this->karyawan;
            $letter->updated_at = $now;
            $letter->save();
            $letter->refresh();
            app(SuratGantiRugiSpawnService::class)->syncFromSuratTeguran($letter, $this->karyawan);

            $documentService->invalidateStoredPdf($letter);
            $documentService->generateAndStorePdf($letter->fresh(), $record);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat teguran berhasil disahkan. Lanjutkan unduh TTD basah di tab Kelengkapan Dokumen.',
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
        GenerateQrDocumentSuratTeguran $qrService,
        SuratTeguranDocumentService $documentService
    ) {
        try {
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            $letter = SuratTeguranDisipliner::query()
                ->where('id', $record->id)
                ->where('is_active', true)
                ->first();

            if ($letter === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            $linked = trim((string) ($letter->file_qr ?? ''));
            if ($linked !== '' && GenerateQrDocumentSuratTeguran::ensurePublicSvgForFile($linked)) {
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

    public function destroy(Request $request, SuratTeguranDocumentService $documentService)
    {
        DB::beginTransaction();

        try {
            $record = SuratTeguranDisipliner::query()
                ->where('id', $this->resolveId($request))
                ->where('is_active', true)
                ->first();

            if ($record === null) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            if (!$this->workflow->canStaffDelete((string) $record->status)) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak dapat dihapus setelah diverifikasi SPV.',
                ], 422);
            }

            $documentService->invalidateStoredPdf($record);

            if (Schema::hasTable('bak_investigasi_surat_sanksi')) {
                DB::table('bak_investigasi_surat_sanksi')
                    ->where('jenis', BakInvestigasiService::JENIS_ST)
                    ->where('surat_id', (int) $record->id)
                    ->delete();
            }

            if (Schema::hasColumn('bak_investigasi', 'sanksi_surat_teguran_id')) {
                DB::table('bak_investigasi')
                    ->where('sanksi_surat_teguran_id', (int) $record->id)
                    ->update(['sanksi_surat_teguran_id' => null]);
            }

            $record->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Surat teguran dihapus permanen dari sistem.',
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

            $data = $fixingService->regenerate(DisiplinerPdfFixingService::JENIS_ST, (int) $request->id);

            return response()->json([
                'success' => true,
                'message' => 'PDF surat teguran berhasil di-render ulang.',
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
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            if ($letter->status !== SuratTeguranStatus::KELENGKAPAN_DOKUMEN) {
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
            $dir = SuratTeguranTtdBasahStorage::publicDirectoryForKaryawan($karyawanId);
            $stored = SuratTeguranTtdBasahStorage::decodeList($letter->arsip_ttd_basah);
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
            $letter->status = SuratTeguranStatus::ISSUED;
            if (Schema::hasColumn('surat_teguran_disipliner', 'kelengkapan_by')) {
                $letter->kelengkapan_by = $this->karyawan;
            }
            if (Schema::hasColumn('surat_teguran_disipliner', 'kelengkapan_at')) {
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
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            if ($letter->status !== SuratTeguranStatus::KELENGKAPAN_DOKUMEN) {
                return response()->json([
                    'success' => false,
                    'message' => 'File TTD basah tidak dapat dihapus setelah dokumen rilis.',
                ], 422);
            }

            $fileName = SuratTeguranTtdBasahStorage::normalizeStoredName((string) $request->input('file_name'));
            $stored = SuratTeguranTtdBasahStorage::decodeList($letter->arsip_ttd_basah);
            if (!in_array($fileName, $stored, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File arsip tidak ditemukan.',
                ], 404);
            }

            $abs = SuratTeguranTtdBasahStorage::resolveAbsolutePath(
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

    public function printPdf(Request $request, SuratTeguranDocumentService $documentService)
    {
        try {
            $record = $this->findActiveRecord($this->resolveId($request));
            if ($record === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Surat teguran tidak ditemukan.',
                ], 404);
            }

            $letter = SuratTeguranDisipliner::query()->find($record->id);

            if (!empty($letter->file_qr)) {
                GenerateQrDocumentSuratTeguran::ensurePublicSvgForFile($letter->file_qr);
            }

            $variant = strtolower(trim((string) $request->input('variant', 'digital')));
            if ($variant === 'arsip') {
                $fileName = SuratTeguranTtdBasahStorage::normalizeStoredName((string) $request->input('file_name'));
                if ($fileName === '') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Nama file arsip wajib.',
                    ], 422);
                }

                $stored = SuratTeguranTtdBasahStorage::decodeList($letter->arsip_ttd_basah ?? null);
                if (!in_array($fileName, $stored, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'File arsip tidak terdaftar pada surat ini.',
                    ], 404);
                }

                $abs = SuratTeguranTtdBasahStorage::resolveAbsolutePath(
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
                $relative = SuratTeguranTtdBasahStorage::resolveRelativePath(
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
                'message' => 'PDF surat teguran siap.',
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
            $query->orderByDesc('std.tanggal_kejadian')->orderByDesc('std.id');

            return;
        }

        $first = $order[0] ?? null;
        if (!is_array($first)) {
            $query->orderByDesc('std.tanggal_kejadian')->orderByDesc('std.id');

            return;
        }

        $orderColIndex = (int) ($first['column'] ?? -1);
        $orderDir = strtolower((string) ($first['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $columns = $request->input('columns', []);
        $colDef = is_array($columns[$orderColIndex] ?? null) ? $columns[$orderColIndex] : [];
        $name = trim((string) ($colDef['name'] ?? $colDef['data'] ?? ''));

        $map = [
            'nomor_surat' => 'std.nomor_surat',
            'status' => 'std.status',
            'perihal' => 'std.perihal',
            'tanggal_kejadian' => 'std.tanggal_kejadian',
            'nama_karyawan' => 'mk.nama_lengkap',
            'divisi' => 'md.nama_divisi',
            'dibuat_oleh_label' => 'std.created_by',
            'created_at' => 'std.created_at',
            'dasar_penerbitan_label' => 'std.uraian_pelanggaran',
        ];

        if ($name !== '' && isset($map[$name])) {
            $query->orderBy($map[$name], $orderDir);

            return;
        }

        $query->orderByDesc('std.tanggal_kejadian')->orderByDesc('std.id');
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
                $items = is_array($row['uraian_pelanggaran'] ?? null)
                    ? $row['uraian_pelanggaran']
                    : SuratTeguranListField::decode($row['uraian_pelanggaran'] ?? $row['dasar_penerbitan_label'] ?? '');
                $haystack = implode(' ', array_map('strval', $items));
                break;
            case 'perihal':
                $haystack = (string) ($row['perihal'] ?? $row['perihal_label'] ?? '');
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
                        $query->where('std.tanggal_kejadian', 'like', $ym[1] . '-' . $ym[2] . '-%');
                    } elseif (preg_match('/^(\d{4}-\d{2}-\d{2})/', $search, $ymd)) {
                        $query->whereDate('std.tanggal_kejadian', substr($ymd[1], 0, 10));
                    } else {
                        $query->where('std.tanggal_kejadian', 'like', '%' . $search . '%');
                    }
                    break;
                case 'nomor_surat':
                    $query->where('std.nomor_surat', 'like', '%' . $search . '%');
                    break;
                case 'perihal':
                    $query->where('std.perihal', 'like', '%' . $search . '%');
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
                    $query->where('std.created_by', 'like', '%' . $search . '%');
                    break;
                case 'dasar_penerbitan_label':
                    $query->where('std.uraian_pelanggaran', 'like', '%' . $search . '%');
                    break;
                case 'created_at':
                    $query->where('std.created_at', 'like', '%' . $search . '%');
                    break;
            }
        }
    }

    private function baseQuery(bool $rekapAll = false)
    {
        $query = SuratTeguranDisipliner::query()
            ->from('surat_teguran_disipliner as std')
            ->leftJoin('master_karyawan as mk', 'std.karyawan_id', '=', 'mk.id')
            ->leftJoin('master_divisi as md', 'mk.id_department', '=', 'md.id');

        if ($rekapAll) {
            $query->whereIn('std.status', SuratTeguranStatus::rekapAllStatuses());
        } else {
            $query->where('std.is_active', true);
        }

        $query->select(
                'std.id',
                'std.karyawan_id',
                'std.nomor_surat',
                'std.perihal',
                'std.tanggal_kejadian',
                'std.uraian_pelanggaran',
                'std.dengan_sanksi',
                'std.jenis_sanksi',
                'std.sanksi_lainnya_text',
                'std.harga_dasar_barang',
                'std.persentase_ganti_rugi',
                'std.nominal_ganti_rugi',
                'std.surat_ganti_rugi_id',
                'std.status',
                'std.nama_berkas',
                'std.nama_berkas_manual',
                'std.file_path',
                'std.file_path_manual',
                'std.file_size',
                'std.tanggal_terbit',
                'std.file_qr',
                'std.nama_penandatangan',
                'std.jabatan_penandatangan',
                'std.created_by',
                'std.updated_by',
                'std.published_by',
                'std.source',
                'std.bak_investigasi_id',
                'std.submitted_by',
                'std.submitted_at',
                'std.verified_by',
                'std.verified_at',
                'std.void_by',
                'std.void_at',
                'std.void_reason',
                'std.arsip_ttd_basah',
                'std.created_at',
                'std.updated_at',
                'mk.nik_karyawan',
                'mk.nama_lengkap',
                'mk.department',
                'mk.jabatan',
                'md.nama_divisi'
            );

        if (Schema::hasColumn('surat_teguran_disipliner', 'published_at')) {
            $query->addSelect('std.published_at');
        }
        if (Schema::hasColumn('surat_teguran_disipliner', 'kelengkapan_by')) {
            $query->addSelect('std.kelengkapan_by');
        }
        if (Schema::hasColumn('surat_teguran_disipliner', 'kelengkapan_at')) {
            $query->addSelect('std.kelengkapan_at');
        }

        return $query;
    }

    private function findActiveRecord($id)
    {
        if ((int) $id <= 0) {
            return null;
        }

        return $this->baseQuery()->where('std.id', (int) $id)->first();
    }

    private function decorate($item)
    {
        if ($item === null) {
            return null;
        }

        $item->nama_karyawan = $item->nama_lengkap ?: '-';
        $item->divisi = $item->nama_divisi ?: ($item->department ?: '-');
        $item->status_label = SuratTeguranStatus::label($item->status);
        $stub = new SuratTeguranDisipliner();
        $stub->status = $item->status;
        $caps = $this->workflow->capabilityFlags($stub, $this->grade);
        foreach ($caps as $key => $value) {
            $item->{$key} = $value;
        }
        $arsipNames = SuratTeguranTtdBasahStorage::decodeList($item->arsip_ttd_basah ?? null);
        $item->arsip_ttd_basah_items = SuratTeguranTtdBasahStorage::expandForApi(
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
        $rawPerihal = $item->getRawOriginal('perihal') ?? $item->perihal;
        $rawDasar = $item->getRawOriginal('uraian_pelanggaran') ?? $item->uraian_pelanggaran;

        $perihalText = SuratTeguranListField::displayPerihal($rawPerihal);
        $dasarItems = SuratTeguranListField::decode($rawDasar);

        $item->perihal = $perihalText;
        $item->uraian_pelanggaran = $dasarItems;
        $item->perihal_label = $perihalText !== '' ? $perihalText : '-';
        $item->dasar_penerbitan_label = $dasarItems !== [] ? implode(' · ', $dasarItems) : '-';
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
        if (!$issuedAt && SuratTeguranStatus::isPostPengesahan((string) ($item->status ?? '')) && !empty($item->published_by)) {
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

        return $payload;
    }

    private function validatePayload(Request $request, ?int $excludeLetterId = null, bool $strict = true)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
            'tanggal_terbit' => 'nullable|date',
            'tanggal_kejadian' => 'nullable|date',
            'perihal' => 'nullable|string|max:255',
            'uraian_pelanggaran' => 'nullable',
            'nomor_surat' => 'nullable|string|max:100',
            'document_number' => 'nullable|string|max:100',
        ]);

        if ($strict) {
            if (SuratTeguranListField::encodePerihal($request->input('perihal')) === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Perihal wajib diisi.',
                ], 422);
            }

            if (SuratTeguranListField::decode($request->input('uraian_pelanggaran')) === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Dasar penerbitan surat teguran wajib diisi.',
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
        if (!Schema::hasColumn('surat_teguran_disipliner', 'dengan_sanksi')) {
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

    private function resolveTanggalSuratInput(Request $request, ?SuratTeguranDisipliner $letter = null): string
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

    private function resolveNomorSuratData(Request $request, ?SuratTeguranDisipliner $existing = null): array
    {
        $lock = DB::transactionLevel() > 0;

        if ($this->workflow->usesAutoNomorSurat()) {
            if ($existing === null) {
                return $this->workflow->generateNextNomorSurat($lock);
            }

            $existingNomor = trim((string) ($existing->nomor_surat ?? ''));
            $prefix = $this->workflow->buildNomorPrefix();
            if ($existingNomor !== '' && strpos($existingNomor, $prefix) === 0) {
                return $this->workflow->metaFromExistingNomor($existingNomor);
            }

            return $this->workflow->generateNextNomorSurat($lock);
        }

        $nomorSurat = trim((string) ($request->nomor_surat ?? $request->document_number ?? ''));
        $year = (int) Carbon::now('Asia/Jakarta')->format('Y');
        $urutan = 0;
        if (preg_match('/ISL-10-STGR-\d{2}(\d{4})$/', $nomorSurat, $matches)) {
            $urutan = (int) $matches[1];
        } elseif (preg_match('/ISL\.10\.STGR\.\d{2}(\d{4})$/', $nomorSurat, $matches)) {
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

    private function findLetterModel(int $id): ?SuratTeguranDisipliner
    {
        if ($id <= 0) {
            return null;
        }

        return SuratTeguranDisipliner::query()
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

        $query = SuratTeguranDisipliner::query()->where('nomor_surat', $nomor);
        if ($excludeLetterId !== null) {
            $query->where('id', '!=', $excludeLetterId);
        }

        return $query->exists();
    }

    private function requestFromLetter(SuratTeguranDisipliner $letter, Request $incoming): Request
    {
        $merged = new Request(array_merge($incoming->all(), [
            'karyawan_id' => $incoming->input('karyawan_id', $letter->karyawan_id),
            'perihal' => $incoming->input('perihal', $letter->perihal),
            'tanggal_terbit' => $incoming->input('tanggal_terbit', $letter->tanggal_terbit),
            'tanggal_kejadian' => $incoming->input('tanggal_kejadian', $letter->tanggal_kejadian),
            'uraian_pelanggaran' => $incoming->input('uraian_pelanggaran', $letter->uraian_pelanggaran),
            'nomor_surat' => $incoming->input('nomor_surat', $letter->nomor_surat),
        ]));

        return $merged;
    }
}
