<?php

namespace App\Services;

use App\Models\IoPeralatanTim;
use App\Models\Jadwal;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class IoPeralatanTimService
{
    /**
     * Normalisasi nama petugas agar match merge IO frontend:
     * split koma → trim → lower → sort → join "|" → sha1 (aman untuk unique index)
     */
    public static function normalizePetugasKey(?string $raw): string
    {
        $names = self::petugasNameList($raw);
        if ($names === []) {
            return '';
        }

        sort($names, SORT_STRING);
        $joined = implode('|', $names);

        return sha1($joined);
    }

    /**
     * Daftar nama petugas (lower+trim) dari string CSV / HTML entity.
     *
     * @return list<string>
     */
    public static function petugasNameList(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $decoded = html_entity_decode($raw, ENT_QUOTES, 'UTF-8');

        return array_values(array_filter(array_map(function ($name) {
            return mb_strtolower(trim($name));
        }, preg_split('/\s*,\s*/', $decoded) ?: [])));
    }

    /**
     * @return array<string, array> map petugas_key => peralatan list
     */
    public static function mapByTanggal(string $tanggal): array
    {
        if (!Schema::hasTable('io_peralatan_tim')) {
            return [];
        }

        $map = [];
        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', $tanggal)
            ->get(['petugas_key', 'peralatan']);

        foreach ($rows as $row) {
            $key = (string) $row->petugas_key;
            if ($key === '') {
                continue;
            }
            $map[$key] = JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
        }

        return $map;
    }

    /**
     * Ambil peralatan aktual aktif yang memuat salah satu batch_id (paling akurat untuk index IO).
     * Lookup by petugas_key sering gagal karena sampler di jadwal = 1 orang, sementara IO = tim.
     *
     * @param  mixed  $batchIds
     * @return array<int, array>
     */
    public static function resolvePeralatanForBatches(string $tanggal, $batchIds): array
    {
        if (!Schema::hasTable('io_peralatan_tim') || trim($tanggal) === '') {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', JadwalMobilisasiService::flattenBatchIds($batchIds)),
            fn ($id) => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', Carbon::parse($tanggal)->format('Y-m-d'))
            ->get(['batch_ids', 'peralatan']);

        foreach ($rows as $row) {
            $rowIds = array_values(array_unique(array_filter(
                array_map('intval', JadwalMobilisasiService::flattenBatchIds($row->batch_ids ?? [])),
                fn ($id) => $id > 0
            )));
            if ($rowIds === []) {
                continue;
            }
            if (array_intersect($ids, $rowIds) !== []) {
                return JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
            }
        }

        return [];
    }

    public static function findActive(string $tanggal, string $petugasKey): ?IoPeralatanTim
    {
        if (!Schema::hasTable('io_peralatan_tim') || $petugasKey === '') {
            return null;
        }

        return IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', $tanggal)
            ->where('petugas_key', $petugasKey)
            ->first();
    }

    public static function resolveTransportDisplay(
        string $tanggal,
        $batchIds,
        string $sampler,
        ?string $kendaraanJadwal,
        ?string $driverJadwal
    ): array {
        $saved = self::findActive($tanggal, self::normalizePetugasKey($sampler));
        if (!$saved && Schema::hasTable('io_peralatan_tim')) {
            // Fallback untuk keberangkatan dengan petugas_key yang berbeda dari data IO.
            foreach (JadwalMobilisasiService::flattenBatchIds($batchIds) as $id) {
                $saved = IoPeralatanTim::query()
                    ->where('is_active', true)
                    ->whereDate('tanggal', $tanggal)
                    ->where(function ($query) use ($id) {
                        $query->whereJsonContains('batch_ids', (int) $id)
                            ->orWhereJsonContains('batch_ids', (string) $id);
                    })
                    ->orderByDesc('id')
                    ->first();
                if ($saved) {
                    break;
                }
            }
        }

        return self::formatTransportDisplay($saved, $kendaraanJadwal, $driverJadwal);
    }

    public static function formatTransportDisplay(?IoPeralatanTim $saved, ?string $kendaraanJadwal, ?string $driverJadwal): array
    {
        $kendaraanJadwal = trim((string) $kendaraanJadwal) ?: null;
        $driverJadwal = trim((string) $driverJadwal) ?: null;
        $kendaraanAktual = trim((string) ($saved->kendaraan ?? ''));
        $driverAktual = trim((string) ($saved->driver ?? ''));
        $kendaraanAktual = $kendaraanAktual !== '' ? $kendaraanAktual : null;
        $driverAktual = $driverAktual !== '' ? $driverAktual : null;

        return [
            'kendaraan_jadwal' => $kendaraanJadwal,
            'driver_jadwal' => $driverJadwal,
            'kendaraan_aktual' => $kendaraanAktual,
            'driver_aktual' => $driverAktual,
            'kendaraan_display' => $kendaraanAktual ?? $kendaraanJadwal,
            'driver_display' => $driverAktual ?? $driverJadwal,
            'source' => $kendaraanAktual !== null || $driverAktual !== null ? 'aktual' : 'jadwal',
        ];
    }

    /**
     * Plat/driver tampilan: aktual IO (Peralatan Tim) jika sudah disimpan, else jadwal SP.
     * Dipakai web Informasi Operasional dan apps-fdl agar sumbernya sama.
     *
     * @return array{
     *   kendaraan_jadwal:?string,
     *   driver_jadwal:?string,
     *   kendaraan_aktual:?string,
     *   driver_aktual:?string,
     *   kendaraan_display:?string,
     *   driver_display:?string,
     *   source:string
     * }
     */
    public static function resolveTransportDisplay(
        string $tanggal,
        $batchId,
        ?string $sampler,
        $kendaraanJadwal,
        $driverJadwal
    ): array {
        $saved = null;
        if (Schema::hasTable('io_peralatan_tim')) {
            $petugasKey = self::normalizePetugasKey($sampler);
            if ($petugasKey !== '') {
                $saved = self::findActive($tanggal, $petugasKey);
            }
            if (!$saved) {
                $saved = self::findActiveByBatches($tanggal, $batchId);
            }
            if (!$saved) {
                // Fallback web-style: cari row yang memuat salah satu batch (tim multi-PT).
                foreach (JadwalMobilisasiService::flattenBatchIds($batchId) as $bid) {
                    $hit = IoPeralatanTim::query()
                        ->where('is_active', true)
                        ->whereDate('tanggal', $tanggal)
                        ->where(function ($q) use ($bid) {
                            $q->whereJsonContains('batch_ids', (int) $bid)
                                ->orWhereJsonContains('batch_ids', (string) $bid);
                        })
                        ->orderByDesc('id')
                        ->first();
                    if ($hit) {
                        $saved = $hit;
                        break;
                    }
                }
            }
        }

        return self::formatTransportDisplay($saved, $kendaraanJadwal, $driverJadwal);
    }

    /**
     * @return array{
     *   kendaraan_jadwal:?string,
     *   driver_jadwal:?string,
     *   kendaraan_aktual:?string,
     *   driver_aktual:?string,
     *   kendaraan_display:?string,
     *   driver_display:?string,
     *   source:string
     * }
     */
    public static function formatTransportDisplay(
        ?IoPeralatanTim $saved,
        ?string $kendaraanJadwal,
        ?string $driverJadwal
    ): array {
        $kendaraanJadwal = trim((string) $kendaraanJadwal) ?: null;
        $driverJadwal = trim((string) $driverJadwal) ?: null;
        $kendaraanAktual = ($saved && $saved->kendaraan !== null && trim((string) $saved->kendaraan) !== '')
            ? trim((string) $saved->kendaraan)
            : null;
        $driverAktual = ($saved && $saved->driver !== null && trim((string) $saved->driver) !== '')
            ? trim((string) $saved->driver)
            : null;
        $hasAktual = $kendaraanAktual !== null || $driverAktual !== null;

        return [
            'kendaraan_jadwal' => $kendaraanJadwal,
            'driver_jadwal' => $driverJadwal,
            'kendaraan_aktual' => $kendaraanAktual,
            'driver_aktual' => $driverAktual,
            'kendaraan_display' => $kendaraanAktual ?? $kendaraanJadwal,
            'driver_display' => $driverAktual ?? $driverJadwal,
            'source' => $hasAktual ? 'aktual' : 'jadwal',
        ];
    }

    /**
     * Plat/driver tampilan: aktual IO (Peralatan Tim) jika sudah disimpan, else jadwal SP.
     * Dipakai web Informasi Operasional dan apps-fdl agar sumbernya sama.
     *
     * @return array{
     *   kendaraan_jadwal:?string,
     *   driver_jadwal:?string,
     *   kendaraan_aktual:?string,
     *   driver_aktual:?string,
     *   kendaraan_display:?string,
     *   driver_display:?string,
     *   source:string
     * }
     */
    public static function resolveTransportDisplay(
        string $tanggal,
        $batchId,
        ?string $sampler,
        $kendaraanJadwal,
        $driverJadwal
    ): array {
        $saved = null;
        if (Schema::hasTable('io_peralatan_tim')) {
            $petugasKey = self::normalizePetugasKey($sampler);
            if ($petugasKey !== '') {
                $saved = self::findActive($tanggal, $petugasKey);
            }
            if (!$saved) {
                $saved = self::findActiveByBatches($tanggal, $batchId);
            }
            if (!$saved) {
                // Fallback web-style: cari row yang memuat salah satu batch (tim multi-PT).
                foreach (JadwalMobilisasiService::flattenBatchIds($batchId) as $bid) {
                    $hit = IoPeralatanTim::query()
                        ->where('is_active', true)
                        ->whereDate('tanggal', $tanggal)
                        ->where(function ($q) use ($bid) {
                            $q->whereJsonContains('batch_ids', (int) $bid)
                                ->orWhereJsonContains('batch_ids', (string) $bid);
                        })
                        ->orderByDesc('id')
                        ->first();
                    if ($hit) {
                        $saved = $hit;
                        break;
                    }
                }
            }
        }

        return self::formatTransportDisplay($saved, $kendaraanJadwal, $driverJadwal);
    }

    /**
     * @return array{
     *   kendaraan_jadwal:?string,
     *   driver_jadwal:?string,
     *   kendaraan_aktual:?string,
     *   driver_aktual:?string,
     *   kendaraan_display:?string,
     *   driver_display:?string,
     *   source:string
     * }
     */
    public static function formatTransportDisplay(
        ?IoPeralatanTim $saved,
        ?string $kendaraanJadwal,
        ?string $driverJadwal
    ): array {
        $kendaraanJadwal = trim((string) $kendaraanJadwal) ?: null;
        $driverJadwal = trim((string) $driverJadwal) ?: null;
        $kendaraanAktual = ($saved && $saved->kendaraan !== null && trim((string) $saved->kendaraan) !== '')
            ? trim((string) $saved->kendaraan)
            : null;
        $driverAktual = ($saved && $saved->driver !== null && trim((string) $saved->driver) !== '')
            ? trim((string) $saved->driver)
            : null;
        $hasAktual = $kendaraanAktual !== null || $driverAktual !== null;

        return [
            'kendaraan_jadwal' => $kendaraanJadwal,
            'driver_jadwal' => $driverJadwal,
            'kendaraan_aktual' => $kendaraanAktual,
            'driver_aktual' => $driverAktual,
            'kendaraan_display' => $kendaraanAktual ?? $kendaraanJadwal,
            'driver_display' => $driverAktual ?? $driverJadwal,
            'source' => $hasAktual ? 'aktual' : 'jadwal',
        ];
    }

    /**
     * Cari IO aktif yang memuat salah satu batch_id (fallback bila petugas_key beda/lebih sempit).
     * Utamakan row yang sudah punya driver/kendaraan aktual.
     *
     * @param  mixed  $batchIds
     */
    public static function findActiveByBatches(string $tanggal, $batchIds): ?IoPeralatanTim
    {
        if (!Schema::hasTable('io_peralatan_tim') || trim($tanggal) === '') {
            return null;
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', JadwalMobilisasiService::flattenBatchIds($batchIds)),
            fn ($id) => $id > 0
        )));
        if ($ids === []) {
            return null;
        }

        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', Carbon::parse($tanggal)->format('Y-m-d'))
            ->orderByDesc('id')
            ->get();

        $fallback = null;
        foreach ($rows as $row) {
            $rowIds = array_values(array_unique(array_filter(
                array_map('intval', JadwalMobilisasiService::flattenBatchIds($row->batch_ids ?? [])),
                fn ($id) => $id > 0
            )));
            if ($rowIds === [] || array_intersect($ids, $rowIds) === []) {
                continue;
            }
            $hasTransport = trim((string) ($row->driver ?? '')) !== ''
                || trim((string) ($row->kendaraan ?? '')) !== '';
            if ($hasTransport) {
                return $row;
            }
            if ($fallback === null) {
                $fallback = $row;
            }
        }

        return $fallback;
    }

    /**
     * Cari row by tanggal+petugas_key (aktif dulu, fallback inactive).
     * Perlu untuk upsert: unique index tidak membedakan is_active.
     */
    public static function findByTanggalPetugas(string $tanggal, string $petugasKey): ?IoPeralatanTim
    {
        if (!Schema::hasTable('io_peralatan_tim') || $petugasKey === '') {
            return null;
        }

        $active = self::findActive($tanggal, $petugasKey);
        if ($active) {
            return $active;
        }

        return IoPeralatanTim::query()
            ->whereDate('tanggal', $tanggal)
            ->where('petugas_key', $petugasKey)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Agregasi qty alat bawaan aktual tim untuk 1 tanggal.
     * Ini sumber pengunci stok (bukan peralatan_sampling jadwal).
     *
     * @param  array<int, int|string>|null  $excludeBatchIds
     * @return array<string, int> map "NAMA|cabangId" => qty
     */
    public static function usedQtyByTanggal(
        string $tanggal,
        ?string $excludePetugasKey = null,
        $excludeBatchIds = null
    ): array {
        if (!Schema::hasTable('io_peralatan_tim') || trim($tanggal) === '') {
            return [];
        }

        $excludeKey = $excludePetugasKey !== null ? trim($excludePetugasKey) : '';
        $excludeBatches = JadwalMobilisasiService::normalizeBatchIds($excludeBatchIds);
        $excludeIds = $excludeBatches['ids'] ?? [];

        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', $tanggal)
            ->get(['petugas_key', 'batch_ids', 'peralatan']);

        $used = [];
        foreach ($rows as $row) {
            $key = (string) ($row->petugas_key ?? '');
            if ($excludeKey !== '' && $key === $excludeKey) {
                continue;
            }

            if ($excludeIds !== []) {
                $rowBatches = JadwalMobilisasiService::normalizeBatchIds($row->batch_ids ?? []);
                if (!empty(array_intersect($excludeIds, $rowBatches['ids'] ?? []))) {
                    continue;
                }
            }

            $peralatan = JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
            foreach ($peralatan as $item) {
                $namaAlat = strtoupper(trim((string) ($item['nama_alat'] ?? '')));
                $kodeList = [];
                if (!empty($item['kode_aset_list']) && is_array($item['kode_aset_list'])) {
                    $kodeList = array_values(array_filter(array_map(function ($k) {
                        return trim((string) $k);
                    }, $item['kode_aset_list'])));
                }
                $qty = $kodeList !== []
                    ? count($kodeList)
                    : (int) ($item['jumlah_alat'] ?? $item['jumlah'] ?? 0);
                $itemCabang = isset($item['id_cabang']) && $item['id_cabang'] !== ''
                    ? (int) $item['id_cabang']
                    : (isset($item['branch_id']) && $item['branch_id'] !== '' ? (int) $item['branch_id'] : 0);

                if ($namaAlat === '' || $qty < 1) {
                    continue;
                }

                $specificKey = $namaAlat . '|' . $itemCabang;
                $used[$specificKey] = ($used[$specificKey] ?? 0) + $qty;
            }
        }

        return $used;
    }

    /**
     * Daftar kode_aset yang sudah dibawa tim lain di tanggal sampling yang sama.
     * (Tanpa durasi — kunci hanya by tanggal.)
     *
     * @return array{kodes: list<string>, by_kode: array<string, string>, range: array{start: string, end: string, durasi: int}}
     */
    public static function usedKodeAsetByTanggal(
        string $tanggal,
        ?string $excludePetugasKey = null,
        int $durasi = 1
    ): array {
        $start = Carbon::parse($tanggal)->format('Y-m-d');
        // Param $durasi diabaikan (kompatibilitas signature); kunci hanya tanggal yang sama.
        $empty = [
            'kodes' => [],
            'by_kode' => [],
            'range' => ['start' => $start, 'end' => $start, 'durasi' => 1],
        ];

        if (!Schema::hasTable('io_peralatan_tim') || trim($tanggal) === '') {
            return $empty;
        }

        $excludeKey = $excludePetugasKey !== null ? trim($excludePetugasKey) : '';
        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', $start)
            ->get(['petugas_key', 'petugas_sampling', 'peralatan']);

        $kodes = [];
        $byKode = [];
        foreach ($rows as $row) {
            $key = (string) ($row->petugas_key ?? '');
            if ($excludeKey !== '' && $key === $excludeKey) {
                continue;
            }

            $owner = trim((string) ($row->petugas_sampling ?? '')) ?: $key;
            $peralatan = JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
            foreach ($peralatan as $item) {
                $list = $item['kode_aset_list'] ?? [];
                if (!is_array($list)) {
                    continue;
                }
                foreach ($list as $kode) {
                    $kode = trim((string) $kode);
                    if ($kode === '' || isset($byKode[$kode])) {
                        continue;
                    }
                    $byKode[$kode] = $owner;
                    $kodes[] = $kode;
                }
            }
        }

        return [
            'kodes' => $kodes,
            'by_kode' => $byKode,
            'range' => ['start' => $start, 'end' => $start, 'durasi' => 1],
        ];
    }

    /**
     * Map peralatan → [nama_lower => qty] untuk diff snapshot.
     *
     * @param  array<int, array>  $list
     * @return array<string, array{nama_alat: string, jumlah_alat: int}>
     */
    private static function peralatanIndex(array $list): array
    {
        $map = [];
        foreach (JadwalMobilisasiService::normalizePeralatanList($list) as $item) {
            $nama = trim((string) ($item['nama_alat'] ?? ''));
            if ($nama === '') {
                continue;
            }
            $key = mb_strtolower($nama);
            $map[$key] = [
                'nama_alat' => $nama,
                'jumlah_alat' => (int) ($item['jumlah_alat'] ?? 0),
            ];
        }

        return $map;
    }

    /**
     * Hitung diff antara sebelum & sesudah untuk audit trail.
     *
     * @param  array<int, array>  $before
     * @param  array<int, array>  $after
     * @return array{added: array, removed: array, changed: array, has_changes: bool}
     */
    public static function diffPeralatan(array $before, array $after): array
    {
        $beforeMap = self::peralatanIndex($before);
        $afterMap = self::peralatanIndex($after);

        $added = [];
        $removed = [];
        $changed = [];

        foreach ($afterMap as $key => $item) {
            if (!isset($beforeMap[$key])) {
                $added[] = [
                    'nama_alat' => $item['nama_alat'],
                    'jumlah_alat' => $item['jumlah_alat'],
                    'delta' => $item['jumlah_alat'],
                ];
                continue;
            }
            $prevQty = (int) $beforeMap[$key]['jumlah_alat'];
            $nextQty = (int) $item['jumlah_alat'];
            if ($prevQty !== $nextQty) {
                $changed[] = [
                    'nama_alat' => $item['nama_alat'],
                    'jumlah_sebelum' => $prevQty,
                    'jumlah_sesudah' => $nextQty,
                    'delta' => $nextQty - $prevQty,
                ];
            }
        }

        foreach ($beforeMap as $key => $item) {
            if (!isset($afterMap[$key])) {
                $removed[] = [
                    'nama_alat' => $item['nama_alat'],
                    'jumlah_alat' => $item['jumlah_alat'],
                    'delta' => -1 * (int) $item['jumlah_alat'],
                ];
            }
        }

        return [
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
            'has_changes' => $added !== [] || $removed !== [] || $changed !== [],
        ];
    }

    /**
     * Append 1 entri snapshot ke record (append-only).
     *
     * @param  array<int, array>  $before
     * @param  array<int, array>  $after
     */
    public static function buildSnapshotEntry(
        array $before,
        array $after,
        string $action,
        ?string $actor,
        string $petugasSampling,
        string $at
    ): array {
        $diff = self::diffPeralatan($before, $after);

        return [
            'at' => $at,
            'action' => $action,
            'updated_by' => $actor,
            'petugas_sampling' => trim($petugasSampling),
            'before' => JadwalMobilisasiService::normalizePeralatanList($before),
            'after' => JadwalMobilisasiService::normalizePeralatanList($after),
            'added' => $diff['added'],
            'removed' => $diff['removed'],
            'changed' => $diff['changed'],
        ];
    }

    /**
     * Upsert bawaan aktual peralatan untuk 1 tim di 1 tanggal.
     * Setiap simpan yang berubah meng-append ke kolom snapshots.
     *
     * @param  array<int, mixed>  $batchIds
     * @param  array<int, array>  $peralatan
     */
    public static function upsert(
        string $tanggal,
        string $petugasSampling,
        array $batchIds,
        array $peralatan,
        ?int $idCabang = null,
        ?string $actor = null,
        ?string $driver = null,
        ?string $kendaraan = null
    ): IoPeralatanTim {
        $petugasKey = self::normalizePetugasKey($petugasSampling);
        if ($petugasKey === '') {
            throw new \InvalidArgumentException('petugas_sampling wajib diisi untuk menyimpan peralatan tim.');
        }

        $normalized = JadwalMobilisasiService::normalizePeralatanList($peralatan);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        // Unique (tanggal, petugas_key) berlaku juga untuk row is_active=0 (hasil release).
        // Jangan insert baru — reaktivasi / update row yang sudah ada.
        $record = self::findByTanggalPetugas($tanggal, $petugasKey);
        $isCreate = !$record;
        $wasInactive = $record && !(bool) $record->is_active;
        if (!$record) {
            $record = new IoPeralatanTim();
            $record->created_by = $actor;
            $record->created_at = $now;
            $record->is_active = true;
        }

        $before = $wasInactive
            ? []
            : JadwalMobilisasiService::normalizePeralatanList($record->peralatan ?? []);
        $diff = self::diffPeralatan($before, $normalized);
        $snapshots = is_array($record->snapshots) ? $record->snapshots : [];

        // Catat snapshot jika create, reactivate, atau ada perubahan alat/qty.
        if ($isCreate || $wasInactive || $diff['has_changes']) {
            if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                $action = $isCreate ? 'create' : ($wasInactive ? 'reactivate' : 'update');
                $snapshots[] = self::buildSnapshotEntry(
                    $before,
                    $normalized,
                    $action,
                    $actor,
                    $petugasSampling,
                    $now
                );
            }
        }

        $payload = [
            'tanggal' => $tanggal,
            'id_cabang' => $idCabang,
            'petugas_key' => $petugasKey,
            'petugas_sampling' => trim($petugasSampling),
            'batch_ids' => array_values($batchIds),
            'peralatan' => $normalized,
            'updated_by' => $actor,
            'updated_at' => $now,
            'is_active' => true,
        ];
        if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
            $payload['snapshots'] = $snapshots;
        }
        // Null mempertahankan nilai lama; string kosong menyimpan pilihan kosong di IO.
        if ($driver !== null && Schema::hasColumn('io_peralatan_tim', 'driver')) {
            $payload['driver'] = trim($driver);
        }
        if ($kendaraan !== null && Schema::hasColumn('io_peralatan_tim', 'kendaraan')) {
            $payload['kendaraan'] = trim($kendaraan);
        }

        $record->fill($payload);
        $record->save();

        return $record->fresh();
    }

    /**
     * Rekonsiliasi kepemilikan alat setelah sampler SP berubah.
     * - Detach batch dari io_peralatan_tim milik tim lama (petugas_key ≠ newKey)
     * - Jika batch_ids kosong → nonaktifkan row + release monitoring
     * - Tim baru tidak auto-dapat alat
     *
     * @param  mixed  $batchIds  satu id atau list jadwal id
     * @return array{detached: list<array>, released: list<array>, remapped: list<array>}
     */
    public static function reconcileBatchSamplerChange(
        string $tanggal,
        $batchIds,
        ?string $newPetugasSampling = null,
        ?string $actor = null
    ): array {
        $result = ['detached' => [], 'released' => [], 'remapped' => []];
        if (!Schema::hasTable('io_peralatan_tim')) {
            return $result;
        }

        $tanggalNorm = Carbon::parse($tanggal)->format('Y-m-d');
        $ids = JadwalMobilisasiService::normalizeBatchIds($batchIds)['ids'] ?? [];
        if ($ids === []) {
            return $result;
        }

        $newKey = self::normalizePetugasKey($newPetugasSampling);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', $tanggalNorm)
            ->get();

        foreach ($rows as $row) {
            $rowBatches = array_values(array_unique(array_filter(
                array_map('intval', JadwalMobilisasiService::flattenBatchIds($row->batch_ids ?? [])),
                fn ($id) => $id > 0
            )));
            $overlap = array_values(array_intersect($rowBatches, $ids));
            if ($overlap === []) {
                continue;
            }

            $rowKey = (string) ($row->petugas_key ?? '');
            // Tim sama dengan sampler baru → biarkan (tidak transfer diam-diam).
            if ($newKey !== '' && $rowKey === $newKey) {
                continue;
            }

            $beforePeralatan = JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
            $remaining = array_values(array_diff($rowBatches, $ids));
            $action = $remaining === [] ? 'sampler_release' : 'sampler_detach';

            $snapshots = is_array($row->snapshots) ? $row->snapshots : [];
            if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                $entry = self::buildSnapshotEntry(
                    $beforePeralatan,
                    $remaining === [] ? [] : $beforePeralatan,
                    $action,
                    $actor,
                    (string) ($row->petugas_sampling ?? ''),
                    $now
                );
                $entry['batch_ids_removed'] = $overlap;
                $entry['batch_ids_remaining'] = $remaining;
                $entry['new_petugas_sampling'] = trim((string) $newPetugasSampling);
                $entry['new_petugas_key'] = $newKey;
                $snapshots[] = $entry;
            }

            if ($remaining === []) {
                $row->batch_ids = [];
                $row->peralatan = [];
                $row->is_active = false;
                $row->updated_by = $actor;
                $row->updated_at = $now;
                if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                    $row->snapshots = $snapshots;
                }
                $row->save();

                MonitoringPeralatanService::syncSedangDigunakanFromPeralatan(
                    $beforePeralatan,
                    [],
                    $actor
                );

                $result['released'][] = [
                    'io_id' => (int) $row->id,
                    'petugas_sampling' => (string) ($row->petugas_sampling ?? ''),
                    'batch_ids_removed' => $overlap,
                ];
            } else {
                $row->batch_ids = $remaining;
                $row->updated_by = $actor;
                $row->updated_at = $now;
                if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                    $row->snapshots = $snapshots;
                }
                $row->save();

                $result['detached'][] = [
                    'io_id' => (int) $row->id,
                    'petugas_sampling' => (string) ($row->petugas_sampling ?? ''),
                    'batch_ids_removed' => $overlap,
                    'batch_ids_remaining' => $remaining,
                ];
            }
        }

        return $result;
    }

    /**
     * Snapshot nilai IO yang bisa diwariskan ke tim baru (alat + driver + kendaraan).
     *
     * @return array{
     *   io_id:int,
     *   petugas_sampling:string,
     *   petugas_key:string,
     *   peralatan:array,
     *   driver:?string,
     *   kendaraan:?string,
     *   id_cabang:?int
     * }|null
     */
    public static function captureInheritPayload(?IoPeralatanTim $source): ?array
    {
        if (!$source) {
            return null;
        }

        $peralatan = JadwalMobilisasiService::normalizePeralatanList($source->peralatan ?? []);
        $driver = trim((string) ($source->driver ?? ''));
        $kendaraan = trim((string) ($source->kendaraan ?? ''));
        if ($peralatan === [] && $driver === '' && $kendaraan === '') {
            return null;
        }

        return [
            'io_id' => (int) $source->id,
            'petugas_sampling' => (string) ($source->petugas_sampling ?? ''),
            'petugas_key' => (string) ($source->petugas_key ?? ''),
            'peralatan' => $peralatan,
            'driver' => $driver !== '' ? $driver : null,
            'kendaraan' => $kendaraan !== '' ? $kendaraan : null,
            'id_cabang' => $source->id_cabang !== null ? (int) $source->id_cabang : null,
        ];
    }

    /**
     * Apakah row IO sudah punya aktual (alat/driver/kendaraan) yang tidak boleh ditimpa inherit.
     */
    public static function rowHasAktual(?IoPeralatanTim $row): bool
    {
        if (!$row || !(bool) $row->is_active) {
            return false;
        }

        $peralatan = JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
        return $peralatan !== []
            || trim((string) ($row->driver ?? '')) !== ''
            || trim((string) ($row->kendaraan ?? '')) !== '';
    }

    /**
     * Wariskan IO tim lama → tim baru (ganti orang / request alat / kategori di SP).
     * Tidak menimpa bila tim baru sudah punya aktual sendiri.
     *
     * @param  array<int, int>  $batchIds
     * @param  array{
     *   io_id:int,
     *   petugas_sampling:string,
     *   petugas_key:string,
     *   peralatan:array,
     *   driver:?string,
     *   kendaraan:?string,
     *   id_cabang:?int
     * }  $inherit
     * @return array{inherited:bool, io_id:?int, from_io_id:?int, message:?string}
     */
    public static function inheritToNewTeam(
        string $tanggal,
        string $newPetugasSampling,
        array $batchIds,
        array $inherit,
        ?string $actor = null
    ): array {
        $empty = [
            'inherited' => false,
            'io_id' => null,
            'from_io_id' => $inherit['io_id'] ?? null,
            'message' => null,
        ];

        $newKey = self::normalizePetugasKey($newPetugasSampling);
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $batchIds),
            fn ($id) => $id > 0
        )));
        if ($newKey === '' || $ids === []) {
            return $empty;
        }

        // Sumber = target yang sama → tidak perlu inherit.
        if (($inherit['petugas_key'] ?? '') !== '' && $inherit['petugas_key'] === $newKey) {
            return $empty;
        }

        $target = self::findActive($tanggal, $newKey);
        if (self::rowHasAktual($target)) {
            // Tim baru sudah set IO — cukup pastikan batch ikut, jangan timpa isi.
            $merged = array_values(array_unique(array_merge(
                array_map('intval', JadwalMobilisasiService::flattenBatchIds($target->batch_ids ?? [])),
                $ids
            )));
            self::upsert(
                $tanggal,
                $newPetugasSampling,
                $merged,
                JadwalMobilisasiService::normalizePeralatanList($target->peralatan ?? []),
                $target->id_cabang !== null ? (int) $target->id_cabang : ($inherit['id_cabang'] ?? null),
                $actor,
                null,
                null
            );

            return [
                'inherited' => false,
                'io_id' => (int) $target->id,
                'from_io_id' => $inherit['io_id'] ?? null,
                'message' => 'Tim baru sudah punya aktual; batch digabung tanpa menimpa isi.',
            ];
        }

        $record = self::upsert(
            $tanggal,
            $newPetugasSampling,
            $ids,
            $inherit['peralatan'] ?? [],
            $inherit['id_cabang'] ?? null,
            $actor,
            array_key_exists('driver', $inherit) ? (string) ($inherit['driver'] ?? '') : null,
            array_key_exists('kendaraan', $inherit) ? (string) ($inherit['kendaraan'] ?? '') : null
        );

        // Tim lama sempat di-release (kode aset unlock); kunci ulang di tim baru.
        MonitoringPeralatanService::syncSedangDigunakanFromPeralatan(
            [],
            $inherit['peralatan'] ?? [],
            $actor
        );

        if (Schema::hasColumn('io_peralatan_tim', 'snapshots') && $record) {
            $snapshots = is_array($record->snapshots) ? $record->snapshots : [];
            $snapshots[] = array_merge(
                self::buildSnapshotEntry(
                    [],
                    $inherit['peralatan'] ?? [],
                    'inherit_team_transfer',
                    $actor,
                    $newPetugasSampling,
                    Carbon::now()->format('Y-m-d H:i:s')
                ),
                [
                    'from_io_id' => $inherit['io_id'] ?? null,
                    'from_petugas_sampling' => $inherit['petugas_sampling'] ?? '',
                    'inherited_driver' => $inherit['driver'] ?? null,
                    'inherited_kendaraan' => $inherit['kendaraan'] ?? null,
                ]
            );
            $record->snapshots = $snapshots;
            $record->save();
        }

        return [
            'inherited' => true,
            'io_id' => $record ? (int) $record->id : null,
            'from_io_id' => $inherit['io_id'] ?? null,
            'message' => 'IO tim lama diwariskan ke tim baru (alat/driver/kendaraan).',
        ];
    }

    /**
     * Hook SP: rekonsiliasi batch lama + baru (dan tanggal lama bila pindah hari).
     * Jika sampler diganti, IO aktual tim lama diwariskan ke tim baru (selama target belum punya aktual).
     *
     * @param  mixed  $oldBatchIds
     * @param  mixed  $newBatchIds
     * @return array{tanggal: array, tanggal_lama: array|null, inherit: array|null}
     */
    public static function reconcileAfterSamplerScheduleChange(
        string $tanggal,
        $oldBatchIds,
        $newBatchIds,
        ?string $newPetugasSampling,
        ?string $actor = null,
        ?string $tanggalLama = null
    ): array {
        $out = [
            'tanggal' => ['detached' => [], 'released' => [], 'remapped' => []],
            'tanggal_lama' => null,
            'inherit' => null,
        ];

        $oldIds = JadwalMobilisasiService::normalizeBatchIds($oldBatchIds)['ids'] ?? [];
        $newIds = JadwalMobilisasiService::normalizeBatchIds($newBatchIds)['ids'] ?? [];
        // Batch yang perlu dicek di tanggal baru: lama (masih tercatat di IO) + baru.
        $idsOnNewDate = array_values(array_unique(array_merge($oldIds, $newIds)));
        $tanggalNorm = Carbon::parse($tanggal)->format('Y-m-d');
        $tanggalLamaNorm = $tanggalLama ? Carbon::parse($tanggalLama)->format('Y-m-d') : null;
        $newKey = self::normalizePetugasKey($newPetugasSampling);

        // Ambil payload warisan SEBELUM detach/release mengosongkan row sumber.
        $source = null;
        if ($oldIds !== []) {
            $source = self::findActiveByBatches(
                ($tanggalLamaNorm && $tanggalLamaNorm !== $tanggalNorm) ? $tanggalLamaNorm : $tanggalNorm,
                $oldIds
            );
        }
        if (!$source && $idsOnNewDate !== []) {
            $source = self::findActiveByBatches($tanggalNorm, $idsOnNewDate);
        }
        $inheritPayload = self::captureInheritPayload($source);
        // Tim sama: jangan treat sebagai warisan antar-tim, tapi batch IO harus ikut id jadwal baru
        // agar tidak orphan → release (yang menghapus kode_aset).
        $sameTeamPayload = null;
        if (
            $inheritPayload
            && $newKey !== ''
            && ($inheritPayload['petugas_key'] ?? '') === $newKey
        ) {
            $sameTeamPayload = $inheritPayload;
            $inheritPayload = null;
        }

        if ($idsOnNewDate !== []) {
            $out['tanggal'] = self::reconcileBatchSamplerChange(
                $tanggal,
                $idsOnNewDate,
                $newPetugasSampling,
                $actor
            );
        }

        if ($tanggalLamaNorm && $tanggalLamaNorm !== $tanggalNorm && $oldIds !== []) {
            // Pindah tanggal: lepaskan batch lama dari IO di hari lama (sampler baru bukan pemilik hari lama).
            $out['tanggal_lama'] = self::reconcileBatchSamplerChange(
                $tanggalLamaNorm,
                $oldIds,
                null, // force detach dari siapa pun yang memegang batch lama
                $actor
            );
        }

        $targetBatchIds = $newIds !== [] ? $newIds : $oldIds;

        // Tim sama + tanggal sama: remap batch_ids ke jadwal baru, pertahankan peralatan/kode_aset/driver/kendaraan.
        if (
            $sameTeamPayload
            && $newKey !== ''
            && $targetBatchIds !== []
            && (!$tanggalLamaNorm || $tanggalLamaNorm === $tanggalNorm)
        ) {
            $record = self::upsert(
                $tanggalNorm,
                (string) $newPetugasSampling,
                $targetBatchIds,
                $sameTeamPayload['peralatan'] ?? [],
                $sameTeamPayload['id_cabang'] ?? null,
                $actor,
                array_key_exists('driver', $sameTeamPayload) ? (string) ($sameTeamPayload['driver'] ?? '') : null,
                array_key_exists('kendaraan', $sameTeamPayload) ? (string) ($sameTeamPayload['kendaraan'] ?? '') : null
            );
            // Pastikan monitoring tetap mengunci kode aset yang sama.
            MonitoringPeralatanService::syncSedangDigunakanFromPeralatan(
                [],
                $sameTeamPayload['peralatan'] ?? [],
                $actor
            );
            $out['tanggal']['remapped'][] = [
                'from_io_id' => $sameTeamPayload['io_id'] ?? null,
                'to_io_id' => $record ? (int) $record->id : null,
                'petugas_sampling' => (string) $newPetugasSampling,
                'batch_ids' => $targetBatchIds,
                'action' => 'same_team_batch_remap',
            ];
        }

        if ($inheritPayload && $newKey !== '' && $targetBatchIds !== []) {
            $out['inherit'] = self::inheritToNewTeam(
                $tanggalNorm,
                (string) $newPetugasSampling,
                $targetBatchIds,
                $inheritPayload,
                $actor
            );
            if (!empty($out['inherit']['inherited'])) {
                $out['tanggal']['remapped'][] = [
                    'from_io_id' => $out['inherit']['from_io_id'],
                    'to_io_id' => $out['inherit']['io_id'],
                    'petugas_sampling' => (string) $newPetugasSampling,
                    'batch_ids' => $targetBatchIds,
                    'action' => 'inherit_team_transfer',
                ];
            }
        }

        return $out;
    }

    /**
     * Safety net IO: detach batch yang sudah tidak match sampler jadwal aktif /
     * batch jadwal sudah nonaktif (orphan setelah re-insert SP).
     *
     * @param  mixed  $batchIds  batch yang sedang dibuka di modal IO (konteks)
     * @return array{changed: bool, detached: list<array>, released: list<array>, message: string|null}
     */
    public static function reconcileStaleOwnershipForBatches(
        string $tanggal,
        $batchIds = null,
        ?string $actor = null
    ): array {
        $empty = [
            'changed' => false,
            'detached' => [],
            'released' => [],
            'message' => null,
        ];
        if (!Schema::hasTable('io_peralatan_tim')) {
            return $empty;
        }

        $tanggalNorm = Carbon::parse($tanggal)->format('Y-m-d');
        $contextIds = JadwalMobilisasiService::normalizeBatchIds($batchIds)['ids'] ?? [];

        $rows = IoPeralatanTim::query()
            ->where('is_active', true)
            ->whereDate('tanggal', $tanggalNorm)
            ->get();

        $detached = [];
        $released = [];
        $now = Carbon::now()->format('Y-m-d H:i:s');

        // Flatten batch ids (bisa tersimpan sebagai "175637,175638" per elemen).
        $allBatchIds = [];
        foreach ($rows as $row) {
            foreach (JadwalMobilisasiService::flattenBatchIds($row->batch_ids ?? []) as $id) {
                $allBatchIds[] = (int) $id;
            }
        }
        $allBatchIds = array_values(array_unique(array_filter($allBatchIds, fn ($id) => $id > 0)));
        if ($allBatchIds === []) {
            return $empty;
        }

        // Map id jadwal aktif → nama sampler (bukan petugas_key tim).
        // Jadwal.sampler = 1 orang; io petugas_key = hash seluruh tim → jangan dibanding hash-ke-hash.
        $activeSamplerNameById = [];
        if (Schema::hasTable('jadwal')) {
            $jadwalRows = Jadwal::query()
                ->whereIn('id', $allBatchIds)
                ->where('is_active', true)
                ->get(['id', 'sampler']);
            foreach ($jadwalRows as $j) {
                $names = self::petugasNameList($j->sampler ?? '');
                $activeSamplerNameById[(int) $j->id] = $names[0] ?? '';
            }
        }

        foreach ($rows as $row) {
            $rowBatches = JadwalMobilisasiService::flattenBatchIds($row->batch_ids ?? []);
            $rowBatches = array_values(array_unique(array_filter(array_map('intval', $rowBatches), fn ($id) => $id > 0)));
            if ($rowBatches === []) {
                continue;
            }

            $stale = [];
            $teamNames = array_fill_keys(self::petugasNameList($row->petugas_sampling ?? ''), true);
            foreach ($rowBatches as $bid) {
                // Orphan: jadwal id sudah tidak aktif / tidak ada.
                if (!isset($activeSamplerNameById[$bid])) {
                    $stale[] = $bid;
                    continue;
                }
                $samplerName = $activeSamplerNameById[$bid];
                // Masih milik tim ini jika nama sampler ada di daftar petugas_sampling tim.
                if ($teamNames !== [] && $samplerName !== '' && !isset($teamNames[$samplerName])) {
                    $stale[] = $bid;
                }
            }
            $stale = array_values(array_unique($stale));
            if ($stale === []) {
                continue;
            }

            // Hanya laporkan ke UI jika stale menyentuh batch konteks modal / semua bila konteks kosong.
            $touchesContext = $contextIds === [] || array_intersect($stale, $contextIds) !== [];

            $beforePeralatan = JadwalMobilisasiService::normalizePeralatanList($row->peralatan ?? []);
            $remaining = array_values(array_diff($rowBatches, $stale));
            $action = $remaining === [] ? 'sampler_release' : 'sampler_detach';

            $snapshots = is_array($row->snapshots) ? $row->snapshots : [];
            if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                $entry = self::buildSnapshotEntry(
                    $beforePeralatan,
                    $remaining === [] ? [] : $beforePeralatan,
                    $action,
                    $actor,
                    (string) ($row->petugas_sampling ?? ''),
                    $now
                );
                $entry['batch_ids_removed'] = $stale;
                $entry['batch_ids_remaining'] = $remaining;
                $entry['reason'] = 'stale_ownership';
                $snapshots[] = $entry;
            }

            if ($remaining === []) {
                // Batch jadwal di-reinsert (id baru) tapi sampler masih anggota tim yang sama:
                // remap ke batch konteks modal — jangan release agar driver/kendaraan aktual tetap hidup.
                $contextOwned = $contextIds !== [];
                foreach ($contextIds as $cid) {
                    $samplerName = $activeSamplerNameById[$cid] ?? '';
                    if ($samplerName === '' || ($teamNames !== [] && !isset($teamNames[$samplerName]))) {
                        $contextOwned = false;
                        break;
                    }
                }

                if ($contextOwned) {
                    if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                        $snapshots[count($snapshots) - 1]['reason'] = 'stale_ownership_remap';
                        $snapshots[count($snapshots) - 1]['batch_ids_remapped_to'] = $contextIds;
                    }
                    $row->batch_ids = array_values($contextIds);
                    $row->updated_by = $actor;
                    $row->updated_at = $now;
                    if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                        $row->snapshots = $snapshots;
                    }
                    $row->save();
                    if ($touchesContext) {
                        $detached[] = [
                            'io_id' => (int) $row->id,
                            'petugas_sampling' => (string) ($row->petugas_sampling ?? ''),
                            'batch_ids_removed' => $stale,
                            'batch_ids_remaining' => $contextIds,
                            'remapped' => true,
                        ];
                    }
                } else {
                    $row->batch_ids = [];
                    $row->peralatan = [];
                    $row->is_active = false;
                    $row->updated_by = $actor;
                    $row->updated_at = $now;
                    if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                        $row->snapshots = $snapshots;
                    }
                    $row->save();
                    MonitoringPeralatanService::syncSedangDigunakanFromPeralatan(
                        $beforePeralatan,
                        [],
                        $actor
                    );
                    if ($touchesContext) {
                        $released[] = [
                            'io_id' => (int) $row->id,
                            'petugas_sampling' => (string) ($row->petugas_sampling ?? ''),
                            'batch_ids_removed' => $stale,
                        ];
                    }
                }
            } else {
                $row->batch_ids = $remaining;
                $row->updated_by = $actor;
                $row->updated_at = $now;
                if (Schema::hasColumn('io_peralatan_tim', 'snapshots')) {
                    $row->snapshots = $snapshots;
                }
                $row->save();
                if ($touchesContext) {
                    $detached[] = [
                        'io_id' => (int) $row->id,
                        'petugas_sampling' => (string) ($row->petugas_sampling ?? ''),
                        'batch_ids_removed' => $stale,
                        'batch_ids_remaining' => $remaining,
                    ];
                }
            }
        }

        $changed = $detached !== [] || $released !== [];
        $message = null;
        if ($changed) {
            $message = 'Alat sempat tercatat di tim lama dan sudah dilepas otomatis. Silakan pilih ulang.';
        }

        return [
            'changed' => $changed,
            'detached' => $detached,
            'released' => $released,
            'message' => $message,
        ];
    }
}
