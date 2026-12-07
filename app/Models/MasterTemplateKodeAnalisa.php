<?php

namespace App\Models;

class MasterTemplateKodeAnalisa extends Sector
{
    
    public const STATUS_ACTIVE = 1;
    public const STATUS_DELETED = 0;

    protected $table = 'master_template_kode_analisa';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $fillable = [
        'kode_analisa',
        'nama_kategori',
        'nama_parameter',
        'keterangan',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
        'deleted_by',
        'deleted_at',
    ];

    protected $casts = [
        'nama_parameter' => 'array',
        'is_active' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->whereNull('deleted_at');
    }

    /**
     * @return array<int, string> list of "id;nama"
     */
    public function parameterEntries(): array
    {
        $raw = $this->nama_parameter;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }
        if (is_array($raw)) {
            return $raw;
        }
        return [];
    }

    public function matchesParameterId(int $idParameter): bool
    {
        foreach ($this->parameterEntries() as $entry) {
            $parts = explode(';', (string) $entry, 2);
            if ((int) ($parts[0] ?? 0) === $idParameter) {
                return true;
            }
        }
        return false;
    }
}
