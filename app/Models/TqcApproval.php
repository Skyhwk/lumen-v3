<?php

namespace App\Models;

use App\Models\Sector;
use Carbon\Carbon;

class TqcApproval extends Sector
{
    protected $table = 'tqc_approval';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'is_melebihi_baku_mutu' => 'boolean',
        'is_active' => 'boolean',
        'detail_pelanggaran' => 'array',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    public const MENU_AIR = 'TQC Air';
    public const MENU_ULK = 'TQC Udara Lingkungan Kerja';
    public const MENU_ULH = 'TQC Udara Lingkungan Hidup';
    public const MENU_EMISI_STB = 'TQC Emisi Sumber Tidak Bergerak';
    public const MENU_EMISI_ISO = 'TQC Emisi Isokinetik';

    public const MENU_KEBISINGAN = 'TQC Kebisingan';
    public const MENU_KEBISINGAN_PERSONAL = 'TQC Kebisingan Personal';
    public const MENU_PENCAHAYAAN = 'TQC Pencahayaan';
    public const MENU_GETARAN = 'TQC Getaran';
    public const MENU_GETARAN_PERSONAL = 'TQC Getaran Personal';
    public const MENU_IKLIM_KERJA = 'TQC Iklim Kerja';
    public const MENU_MEDAN_MAGNET = 'TQC Medan Magnet';
    public const MENU_GELOMBANG_MIKRO = 'TQC Gelombang Mikro';
    public const MENU_SINAR_UV = 'TQC Sinar UV';
    public const MENU_EMISI_KENDARAAN = 'TQC Emisi Kendaraan';

    public const KATEGORI_2_UDARA = '4-Udara';
    public const KATEGORI_2_EMISI = '5-Emisi';
    public const KATEGORI_3_ULK = '27-Udara Lingkungan Kerja';
    public const KATEGORI_3_ULH = '11-Udara Ambient';
    public const KATEGORI_3_EMISI_STB = '34-Emisi Sumber Tidak Bergerak';
    public const KATEGORI_3_EMISI_ISO = '119-Emisi Isokinetik';
    public const KATEGORI_3_PENCAHAYAAN = '28-Pencahayaan';
    public const KATEGORI_3_IKLIM = '21-Iklim Kerja';
    public const KATEGORI_3_KEBISINGAN_PERSONAL = '23-Kebisingan';

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->where('active_flag', 1);
    }

    public function scopeForMenu($query, string $menu)
    {
        return $query->where('menu', $menu);
    }

    public function scopeForNoLhp($query, string $noLhp)
    {
        return $query->where('no_lhp', $noLhp);
    }

    /**
     * Nonaktifkan seluruh approval aktif untuk no_lhp + menu.
     * Isi rejected_by/rejected_at hanya bila dinonaktifkan lewat proses reject.
     */
    public static function deactivateActive(string $noLhp, string $menu, ?string $rejectedBy = null): int
    {
        $payload = [
            'is_active' => false,
            'active_flag' => null,
        ];

        if ($rejectedBy !== null && $rejectedBy !== '') {
            $payload['rejected_by'] = $rejectedBy;
            $payload['rejected_at'] = Carbon::now();
        }

        return static::query()
            ->where('no_lhp', $noLhp)
            ->where('menu', $menu)
            ->where('is_active', true)
            ->update($payload);
    }
}
