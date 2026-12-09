<?php

namespace App\Services;

use App\Jobs\GenerateDocumentSamplingJob;
use App\Jobs\RenderSamplingPlan;
use App\Models\Jadwal;
use App\Models\JobTask;
use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;
use App\Models\SamplingPlan;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lock + dedupe + persist jadwal (add / revisi / update / parsial).
 * Side effects (PDF/notif) dijalankan setelah persist sukses; idempotent via JobTask.meta.
 */
class PersistJadwalOrchestrator
{
    public const ACTION_ADD = 'add';
    public const ACTION_ADD_REVISI = 'add_revisi';
    public const ACTION_UPDATE = 'update';
    public const ACTION_INSERT_PARSIAL = 'insert_parsial';

    public const RESULT_DONE = 'done';
    public const RESULT_SKIPPED = 'skipped';
    public const RESULT_FAILED = 'failed';

    public static function ensureJobTaskColumns(): void
    {
        if (!Schema::hasTable('job_task')) {
            return;
        }
        if (!Schema::hasColumn('job_task', 'message')) {
            Schema::table('job_task', function ($table) {
                $table->text('message')->nullable()->after('status');
            });
        }
        if (!Schema::hasColumn('job_task', 'meta')) {
            Schema::table('job_task', function ($table) {
                $table->text('meta')->nullable()->after('message');
            });
        }
    }

    public function lockKey(string $action, object $data): string
    {
        if (in_array($action, [self::ACTION_ADD, self::ACTION_ADD_REVISI], true)) {
            $id = (int) ($data->id_sampling ?? 0);
            return 'jadwal:sp:' . $id;
        }

        // Update & insert parsial: kunci ke baris sumber (jadwal_id/induk),
        // BUKAN tanggal baru — agar 2 user yang ubah tanggal berbeda tetap saling menunggu.
        if ($action === self::ACTION_UPDATE) {
            $jid = (int) ($data->jadwal_id ?? $data->id ?? 0);
            if ($jid > 0) {
                return 'jadwal:row:' . $jid;
            }
        }

        if ($action === self::ACTION_INSERT_PARSIAL) {
            $jid = (int) ($data->id ?? $data->jadwal_id ?? 0);
            if ($jid > 0) {
                return 'jadwal:row:' . $jid;
            }
        }

        $noQt = (string) ($data->no_quotation ?? '');
        $tanggal = (string) ($data->tanggal_lama ?? $data->tanggal ?? '');
        $batch = $data->batch_id ?? $data->id ?? '';
        if (is_array($batch)) {
            $batch = implode(',', $batch);
        }

        return 'jadwal:qt:' . substr(md5($noQt . '|' . $tanggal . '|' . $batch . '|' . $action), 0, 40);
    }

    /**
     * @return array{status:string,message:string,side_effects?:array}
     */
    public function run(string $action, object $data): array
    {
        $lockKey = $this->lockKey($action, $data);
        $this->acquireLock($lockKey);

        try {
            switch ($action) {
                case self::ACTION_ADD:
                    return $this->runAdd($data, false);
                case self::ACTION_ADD_REVISI:
                    return $this->runAdd($data, true);
                case self::ACTION_UPDATE:
                    return $this->runUpdate($data);
                case self::ACTION_INSERT_PARSIAL:
                    return $this->runInsertParsial($data);
                default:
                    throw new Exception('Unknown PersistJadwal action: ' . $action, 400);
            }
        } finally {
            $this->releaseLock($lockKey);
        }
    }

