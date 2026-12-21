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
}
