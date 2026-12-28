<?php

namespace App\Models;

use Carbon\Carbon;
use App\Models\Sector;

class PengaturanHariKerjaAbsensi extends Sector
{
    protected $table = 'pengaturan_hari_kerja_absensi';

    const POLA_SENIN_JUMAT = 'senin_jumat';
    const POLA_SENIN_SABTU = 'senin_sabtu';
    const POLA_SHIFT = 'shift';

    const POLA_LABELS = [
        self::POLA_SENIN_JUMAT => 'Senin–Jumat',
        self::POLA_SENIN_SABTU => 'Senin–Sabtu',
        self::POLA_SHIFT => 'Berdasarkan Shift',
    ];

    const STATUS_MENDATANG = 'Mendatang';
    const STATUS_BERLAKU = 'Berlaku';
    const STATUS_BERAKHIR = 'Berakhir';
    const STATUS_DIBATALKAN = 'Dibatalkan';

    protected $fillable = [
        'id_divisi',
        'id_jabatan',
        'pola_hari_kerja',
        'berlaku_mulai',
        'berlaku_sampai',
        'keterangan',
        'id_pengaturan_sebelumnya',
        'periode_sebelumnya',
        'is_active',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
        'deleted_by',
        'deleted_at',
    ];

    protected $casts = [
        'berlaku_mulai' => 'date:Y-m-d',
        'berlaku_sampai' => 'date:Y-m-d',
        'is_active' => 'boolean',
        'periode_sebelumnya' => 'array',
    ];

    protected $appends = ['status', 'pola_hari_kerja_label'];

    public $timestamps = false;

    public function jabatan()
    {
        return $this->belongsTo(MasterJabatan::class, 'id_jabatan');
    }

    public function divisi()
    {
        return $this->belongsTo(MasterDivisi::class, 'id_divisi');
    }

    public function pengaturanSebelumnya()
    {
        return $this->belongsTo(self::class, 'id_pengaturan_sebelumnya');
    }

    public function pengaturanPengganti()
    {
        return $this->hasOne(self::class, 'id_pengaturan_sebelumnya')->where('is_active', 1);
    }

    public function scopeActive($query)
    {
        return $query->where($this->getTable() . '.is_active', 1);
    }

    /**
     * Pengaturan yang berlaku pada bulan tertentu (default: bulan berjalan).
     */
    public function scopeBerlakuPada($query, $tanggal = null)
    {
        $bulan = self::awalBulan($tanggal ?: Carbon::now())->toDateString();

        return $query->where('berlaku_mulai', '<=', $bulan)
            ->where(function ($q) use ($bulan) {
                $q->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $bulan);
            });
    }

    /**
     * Pengaturan aktif milik jabatan yang periodenya bertumpang tindih dengan [mulai, sampai].
     * $sampai NULL berarti berlaku seterusnya.
     */
    public function scopeTumpangTindih($query, $idJabatan, $mulai, $sampai = null, $kecualiId = null)
    {
        $mulai = self::awalBulan($mulai)->toDateString();
        $sampai = $sampai ? self::awalBulan($sampai)->toDateString() : null;

        $query->active()
            ->whereIn('id_jabatan', (array) $idJabatan)
            ->where(function ($q) use ($mulai) {
                $q->whereNull('berlaku_sampai')->orWhere('berlaku_sampai', '>=', $mulai);
            });

        if ($sampai) {
            $query->where('berlaku_mulai', '<=', $sampai);
        }

        if ($kecualiId) {
            $query->whereNotIn('id', (array) $kecualiId);
        }

        return $query;
    }

    public function getStatusAttribute()
    {
        if (!$this->is_active) {
            return self::STATUS_DIBATALKAN;
        }

        $bulanIni = self::awalBulan(Carbon::now());

        if ($this->berlaku_mulai && $this->berlaku_mulai->gt($bulanIni)) {
            return self::STATUS_MENDATANG;
        }

        if ($this->berlaku_sampai && $this->berlaku_sampai->lt($bulanIni)) {
            return self::STATUS_BERAKHIR;
        }

        return self::STATUS_BERLAKU;
    }

    public function getPolaHariKerjaLabelAttribute()
    {
        return self::POLA_LABELS[$this->pola_hari_kerja] ?? $this->pola_hari_kerja;
    }

    /**
     * Normalisasi input bulan ('2026-01', '2026-01-15', Carbon) menjadi tanggal 1 bulan tersebut.
     */
    public static function awalBulan($tanggal)
    {
        if ($tanggal instanceof Carbon) {
            return $tanggal->copy()->startOfMonth()->startOfDay();
        }

        $tanggal = trim((string) $tanggal);
        if (preg_match('/^\d{4}-\d{2}$/', $tanggal)) {
            $tanggal .= '-01';
        }

        return Carbon::parse($tanggal)->startOfMonth()->startOfDay();
    }
}