    /**
     * @return array{status:string,message:string,side_effects?:array}
     */
    private function runAdd(object $data, bool $isRevisi): array
    {
        $idSampling = (int) ($data->id_sampling ?? 0);
        if ($idSampling <= 0) {
            throw new Exception('Id Sampling is required when add jadwal', 401);
        }

        // GET_LOCK di run() sudah mengamankan resource; tidak perlu lockForUpdate di luar transaksi JadwalServices.
        $plan = SamplingPlan::where('id', $idSampling)->first();
        if (!$plan) {
            throw new Exception('Sampling plan tidak ditemukan.', 404);
        }

        // Request sudah keluar dari antrian → pengguna lain menang; jangan insert lagi.
        if ((int) $plan->status === 1 || (string) ($plan->status_jadwal ?? '') === 'jadwal') {
            $oleh = $this->resolvePetugasJadwalName($plan, $idSampling);
            $message = $oleh !== ''
                ? "Request ini sudah dijadwalkan oleh {$oleh}. Silakan cek jadwal tersebut di menu Sampling Plan."
                : 'Request ini sudah dijadwalkan oleh pengguna lain. Silakan cek jadwal tersebut di menu Sampling Plan.';

            return [
                'status' => self::RESULT_SKIPPED,
                'message' => $message,
            ];
        }

        // Inkonsistensi: request masih status=0 tapi sudah ada jadwal aktif (orphan/seed/partial).
        // Karena request masih di antrian, izinkan penjadwalan ulang: nonaktifkan jadwal aktif lama dulu.
        $existingActiveCount = Jadwal::where('id_sampling', $idSampling)
            ->where('is_active', true)
            ->count();
        if ($existingActiveCount > 0) {
            Jadwal::where('id_sampling', $idSampling)
                ->where('is_active', true)
                ->update(['is_active' => false]);
            Log::channel('sampling')->warning('PersistJadwal: heal orphan active jadwal before add', [
                'id_sampling' => $idSampling,
                'no_quotation' => $data->no_quotation ?? null,
                'deactivated' => $existingActiveCount,
            ]);
        }

        $ok = JadwalServices::on('addJadwal', $data)->addJadwalSP();
        if (!$ok) {
            throw new Exception('Gagal menambah jadwal sampling.', 400);
        }

        if ($isRevisi && !empty($data->kategori)) {
            if (is_array($data->tanggal)) {
                for ($i = 0; $i < count($data->tanggal); $i++) {
                    $tanggalBaru = $data->tanggal[$i];
                    $kategoriArray = $data->kategori[$i] ?? null;
                    if (!is_array($kategoriArray) || count(array_filter($kategoriArray)) === 0) {
                        throw new Exception('Kategori wajib diisi untuk tanggal ke-' . ($i + 1) . '.', 400);
                    }
                    JadwalServices::syncTanggalSamplingOrderDetail($data->no_quotation, $kategoriArray, $tanggalBaru);
                }
            } else {
                JadwalServices::syncTanggalSamplingOrderDetail($data->no_quotation, $data->kategori, $data->tanggal);
            }
        }

        return [
            'status' => self::RESULT_DONE,
            'message' => 'Jadwal berhasil disimpan.',
            'side_effects' => [
                'type' => 'render_sampling_plan',
                'quotation_id' => $data->quotation_id ?? null,
                'no_quotation' => $data->no_quotation ?? null,
            ],
        ];
    }

    /**
     * @return array{status:string,message:string,side_effects?:array}
     */
    private function runUpdate(object $data): array
    {
        $stale = $this->detectStaleUpdateSource($data);
        if ($stale !== null) {
            return $stale;
        }

        $dataBefore = JadwalServices::getSnapshotData(
            $data->no_quotation,
            $data->tanggal_lama,
            $data->tipe_parsial ?? null,
            $data->batch_id ?? null
        );

        if ($dataBefore && $this->isUpdatePayloadIdentical($data, $dataBefore)) {
            return [
                'status' => self::RESULT_SKIPPED,
                'message' => 'Tidak ada perubahan pada jadwal. Data yang dikirim sama dengan jadwal saat ini.',
            ];
        }

        if (($data->durasi_lama ?? null) == ($data->durasi ?? null)) {
            $jadwal = JadwalServices::on('updateJadwal', $data)->updateJadwalSP();
        } else {
            $jadwal = JadwalServices::on('updateJadwalKategori', $data)->updateJadwalSPKategori();
        }

        if (!$jadwal) {
            throw new Exception('Gagal melakukan update Jadwal.', 400);
        }

        $dataAfter = JadwalServices::getSnapshotData(
            $data->no_quotation,
            $data->tanggal,
            $data->tipe_parsial ?? null
        );

        return [
            'status' => self::RESULT_DONE,
            'message' => 'Jadwal berhasil diperbarui.',
            'side_effects' => [
                'type' => 'update_followup',
                'no_quotation' => $data->no_quotation,
                'periode' => $data->periode ?? null,
                'notify_sales' => (bool) ($data->notify_sales ?? false),
                'data_before' => $dataBefore,
                'data_after' => $dataAfter,
                'karyawan' => $data->karyawan ?? null,
            ],
        ];
    }

