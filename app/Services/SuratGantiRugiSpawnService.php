<?php

namespace App\Services;

use App\Models\SuratPernyataanGantiRugiDisipliner;
use App\Models\SuratTeguranDisipliner;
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

        $isGantiRugi = (bool) $letter->dengan_sanksi
            && strtolower(trim((string) $letter->jenis_sanksi)) === 'ganti_rugi';

        $existing = $this->findBySuratTeguran((int) $letter->id);

        if (!$isGantiRugi) {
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

        if ($existing === null) {
            $issueDate = $letter->tanggal_terbit
                ? Carbon::parse($letter->tanggal_terbit, 'Asia/Jakarta')
                : $now;
            $lockRows = DB::transactionLevel() > 0;
            $nomorData = $this->generateNextNomor($issueDate, $lockRows);
            $existing = new SuratPernyataanGantiRugiDisipliner();
            $existing->fill([
                'karyawan_id' => $letter->karyawan_id,
                'tanggal_terbit' => $letter->tanggal_terbit
                    ? Carbon::parse($letter->tanggal_terbit)->format('Y-m-d')
                    : $now->format('Y-m-d'),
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

    public function voidFromSuratTeguran(int $suratTeguranId, string $actor): void
    {
        $row = $this->findBySuratTeguran($suratTeguranId);
        if ($row === null || (int) ($row->denda_karyawan_id ?? 0) > 0) {
            return;
        }

        $row->status = SuratGantiRugiStatus::VOID;
        $row->is_active = false;
        $row->updated_by = $actor;
        $row->updated_at = Carbon::now('Asia/Jakarta');
        $row->save();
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