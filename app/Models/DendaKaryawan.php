<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Sector;

class DendaKaryawan extends Sector{
    protected $table = 'denda_karyawan';
    protected $guard = [];

    
    protected $fillable = [
        'karyawan',
        'nik_karyawan',
        'id_karyawan',
        'kode_denda',
        'total_denda',
        'tenor',
        'bulan_mulai_pemotongan',
        'nominal_potongan',
        'keterangan',
        'source_type',
        'source_id',
        'surat_ganti_rugi_id',
        'sisa_tenor',
        'sisa_denda',
        'riwayat_perubahan_sisa',
        'status',
        'created_at',
        'created_by',
        'updated_at',
        'updated_by',
        'deleted_at',
        'deleted_by',
        'is_active',
    ];

    public $timestamps = false;

    public function masterKaryawan()
    {
        return $this->belongsTo(MasterKaryawan::class, 'id_karyawan', 'id');
    }
}