    /**
     * @return array{status:string,message:string,side_effects?:array}
     */
    private function runInsertParsial(object $data): array
    {
        $type = explode('/', $data->no_quotation)[1] ?? '';
        if ($type === 'QTC') {
            $jadwal = JadwalServices::on('insertParsialKontrak', $data)->insertParsialKontrak();
        } else {
            $jadwal = JadwalServices::on('insertParsial', $data)->insertParsial();
        }

        if (!$jadwal) {
            throw new Exception('Gagal melakukan insert Jadwal Parsial.', 400);
        }

        return [
            'status' => self::RESULT_DONE,
            'message' => 'Jadwal parsial berhasil disimpan.',
            'side_effects' => [
                'type' => 'generate_document_sampling',
                'no_quotation' => $data->no_quotation,
                'periode' => $data->periode ?? null,
                'karyawan' => $data->karyawan ?? null,
            ],
        ];
    }

    /**
     * Skip update hanya jika SELURUH field penentu sama (jadwal + mobilisasi).
     * Satu field berubah saja → lanjut persist.
     */
    private function isUpdatePayloadIdentical(object $payload, $snapshot): bool
    {
        $incoming = $this->buildUpdateFingerprintFromPayload($payload);
        $current = $this->buildUpdateFingerprintFromCurrent($payload, $snapshot);

        return $incoming === $current;
    }

    private function buildUpdateFingerprintFromPayload(object $payload): string
    {
        $batchIds = $this->normalizeBatchIdList($payload->batch_id ?? null);

        return $this->encodeUpdateFingerprint([
            'tanggal' => $this->normDateValue($payload->tanggal ?? null),
            'jam_mulai' => $this->normTimeValue($payload->jam_mulai ?? null),
            'jam_selesai' => $this->normTimeValue($payload->jam_selesai ?? null),
            'kategori' => $this->normKategoriValue($payload->kategori ?? null),
            'durasi' => (string) ($payload->durasi ?? ''),
            'status' => (string) ($payload->status ?? ''),
            'warna' => $this->normTextValue($payload->warna ?? null),
            'note' => $this->normTextValue($payload->note ?? null),
            'driver' => $this->normTextValue($payload->driver ?? null),
            'isokinetic' => (int) ($payload->isokinetic ?? 0),
            'pendampingan_k3' => (int) ($payload->pendampingan_k3 ?? 0),
            'kendaraan' => JadwalServices::normalizePlatKey(
                is_array($payload->kendaraan ?? null)
                    ? ($payload->kendaraan[0] ?? '')
                    : ($payload->kendaraan ?? '')
            ),
            'tebeng_dengan' => (string) (JadwalServices::normalizeTebengDengan($payload->tebeng_dengan ?? null) ?? ''),
            'sampler' => $this->normSamplerNames($payload->sampler ?? []),
            'id_cabang' => $this->normCabangValue($payload->id_cabang ?? null),
            'alamat' => $this->normTextValue($payload->alamat ?? null),
            'wilayah' => $this->normTextValue(JadwalServices::resolveWilayahForUpdate($payload->no_quotation)),
            'periode' => $this->normTextValue($payload->periode ?? null),
            'urutan' => (string) ($payload->urutan ?? ''),
            'durasi_personal' => $this->normDurasiPersonalValue($payload->durasi_personal ?? null),
            'tujuan_sampling' => $this->normTextValue($payload->tujuan_sampling ?? null),
            'estimasi_perjalanan' => $this->normTextValue($payload->estimasi_perjalanan ?? null),
            'waktu_berangkat' => $this->normTextValue($payload->waktu_berangkat_estimasi ?? null),
            'keterangan_akomodasi' => $this->normTextValue($payload->keterangan_akomodasi ?? null),
            'rute_perjalanan' => $this->normTextValue($payload->rute_perjalanan ?? null),
            'keterangan_operasional' => $this->normTextValue($payload->keterangan_operasional ?? null),
            'peralatan_sampling' => $this->normPeralatanValue($payload->peralatan_sampling ?? []),
            'batch_id' => $batchIds,
        ]);
    }

