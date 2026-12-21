<?php

namespace App\Services;

use App\Models\OrderDetail;
use Illuminate\Support\Facades\DB;

class TqcApprovalService
{
    /**
     * Ambil data approval TQC aktif terbaru berdasarkan nomor LHP.
     */
    public static function getActiveByNoLhp(?string $noLhp)
    {
        $noLhp = trim((string) $noLhp);
        if ($noLhp === '') {
            return null;
        }

        return DB::table('tqc_approval')
            ->where('no_lhp', $noLhp)
            ->where('is_active', 1)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Resolve data approval TQC untuk modal Draft LHP.
     * Prioritas nomor LHP: $lhpHeader->no_lhp -> $cfr -> lookup OrderDetail.cfr via $noSampel.
     *
     * @param  object|null  $lhpHeader
     * @param  string|null  $cfr
     * @param  string|null  $noSampel
     */
    public static function resolveForDraft($lhpHeader = null, ?string $cfr = null, ?string $noSampel = null)
    {
        $noLhp = ($lhpHeader && !empty($lhpHeader->no_lhp))
            ? $lhpHeader->no_lhp
            : $cfr;

        if (empty($noLhp) && !empty($noSampel)) {
            $noLhp = OrderDetail::where('no_sampel', $noSampel)
                ->where('is_active', true)
                ->value('cfr');
        }

        return self::getActiveByNoLhp($noLhp);
    }

    /**
     * Rincian "Butuh Perhatian Khusus" untuk satu LHP: info TQC + daftar sampel/parameter yang melebihi baku mutu.
     */
    public static function getPerhatianKhusus(?string $noLhp): ?array
    {
        $tqc = self::getActiveByNoLhp($noLhp);
        if (!$tqc) {
            return null;
        }

        $orderDetails = OrderDetail::where('cfr', $tqc->no_lhp)
            ->where('is_active', true)
            ->get(['no_sampel', 'nama_perusahaan', 'keterangan_1']);

        $pelanggaran = json_decode((string) $tqc->detail_pelanggaran, true);
        $pelanggaran = is_array($pelanggaran) ? array_values(array_filter($pelanggaran, 'is_array')) : [];

        $regulasiIds = collect($pelanggaran)
            ->filter(fn($p) => empty($p['nama_regulasi']) && !empty($p['id_regulasi']))
            ->pluck('id_regulasi')->unique()->values();
        $regulasiMap = $regulasiIds->isEmpty()
            ? collect()
            : DB::table('master_regulasi')->whereIn('id', $regulasiIds->all())->pluck('peraturan', 'id');

        $lokasiMap = $orderDetails->pluck('keterangan_1', 'no_sampel');

        $items = array_map(function ($p) use ($lokasiMap, $regulasiMap) {
            $noSampel = $p['no_sampel'] ?? null;
            return [
                'no_sampel' => $noSampel,
                'lokasi' => $p['lokasi'] ?? ($noSampel ? $lokasiMap->get($noSampel) : null),
                'parameter' => $p['parameter'] ?? null,
                'hasil_uji' => $p['hasil_uji'] ?? null,
                'satuan' => $p['satuan'] ?? null,
                'baku_mutu' => $p['baku_mutu'] ?? null,
                'regulasi' => $p['nama_regulasi'] ?? ($regulasiMap->get($p['id_regulasi'] ?? null)),
            ];
        }, $pelanggaran);

        return [
            'no_lhp' => $tqc->no_lhp,
            'nama_perusahaan' => optional($orderDetails->first())->nama_perusahaan,
            'is_melebihi_baku_mutu' => (int) $tqc->is_melebihi_baku_mutu,
            'keterangan' => $tqc->keterangan,
            'approved_by' => $tqc->approved_by,
            'approved_at' => $tqc->approved_at,
            'items' => $items,
        ];
    }

    /**
     * Versi query builder dari attachToCollection untuk list Draft LHP yang memakai Datatables server-side.
     * Menambah kolom is_melebihi_baku_mutu, tqc_keterangan, tqc_approved_by, dan tqc_approved_at.
     */
    public static function selectForDraftQuery($query, string $cfrColumn = 'order_detail.cfr')
    {
        $columns = [
            'is_melebihi_baku_mutu' => 'is_melebihi_baku_mutu',
            'keterangan' => 'tqc_keterangan',
            'approved_by' => 'tqc_approved_by',
            'approved_at' => 'tqc_approved_at',
        ];

        // Harus '*' (bukan 'order_detail.*'): Yajra memakai kolom select pertama untuk sorting kolom tanpa `data`
        // dan hanya fallback ke `id` bila nilainya '*'.
        $query->select('*');
        foreach ($columns as $column => $alias) {
            $query->selectSub(function ($q) use ($column, $cfrColumn) {
                $q->from('tqc_approval')->select($column)
                    ->whereColumn('tqc_approval.no_lhp', $cfrColumn)
                    ->where('tqc_approval.is_active', 1)
                    ->orderByDesc('tqc_approval.id')->limit(1);
            }, $alias);
        }

        return $query;
    }

    /**
     * Tempelkan status baku mutu TQC aktif ke setiap item list Draft LHP (satu query untuk semua baris).
     * Menambah atribut is_melebihi_baku_mutu (0/1), tqc_keterangan, tqc_approved_by, dan tqc_approved_at.
     *
     * @param  \Illuminate\Support\Collection  $collection
     */
    public static function attachToCollection($collection, string $key = 'cfr')
    {
        $noLhps = $collection->pluck($key)->filter()->unique()->values();

        $map = $noLhps->isEmpty()
            ? collect()
            : DB::table('tqc_approval')
                ->whereIn('no_lhp', $noLhps->all())
                ->where('is_active', 1)
                ->orderByDesc('id')
                ->get(['no_lhp', 'is_melebihi_baku_mutu', 'keterangan', 'approved_by', 'approved_at'])
                ->unique('no_lhp')
                ->keyBy('no_lhp');

        return $collection->map(function ($item) use ($map, $key) {
            $tqc = $map->get($item->{$key});
            $item->is_melebihi_baku_mutu = $tqc ? (int) $tqc->is_melebihi_baku_mutu : 0;
            $item->tqc_keterangan = $tqc->keterangan ?? null;
            $item->tqc_approved_by = $tqc->approved_by ?? null;
            $item->tqc_approved_at = $tqc->approved_at ?? null;
            return $item;
        });
    }
}
