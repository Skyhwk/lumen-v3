<?php

namespace App\Services;

use App\Models\SuratPernyataanGantiRugiDisipliner;
use App\Models\SuratPeringatanDisipliner;
use App\Models\SuratTeguranDisipliner;
use App\Support\DisiplinerCalendarDate;
use App\Support\DisiplinerSanksiJenis;
use App\Support\SuratGantiRugiReference;
use App\Support\SuratGantiRugiStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SuratGantiRugiSpawnService
{
    public function syncFromSuratTeguran(SuratTeguranDisipliner $letter, string $actor): ?SuratPernyataanGantiRugiDisipliner
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return null;
        }

        if ($letter->exists) {
            $letter->refresh();
        }

        $isGantiRugi = (bool) $letter->dengan_sanksi
            && DisiplinerSanksiJenis::hasGantiRugi($letter->jenis_sanksi);

        $existing = $this->findBySuratTeguran((int) $letter->id)
            ?? $this->findByInvestigasi((int) ($letter->bak_investigasi_id ?? 0));

        if (!$isGantiRugi) {
            if ($existing && (string) ($existing->source ?? '') === 'investigasi') {
                if (Schema::hasColumn('surat_teguran_disipliner', 'surat_ganti_rugi_id')) {
                    $letter->surat_ganti_rugi_id = null;
                    $letter->save();
                }

                return $existing;
            }
            if ($existing && (int) ($existing->denda_karyawan_id ?? 0) === 0) {
                $existing->status = SuratGantiRugiStatus::VOID;
                $existing->is_active = false;
                $existing->updated_by = $actor;
                $existing->updated_at = Carbon::now('Asia/Jakarta');
                $existing->save();
                $letter->surat_ganti_rugi_id = null;
                $letter->save();
            }

            return null;
        }

        $now = Carbon::now('Asia/Jakarta');
        $caseCode = SuratGantiRugiReference::caseCodeFromInvestigasiId((int) ($letter->bak_investigasi_id ?? 0));

        if ($isGantiRugi && $existing !== null && $this->isInvestigasiManagedGr($existing)) {
            $this->attachLetterToInvestigasiGr($letter, $existing);

            return $existing;
        }

        if ($existing === null) {
            $issueYmd = $this->letterIssueDateYmd($letter);
            $issueDate = DisiplinerCalendarDate::startOfDayJakarta($issueYmd) ?? $now;
            $lockRows = DB::transactionLevel() > 0;
            $nomorData = $this->generateNextNomor($issueDate, $lockRows);
            $existing = new SuratPernyataanGantiRugiDisipliner();
            $existing->fill([
                'karyawan_id' => $letter->karyawan_id,
                'tanggal_terbit' => $issueYmd,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'surat_teguran_id' => $letter->id,
                'bak_investigasi_id' => $letter->bak_investigasi_id,
                'nomor_bak' => null,
                'case_code' => $caseCode,
                'status' => SuratGantiRugiStatus::TODO,
                'source' => 'st',
                'created_by' => $actor,
                'is_active' => true,
                'created_at' => $now,
            ]);
        }

        if ((int) ($existing->denda_karyawan_id ?? 0) === 0
            && $existing->status !== SuratGantiRugiStatus::DENDA_TERBIT
        ) {
            $existing->harga_dasar_barang = $letter->harga_dasar_barang;
            $existing->persentase_ganti_rugi = $letter->persentase_ganti_rugi;
            $existing->nominal_ganti_rugi = $letter->nominal_ganti_rugi;
            $existing->karyawan_id = $letter->karyawan_id;
            $existing->bak_investigasi_id = $letter->bak_investigasi_id;
            $existing->nomor_bak = null;
            $existing->case_code = $caseCode;
            $existing->is_active = true;
            if ($existing->status === SuratGantiRugiStatus::VOID) {
                $existing->status = SuratGantiRugiStatus::TODO;
            }
            $this->applyLinkedIssueDate($existing, $this->letterIssueDateYmd($letter), DB::transactionLevel() > 0);
            $existing->updated_by = $actor;
            $existing->updated_at = $now;
            $existing->nama_berkas = null;
            $existing->file_path = null;
            $existing->file_size = null;
            $existing->save();

            $letter->surat_ganti_rugi_id = $existing->id;
            $letter->save();
        }

        return $existing;
    }

    public function reconcileLinkedIssueDate(SuratPernyataanGantiRugiDisipliner $gr, string $issueYmd): bool
    {
        if ((int) ($gr->denda_karyawan_id ?? 0) > 0) {
            return false;
        }
        if ($gr->status === SuratGantiRugiStatus::DENDA_TERBIT) {
            return false;
        }

        $before = DisiplinerCalendarDate::ymdFromModel($gr, 'tanggal_terbit');
        $this->applyLinkedIssueDate($gr, $issueYmd, false);
        $after = DisiplinerCalendarDate::ymdFromValue($gr->tanggal_terbit);

        if ($before === $after) {
            return false;
        }

        $gr->nama_berkas = null;
        $gr->file_path = null;
        $gr->file_size = null;
        $gr->save();

        return true;
    }

    public function voidFromSuratTeguran(int $suratTeguranId, string $actor): void
    {
        $row = $this->findBySuratTeguran($suratTeguranId);
        if ($row === null || (int) ($row->denda_karyawan_id ?? 0) > 0) {
            return;
        }
        if ((string) ($row->source ?? '') === 'investigasi') {
            return;
        }

        $row->status = SuratGantiRugiStatus::VOID;
        $row->is_active = false;
        $row->updated_by = $actor;
        $row->updated_at = Carbon::now('Asia/Jakarta');
        $row->save();
    }

    public function syncFromSuratPeringatan(SuratPeringatanDisipliner $letter, string $actor): ?SuratPernyataanGantiRugiDisipliner
    {
        if (!Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return null;
        }
        if (!Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')) {
            return null;
        }

        if ($letter->exists) {
            $letter->refresh();
        }

        $isGantiRugi = (bool) $letter->dengan_sanksi
            && DisiplinerSanksiJenis::hasGantiRugi($letter->jenis_sanksi);

        $existing = $this->findBySuratPeringatan((int) $letter->id)
            ?? $this->findByInvestigasi((int) ($letter->bak_investigasi_id ?? 0));

        if (!$isGantiRugi) {
            if ($existing && (string) ($existing->source ?? '') === 'investigasi') {
                if (Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')) {
                    $letter->surat_ganti_rugi_id = null;
                    $letter->save();
                }

                return $existing;
            }
            if ($existing && (int) ($existing->denda_karyawan_id ?? 0) === 0) {
                $existing->status = SuratGantiRugiStatus::VOID;
                $existing->is_active = false;
                $existing->updated_by = $actor;
                $existing->updated_at = Carbon::now('Asia/Jakarta');
                $existing->save();
                if (Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')) {
                    $letter->surat_ganti_rugi_id = null;
                    $letter->save();
                }
            }

            return null;
        }

        $now = Carbon::now('Asia/Jakarta');
        $caseCode = SuratGantiRugiReference::caseCodeFromInvestigasiId((int) ($letter->bak_investigasi_id ?? 0));

        if ($isGantiRugi && $existing !== null && $this->isInvestigasiManagedGr($existing)) {
            $this->attachLetterToInvestigasiGr($letter, $existing);

            return $existing;
        }

        if ($existing === null) {
            $issueYmd = $this->letterIssueDateYmd($letter);
            $issueDate = DisiplinerCalendarDate::startOfDayJakarta($issueYmd) ?? $now;
            $lockRows = DB::transactionLevel() > 0;
            $nomorData = $this->generateNextNomor($issueDate, $lockRows);
            $existing = new SuratPernyataanGantiRugiDisipliner();
            $existing->fill([
                'karyawan_id' => $letter->karyawan_id,
                'tanggal_terbit' => $issueYmd,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'surat_peringatan_id' => $letter->id,
                'bak_investigasi_id' => $letter->bak_investigasi_id,
                'nomor_bak' => null,
                'case_code' => $caseCode,
                'status' => SuratGantiRugiStatus::TODO,
                'source' => 'sp',
                'created_by' => $actor,
                'is_active' => true,
                'created_at' => $now,
            ]);
        }

        if ((int) ($existing->denda_karyawan_id ?? 0) === 0
            && $existing->status !== SuratGantiRugiStatus::DENDA_TERBIT
        ) {
            $existing->harga_dasar_barang = $letter->harga_dasar_barang;
            $existing->persentase_ganti_rugi = $letter->persentase_ganti_rugi;
            $existing->nominal_ganti_rugi = $letter->nominal_ganti_rugi;
            $existing->karyawan_id = $letter->karyawan_id;
            $existing->bak_investigasi_id = $letter->bak_investigasi_id;
            $existing->nomor_bak = null;
            $existing->case_code = $caseCode;
            $existing->is_active = true;
            if ($existing->status === SuratGantiRugiStatus::VOID) {
                $existing->status = SuratGantiRugiStatus::TODO;
            }
            $this->applyLinkedIssueDate($existing, $this->letterIssueDateYmd($letter), DB::transactionLevel() > 0);
            $existing->updated_by = $actor;
            $existing->updated_at = $now;
            $existing->nama_berkas = null;
            $existing->file_path = null;
            $existing->file_size = null;
            $existing->save();

            if (Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')) {
                $letter->surat_ganti_rugi_id = $existing->id;
                $letter->save();
            }
        }

        return $existing;
    }

    public function voidFromSuratPeringatan(int $suratPeringatanId, string $actor): void
    {
        $row = $this->findBySuratPeringatan($suratPeringatanId);
        if ($row === null || (int) ($row->denda_karyawan_id ?? 0) > 0) {
            return;
        }
        if ((string) ($row->source ?? '') === 'investigasi') {
            return;
        }

        $row->status = SuratGantiRugiStatus::VOID;
        $row->is_active = false;
        $row->updated_by = $actor;
        $row->updated_at = Carbon::now('Asia/Jakarta');
        $row->save();
    }

    /**
     * Satu dokumen GR per investigasi — menampilkan nomor ST/SP + case code.
     *
     * @param  list<int>  $stIds
     * @param  list<int>  $spIds
     * @param  list<int>  $grKaryawanIds
     */
    public function syncFromInvestigasi(
        int $investigasiId,
        array $stIds,
        array $spIds,
        string $actor,
        array $grKaryawanIds = [],
        ?float $hargaDasar = null,
        ?float $persentase = null
    ): ?SuratPernyataanGantiRugiDisipliner {
        if ($investigasiId <= 0 || !Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
            return null;
        }

        $inv = DB::table('bak_investigasi')->where('id', $investigasiId)->first();
        if ($inv === null) {
            return null;
        }

        $now = Carbon::now('Asia/Jakarta');
        $issueYmd = $now->format('Y-m-d');
        $caseCode = SuratGantiRugiReference::caseCodeFromInvestigasiId($investigasiId);
        $karyawanId = $this->resolveInvestigasiGrKaryawanId($investigasiId, $stIds, $spIds, $grKaryawanIds);
        $existing = $this->findByInvestigasi($investigasiId, true);

        if ($existing === null && $karyawanId <= 0) {
            return null;
        }

        if ($existing === null) {
            $issueDate = DisiplinerCalendarDate::startOfDayJakarta($issueYmd) ?? $now;
            $lockRows = DB::transactionLevel() > 0;
            $nomorData = $this->generateNextNomor($issueDate, $lockRows);
            $existing = new SuratPernyataanGantiRugiDisipliner();
            $fill = [
                'karyawan_id' => $karyawanId,
                'tanggal_terbit' => $issueYmd,
                'nomor_surat' => $nomorData['nomor_surat'],
                'tahun_nomor' => $nomorData['tahun_nomor'],
                'urutan_nomor' => $nomorData['urutan_nomor'],
                'surat_teguran_id' => $stIds[0] ?? null,
                'bak_investigasi_id' => $investigasiId,
                'nomor_bak' => null,
                'case_code' => $caseCode,
                'harga_dasar_barang' => $hargaDasar,
                'persentase_ganti_rugi' => $persentase,
                'nominal_ganti_rugi' => ($hargaDasar && $persentase)
                    ? round($hargaDasar * $persentase / 100)
                    : null,
                'status' => SuratGantiRugiStatus::TODO,
                'source' => 'investigasi',
                'created_by' => $actor,
                'is_active' => true,
                'created_at' => $now,
            ];
            if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')) {
                $fill['surat_peringatan_id'] = $spIds[0] ?? null;
            }
            $existing->fill($fill);
        }

        if ((int) ($existing->denda_karyawan_id ?? 0) === 0
            && $existing->status !== SuratGantiRugiStatus::DENDA_TERBIT
        ) {
            if ($karyawanId > 0) {
                $existing->karyawan_id = $karyawanId;
            }
            $existing->bak_investigasi_id = $investigasiId;
            $existing->nomor_bak = null;
            $existing->case_code = $caseCode;
            $existing->source = 'investigasi';
            $existing->is_active = true;
            if ($existing->status === SuratGantiRugiStatus::VOID) {
                $existing->status = SuratGantiRugiStatus::TODO;
            }
            $existing->surat_teguran_id = $stIds !== [] ? ($stIds[0] ?? null) : null;
            if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')) {
                $existing->surat_peringatan_id = $spIds !== [] ? ($spIds[0] ?? null) : null;
            }
            if ($hargaDasar !== null && $persentase !== null) {
                $existing->harga_dasar_barang = $hargaDasar;
                $existing->persentase_ganti_rugi = $persentase;
                $existing->nominal_ganti_rugi = $hargaDasar > 0 && $persentase > 0
                    ? round($hargaDasar * $persentase / 100)
                    : null;
            }
            $existing->updated_by = $actor;
            $existing->updated_at = $now;
            $existing->save();
        }

        $this->linkLettersToGantiRugi($investigasiId, $stIds, $spIds, (int) $existing->id);

        return $existing;
    }

    public function voidFromInvestigasiIfTodo(int $investigasiId, string $actor): void
    {
        $row = $this->findByInvestigasi($investigasiId, true);
        if ($row === null || (int) ($row->denda_karyawan_id ?? 0) > 0) {
            return;
        }
        if ($row->status === SuratGantiRugiStatus::DENDA_TERBIT
            || $row->status === SuratGantiRugiStatus::MENUNGGU_KESANGGUPAN
            || $row->status === SuratGantiRugiStatus::KESANGGUPAN_DIISI
        ) {
            return;
        }
        if ((string) ($row->status ?? '') !== SuratGantiRugiStatus::TODO
            && (string) ($row->status ?? '') !== SuratGantiRugiStatus::VOID
        ) {
            return;
        }

        $row->status = SuratGantiRugiStatus::VOID;
        $row->is_active = false;
        $row->updated_by = $actor;
        $row->updated_at = Carbon::now('Asia/Jakarta');
        $row->save();

        if (Schema::hasColumn('surat_teguran_disipliner', 'surat_ganti_rugi_id')) {
            DB::table('surat_teguran_disipliner')
                ->where('surat_ganti_rugi_id', $row->id)
                ->update(['surat_ganti_rugi_id' => null]);
        }
        if (Schema::hasTable('surat_peringatan_disipliner')
            && Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')
        ) {
            DB::table('surat_peringatan_disipliner')
                ->where('surat_ganti_rugi_id', $row->id)
                ->update(['surat_ganti_rugi_id' => null]);
        }
    }

    /**
     * @param  list<int>  $stIds
     * @param  list<int>  $spIds
     * @param  list<int>  $grKaryawanIds
     */
    private function resolveInvestigasiGrKaryawanId(
        int $investigasiId,
        array $stIds,
        array $spIds,
        array $grKaryawanIds = []
    ): int {
        foreach ($grKaryawanIds as $id) {
            if ((int) $id > 0) {
                return (int) $id;
            }
        }

        if ($stIds !== [] && Schema::hasTable('surat_teguran_disipliner')) {
            $id = (int) DB::table('surat_teguran_disipliner')->whereIn('id', $stIds)->orderBy('id')->value('karyawan_id');
            if ($id > 0) {
                return $id;
            }
        }
        if ($spIds !== [] && Schema::hasTable('surat_peringatan_disipliner')) {
            $id = (int) DB::table('surat_peringatan_disipliner')->whereIn('id', $spIds)->orderBy('id')->value('karyawan_id');
            if ($id > 0) {
                return $id;
            }
        }

        $pihak = BakInvestigasiService::pihakKaryawanIds($investigasiId);

        return $pihak[0] ?? 0;
    }

    /**
     * @param  list<int>  $stIds
     * @param  list<int>  $spIds
     */
    private function linkLettersToGantiRugi(int $investigasiId, array $stIds, array $spIds, int $grId): void
    {
        if ($grId <= 0) {
            return;
        }
        if (Schema::hasColumn('surat_teguran_disipliner', 'surat_ganti_rugi_id')
            && Schema::hasColumn('surat_teguran_disipliner', 'bak_investigasi_id')
        ) {
            $clearSt = DB::table('surat_teguran_disipliner')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('surat_ganti_rugi_id', $grId);
            if ($stIds !== []) {
                $clearSt->whereNotIn('id', $stIds);
            }
            $clearSt->update(['surat_ganti_rugi_id' => null]);
            if ($stIds !== []) {
                DB::table('surat_teguran_disipliner')->whereIn('id', $stIds)->update([
                    'surat_ganti_rugi_id' => $grId,
                ]);
            }
        }
        if (Schema::hasTable('surat_peringatan_disipliner')
            && Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')
            && Schema::hasColumn('surat_peringatan_disipliner', 'bak_investigasi_id')
        ) {
            $clearSp = DB::table('surat_peringatan_disipliner')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('surat_ganti_rugi_id', $grId);
            if ($spIds !== []) {
                $clearSp->whereNotIn('id', $spIds);
            }
            $clearSp->update(['surat_ganti_rugi_id' => null]);
            if ($spIds !== []) {
                DB::table('surat_peringatan_disipliner')->whereIn('id', $spIds)->update([
                    'surat_ganti_rugi_id' => $grId,
                ]);
            }
        }
    }

    private function findByInvestigasi(int $investigasiId, bool $includeInactive = false): ?SuratPernyataanGantiRugiDisipliner
    {
        if ($investigasiId <= 0) {
            return null;
        }

        $query = SuratPernyataanGantiRugiDisipliner::query()
            ->where('bak_investigasi_id', $investigasiId)
            ->orderByDesc('id');
        if (!$includeInactive) {
            $query->where('is_active', true)
                ->where('status', '!=', SuratGantiRugiStatus::VOID);
        }

        return $query->first();
    }

    private function findBySuratPeringatan(int $spId): ?SuratPernyataanGantiRugiDisipliner
    {
        if ($spId <= 0 || !Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')) {
            return null;
        }

        return SuratPernyataanGantiRugiDisipliner::query()
            ->where('surat_peringatan_id', $spId)
            ->orderByDesc('id')
            ->first();
    }

    private function findBySuratTeguran(int $stId): ?SuratPernyataanGantiRugiDisipliner
    {
        if ($stId <= 0) {
            return null;
        }

        return SuratPernyataanGantiRugiDisipliner::query()
            ->where('surat_teguran_id', $stId)
            ->orderByDesc('id')
            ->first();
    }

    private function isInvestigasiManagedGr(SuratPernyataanGantiRugiDisipliner $gr): bool
    {
        return (string) ($gr->source ?? '') === 'investigasi'
            && (int) ($gr->bak_investigasi_id ?? 0) > 0;
    }

    /**
     * GR dari G.1 tidak ditimpa nominal/karyawan oleh sync ST/SP — hanya tautkan surat.
     *
     * @param  SuratTeguranDisipliner|SuratPeringatanDisipliner  $letter
     */
    private function attachLetterToInvestigasiGr(object $letter, SuratPernyataanGantiRugiDisipliner $gr): void
    {
        if ($letter instanceof SuratTeguranDisipliner
            && Schema::hasColumn('surat_teguran_disipliner', 'surat_ganti_rugi_id')
        ) {
            $letter->surat_ganti_rugi_id = (int) $gr->id;
            $letter->save();

            return;
        }

        if ($letter instanceof SuratPeringatanDisipliner
            && Schema::hasColumn('surat_peringatan_disipliner', 'surat_ganti_rugi_id')
        ) {
            $letter->surat_ganti_rugi_id = (int) $gr->id;
            $letter->save();
        }
    }

    /**
     * @param  SuratTeguranDisipliner|SuratPeringatanDisipliner  $letter
     */
    private function letterIssueDateYmd(object $letter): string
    {
        $ymd = null;
        if ($letter instanceof SuratTeguranDisipliner || $letter instanceof SuratPeringatanDisipliner) {
            $ymd = DisiplinerCalendarDate::ymdFromModel($letter, 'tanggal_terbit');
        } else {
            $ymd = DisiplinerCalendarDate::ymdFromValue($letter->tanggal_terbit ?? null);
        }

        return $ymd ?? Carbon::now('Asia/Jakarta')->format('Y-m-d');
    }

    private function applyLinkedIssueDate(
        SuratPernyataanGantiRugiDisipliner $gr,
        string $issueYmd,
        bool $lockForUpdate
    ): void {
        if ((int) ($gr->denda_karyawan_id ?? 0) > 0) {
            return;
        }
        if ($gr->status === SuratGantiRugiStatus::DENDA_TERBIT) {
            return;
        }

        $issueDate = DisiplinerCalendarDate::startOfDayJakarta($issueYmd)
            ?? Carbon::createFromFormat('Y-m-d', $issueYmd, 'Asia/Jakarta')->startOfDay();
        $existingYmd = DisiplinerCalendarDate::ymdFromModel($gr, 'tanggal_terbit') ?? '';
        $prefix = $this->buildNomorPrefix($issueDate);
        $existingNomor = trim((string) ($gr->nomor_surat ?? ''));

        if ($existingYmd === $issueYmd
            && $existingNomor !== ''
            && strpos($existingNomor, $prefix) === 0
        ) {
            return;
        }

        if ($existingNomor !== '' && strpos($existingNomor, $prefix) === 0) {
            $nomorData = $this->metaFromExistingNomor($existingNomor, $issueDate);
        } else {
            $nomorData = $this->generateNextNomor($issueDate, $lockForUpdate);
        }

        $gr->tanggal_terbit = $issueYmd;
        $gr->nomor_surat = $nomorData['nomor_surat'];
        $gr->tahun_nomor = $nomorData['tahun_nomor'];
        $gr->urutan_nomor = $nomorData['urutan_nomor'];
    }

    public function buildNomorPrefix(?Carbon $issueDate = null): string
    {
        $date = $issueDate ? $issueDate->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $year = $date->format('Y');
        $roman = self::romanMonth((int) $date->format('n'));

        return "ISL/HRD/SP.PGR/{$year}-{$roman}/";
    }

    /**
     * Nomor berikutnya dalam satu rangkaian periode (tahun + bulan Romawi).
     * Semua sumber (manual / ST) memakai rangkaian yang sama — tidak boleh loncat atau dobel.
     *
     * @param  bool  $lockForUpdate  Wajib true saat dipanggil di dalam DB::transaction.
     */
    public function generateNextNomor(?Carbon $issueDate = null, bool $lockForUpdate = false): array
    {
        $date = $issueDate ? $issueDate->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $year = (int) $date->format('Y');
        $prefix = $this->buildNomorPrefix($date);

        $query = SuratPernyataanGantiRugiDisipliner::query()
            ->where('nomor_surat', 'like', $prefix . '%');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $maxSeq = 0;
        foreach ($query->select(['nomor_surat', 'urutan_nomor'])->get() as $row) {
            $fromUrutan = (int) ($row->urutan_nomor ?? 0);
            if ($fromUrutan > 0) {
                $maxSeq = max($maxSeq, $fromUrutan);
            }
            $nomor = trim((string) ($row->nomor_surat ?? ''));
            if ($nomor !== '' && preg_match('/(\d+)$/', $nomor, $m)) {
                $maxSeq = max($maxSeq, (int) $m[1]);
            }
        }

        $seq = $maxSeq + 1;

        return [
            'nomor_surat' => $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT),
            'tahun_nomor' => $year,
            'urutan_nomor' => $seq,
            'prefix' => $prefix,
        ];
    }

  /**
     * @return array{nomor_surat: string, tahun_nomor: int, urutan_nomor: int, prefix: string}
     */
    public function metaFromExistingNomor(string $nomorSurat, ?Carbon $issueDate = null): array
    {
        $nomor = trim($nomorSurat);
        $date = $issueDate ? $issueDate->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $seq = 0;
        if (preg_match('/(\d+)$/', $nomor, $m)) {
            $seq = (int) $m[1];
        }

        return [
            'nomor_surat' => $nomor,
            'tahun_nomor' => (int) $date->format('Y'),
            'urutan_nomor' => max(0, $seq),
            'prefix' => $this->buildNomorPrefix($date),
        ];
    }

    public static function romanMonth(int $month): string
    {
        $map = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
        $idx = max(1, min(12, $month)) - 1;

        return $map[$idx];
    }
}