    private function buildUpdateFingerprintFromCurrent(object $payload, $snapshot): string
    {
        $batchIds = $this->normalizeBatchIdList($payload->batch_id ?? ($snapshot->batch_id ?? null));
        $mobilisasi = JadwalMobilisasiService::findActiveByBatchIds($batchIds) ?: [];

        $durasiPersonal = [];
        if (!empty($batchIds)) {
            $durasiPersonal = Jadwal::whereIn('id', $batchIds)
                ->where('is_active', true)
                ->orderBy('id')
                ->pluck('durasi_personal')
                ->map(static function ($v) {
                    return (string) ($v ?? '');
                })
                ->values()
                ->all();
        }

        $alamat = (string) ($snapshot->alamat ?? '');
        if ($alamat === '' && !empty($batchIds)) {
            $alamat = (string) (Jadwal::whereIn('id', $batchIds)->where('is_active', true)->value('alamat') ?? '');
        }

        return $this->encodeUpdateFingerprint([
            'tanggal' => $this->normDateValue($snapshot->tanggal ?? null),
            'jam_mulai' => $this->normTimeValue($snapshot->jam_mulai ?? null),
            'jam_selesai' => $this->normTimeValue($snapshot->jam_selesai ?? null),
            'kategori' => $this->normKategoriValue($snapshot->kategori ?? null),
            'durasi' => (string) ($snapshot->durasi ?? ''),
            'status' => (string) ($snapshot->status ?? ''),
            'warna' => $this->normTextValue($snapshot->warna ?? null),
            'note' => $this->normTextValue($snapshot->note ?? null),
            'driver' => $this->normTextValue($snapshot->driver ?? null),
            'isokinetic' => (int) ($snapshot->isokinetic ?? 0),
            'pendampingan_k3' => (int) ($snapshot->pendampingan_k3 ?? 0),
            'kendaraan' => JadwalServices::normalizePlatKey($snapshot->kendaraan ?? ''),
            'tebeng_dengan' => (string) (JadwalServices::normalizeTebengDengan($snapshot->tebeng_dengan ?? null) ?? ''),
            'sampler' => $this->normSamplerNames(explode(',', (string) ($snapshot->sampler ?? ''))),
            'id_cabang' => $this->normCabangValue($snapshot->id_cabang ?? null),
            'alamat' => $this->normTextValue($alamat),
            'wilayah' => $this->normTextValue($snapshot->wilayah ?? null),
            'periode' => $this->normTextValue($snapshot->periode ?? null),
            'urutan' => (string) ($snapshot->urutan ?? ''),
            'durasi_personal' => $this->normDurasiPersonalValue($durasiPersonal),
            'tujuan_sampling' => $this->normTextValue($mobilisasi['tujuan_sampling'] ?? ($mobilisasi['tujuan_sampling_pilihan'] ?? '')),
            'estimasi_perjalanan' => $this->normTextValue($mobilisasi['estimasi_perjalanan'] ?? ''),
            'waktu_berangkat' => $this->normTextValue($mobilisasi['waktu_berangkat'] ?? ''),
            'keterangan_akomodasi' => $this->normTextValue($mobilisasi['keterangan_akomodasi'] ?? ''),
            'rute_perjalanan' => $this->normTextValue($mobilisasi['rute_perjalanan'] ?? ''),
            'keterangan_operasional' => $this->normTextValue(
                $mobilisasi['keterangan_operasional'] ?? ($mobilisasi['keterangan_operasional_sp'] ?? '')
            ),
            'peralatan_sampling' => $this->normPeralatanValue($mobilisasi['peralatan_sampling'] ?? []),
            'batch_id' => $batchIds,
        ]);
    }

