<?php

namespace App\Models;

class MasterTemplateKodeAnalisa extends Sector
{
    protected $table = 'master_template_kode_analisa';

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

    public $timestamps = false;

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