    private function encodeUpdateFingerprint(array $state): string
    {
        ksort($state);

        return json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function normDateValue($v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        try {
            return Carbon::parse($v)->format('Y-m-d');
        } catch (\Throwable $e) {
            return (string) $v;
        }
    }

    private function normTimeValue($v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        $s = (string) $v;

        return strlen($s) >= 5 ? substr($s, 0, 5) : $s;
    }

    private function normTextValue($v): string
    {
        $s = trim((string) ($v ?? ''));
        if ($s === '') {
            return '';
        }
        $plain = trim(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $plain = preg_replace('/\s+/u', ' ', $plain);

        return (string) $plain;
    }

    private function normKategoriValue($v): string
    {
        if (is_string($v)) {
            $decoded = json_decode($v, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $v = $decoded;
            }
        }
        if (!is_array($v)) {
            $v = [$v];
        }
        $v = array_values(array_filter(array_map('strval', $v), static function ($x) {
            return $x !== '';
        }));
        sort($v);

        return json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    private function normSamplerNames($raw): string
    {
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        $names = [];
        foreach ($raw as $s) {
            $s = trim((string) $s);
            if ($s === '') {
                continue;
            }
            if (strpos($s, ',') !== false) {
                $names[] = trim(explode(',', $s)[1] ?? $s);
            } else {
                $names[] = $s;
            }
        }
        sort($names);

        return json_encode(array_values($names), JSON_UNESCAPED_UNICODE);
    }

    private function normCabangValue($v): string
    {
        if (is_array($v)) {
            $ids = array_values(array_filter(array_map('strval', $v), static function ($x) {
                return $x !== '';
            }));
            sort($ids);

            return json_encode($ids, JSON_UNESCAPED_UNICODE);
        }

        return trim((string) ($v ?? ''));
    }

    private function normDurasiPersonalValue($raw): string
    {
        if ($raw === null || $raw === '') {
            return '[]';
        }
        if (is_string($raw) && strpos($raw, ',') !== false) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        $vals = array_map(static function ($v) {
            return (string) ($v ?? '');
        }, array_values($raw));

        return json_encode($vals, JSON_UNESCAPED_UNICODE);
    }

    private function normPeralatanValue($raw): string
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return '[]';
        }

        $rows = [];
        foreach ($raw as $item) {
            if (!is_array($item) && !is_object($item)) {
                continue;
            }
            $row = (array) $item;
            $nama = trim((string) ($row['nama_alat'] ?? ''));
            if ($nama === '') {
                continue;
            }
            $rows[] = [
                'nama' => mb_strtolower($nama),
                'jumlah' => (int) ($row['jumlah_alat'] ?? $row['jumlah'] ?? 0),
                'jenis' => trim((string) ($row['jenis_peralatan'] ?? '')),
                'warna' => trim((string) ($row['warna'] ?? '')),
                'cabang' => (string) ($row['id_cabang'] ?? $row['branch_id'] ?? ''),
            ];
        }
        usort($rows, static function ($a, $b) {
            return strcmp($a['nama'], $b['nama']);
        });

        return json_encode($rows, JSON_UNESCAPED_UNICODE);
    }

    private function normalizeBatchIdList($batchIds): array
    {
        if (!is_array($batchIds)) {
            $batchIds = array_filter(array_map('intval', explode(',', (string) $batchIds)));
        } else {
            $batchIds = array_filter(array_map('intval', $batchIds));
        }
        $batchIds = array_values($batchIds);
        sort($batchIds);

        return $batchIds;
    }

    public function runSideEffects(array $sideEffects, string $actor = null): void
    {
        if (empty($sideEffects['type'])) {
            return;
        }

        $type = $sideEffects['type'];
        if ($type === 'render_sampling_plan') {
            $noQt = (string) ($sideEffects['no_quotation'] ?? '');
            $parts = explode('/', $noQt);
            $qtType = $parts[1] ?? '';
            $quotationId = $sideEffects['quotation_id'] ?? null;
            if (!$quotationId || !$qtType) {
                return;
            }
            if ($qtType === 'QTC') {
                dispatch(new RenderSamplingPlan($quotationId, 'kontrak'));
            } elseif ($qtType === 'QT') {
                dispatch(new RenderSamplingPlan($quotationId, 'non_kontrak'));
            }
            return;
        }

        if ($type === 'update_followup') {
            JadwalServices::notifperubahan(
                $sideEffects['data_before'] ?? null,
                $sideEffects['data_after'] ?? null,
                (bool) ($sideEffects['notify_sales'] ?? false)
            );
            $this->dispatchGenerateDocumentSampling(
                $sideEffects['no_quotation'] ?? '',
                $sideEffects['periode'] ?? null,
                $sideEffects['karyawan'] ?? $actor
            );
            return;
        }

        if ($type === 'generate_document_sampling') {
            $this->dispatchGenerateDocumentSampling(
                $sideEffects['no_quotation'] ?? '',
                $sideEffects['periode'] ?? null,
                $sideEffects['karyawan'] ?? $actor
            );
        }
    }

    private function dispatchGenerateDocumentSampling(string $noQuotation, $periode, $karyawan): void
    {
        $parts = explode('/', $noQuotation);
        $qtType = $parts[1] ?? '';
        if ($qtType === 'QT') {
            $quotation = QuotationNonKontrak::where('no_document', $noQuotation)->first();
            if (!$quotation) {
                return;
            }
            JobTask::insert([
                'job' => 'GenerateDocumentSampling',
                'status' => 'processing',
                'no_document' => $quotation->no_document,
                'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
            dispatch(new GenerateDocumentSamplingJob('QT', $quotation->id, null, $karyawan));
            return;
        }

        if ($qtType === 'QTC') {
            $quotation = QuotationKontrakH::where('no_document', $noQuotation)->first();
            if (!$quotation) {
                return;
            }
            JobTask::insert([
                'job' => 'GenerateDocumentSampling',
                'status' => 'processing',
                'no_document' => $quotation->no_document,
                'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
            dispatch(new GenerateDocumentSamplingJob('QTC', $quotation->id, $periode, $karyawan));
        }
    }

    /**
     * Nama petugas yang sudah menjadwalkan request (untuk pesan end-user).
     */
    private function resolvePetugasJadwalName(SamplingPlan $plan, int $idSampling): string
    {
        $name = trim((string) ($plan->petugas_jadwal ?? ''));
        if ($name !== '') {
            return $name;
        }

        $fromJadwal = Jadwal::where('id_sampling', $idSampling)
            ->where('is_active', true)
            ->whereNotNull('created_by')
            ->orderByDesc('id')
            ->value('created_by');

        return trim((string) ($fromJadwal ?? ''));
    }

    /**
     * Cegah double update: sumber (batch/jadwal_id + tanggal_lama) harus masih aktif.
     * Jika user lain sudah memindahkan tanggal, skip (jangan insert baris baru).
     *
     * @return array{status:string,message:string}|null
     */
    private function detectStaleUpdateSource(object $data): ?array
    {
        $batchIds = $data->batch_id ?? [];
        if (!is_array($batchIds)) {
            $batchIds = array_values(array_filter(array_map('intval', explode(',', (string) $batchIds))));
        } else {
            $batchIds = array_values(array_filter(array_map('intval', $batchIds)));
        }

        $jadwalId = (int) ($data->jadwal_id ?? $data->id ?? 0);
        if (empty($batchIds) && $jadwalId > 0) {
            $batchIds = [$jadwalId];
        }

        if (empty($batchIds)) {
            return null;
        }

        $tanggalLama = (string) ($data->tanggal_lama ?? '');
        try {
            if ($tanggalLama !== '') {
                $tanggalLama = Carbon::parse($tanggalLama)->format('Y-m-d');
            }
        } catch (\Throwable $e) {
            // keep raw
        }

        $activeOnOldDate = Jadwal::whereIn('id', $batchIds)
            ->where('is_active', true)
            ->when($tanggalLama !== '', function ($q) use ($tanggalLama) {
                $q->whereDate('tanggal', $tanggalLama);
            })
            ->count();

        if ($activeOnOldDate > 0) {
            return null;
        }

        // Sumber sudah tidak aktif / tanggal sudah digeser orang lain.
        $oleh = Jadwal::whereIn('id', $batchIds)
            ->orderByDesc('updated_at')
            ->value('updated_by');
        if (!$oleh) {
            $oleh = Jadwal::where('no_quotation', $data->no_quotation ?? '')
                ->where('is_active', true)
                ->when(!empty($data->periode), function ($q) use ($data) {
                    $q->where('periode', $data->periode);
                })
                ->orderByDesc('updated_at')
                ->value('updated_by');
        }
        $oleh = trim((string) ($oleh ?? ''));

        $message = $oleh !== ''
            ? "Jadwal ini sudah diubah oleh {$oleh}. Silakan tutup form, muat ulang daftar Sampling Plan, lalu edit lagi jika perlu."
            : 'Jadwal ini sudah diubah oleh pengguna lain. Silakan tutup form, muat ulang daftar Sampling Plan, lalu edit lagi jika perlu.';

        Log::channel('sampling')->info('PersistJadwal: skip stale update', [
            'no_quotation' => $data->no_quotation ?? null,
            'jadwal_id' => $jadwalId,
            'batch_id' => $batchIds,
            'tanggal_lama' => $tanggalLama,
            'tanggal_baru' => $data->tanggal ?? null,
            'oleh' => $oleh,
            'attempt_by' => $data->karyawan ?? null,
        ]);

        return [
            'status' => self::RESULT_SKIPPED,
            'message' => $message,
        ];
    }

    private function acquireLock(string $lockName): void
    {
        // MySQL named lock — works even when CACHE_DRIVER=file
        $safe = substr(preg_replace('/[^A-Za-z0-9:_-]/', '_', $lockName), 0, 64);
        $lockResult = DB::select('SELECT GET_LOCK(?, 30) AS acquired', [$safe]);
        $acquired = isset($lockResult[0]) && (int) $lockResult[0]->acquired === 1;
        if (!$acquired) {
            throw new Exception('Jadwal sedang diproses oleh pengguna lain. Silakan coba lagi sebentar.', 409);
        }
        $this->activeLockName = $safe;
    }

    private function releaseLock(string $lockName): void
    {
        $safe = $this->activeLockName ?: substr(preg_replace('/[^A-Za-z0-9:_-]/', '_', $lockName), 0, 64);
        try {
            DB::select('SELECT RELEASE_LOCK(?)', [$safe]);
        } catch (\Throwable $e) {
            Log::channel('sampling')->warning('RELEASE_LOCK failed', ['lock' => $safe, 'error' => $e->getMessage()]);
        }
        $this->activeLockName = null;
    }

    /** @var string|null */
    private $activeLockName = null;
}
