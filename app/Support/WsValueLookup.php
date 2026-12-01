<?php

namespace App\Support;

use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Baca ws_value: utamakan ws_value_udara, fallback ws_value_lingkungan.
 * Tulis hanya ke ws_value_udara (persist).
 */
class WsValueLookup
{
    /**
     * @param  array<string, mixed>  $criteria
     * @return WsValueUdara|WsValueLingkungan|null
     */
    public static function first(array $criteria)
    {
        $udara = self::queryUdara($criteria)->orderByDesc('id')->first();
        if ($udara) {
            return $udara;
        }

        return self::queryLingkungan($criteria)->orderByDesc('id')->first();
    }

    /**
     * @param  Collection|array  $lingkunganHeaderIds
     * @return Collection
     */
    public static function mapByLingkunganHeaderIds($lingkunganHeaderIds, bool $activeOnly = true)
    {
        $ids = collect($lingkunganHeaderIds)->filter()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $udaraQuery = WsValueUdara::query()->whereIn('id_lingkungan_header', $ids);
        if ($activeOnly) {
            $udaraQuery->where('is_active', true);
        }

        $map = $udaraQuery->orderByDesc('id')->get()->unique('id_lingkungan_header')->keyBy('id_lingkungan_header');

        $missing = $ids->diff($map->keys());
        if ($missing->isNotEmpty()) {
            $lingQuery = WsValueLingkungan::query()->whereIn('lingkungan_header_id', $missing);
            if ($activeOnly) {
                $lingQuery->where('is_active', true);
            }
            foreach ($lingQuery->orderByDesc('id')->get()->unique('lingkungan_header_id') as $row) {
                $map[$row->lingkungan_header_id] = $row;
            }
        }

        return $map;
    }

    /**
     * Nonaktifkan baris di udara dan (jika ada) di tabel lingkungan untuk kriteria yang sama.
     *
     * @param  array<string, mixed>  $criteria
     */
    public static function deactivate(array $criteria): void
    {
        self::queryUdara($criteria)->update(['is_active' => false]);
        if (\Illuminate\Support\Facades\Schema::hasTable('ws_value_lingkungan')) {
            self::queryLingkungan($criteria)->update(['is_active' => false]);
        }
    }

    public static function persist(Model $row): bool
    {
        if ($row instanceof WsValueUdara) {
            return $row->save();
        }

        $attrs = $row->getAttributes();
        $search = WsLingkunganUdaraColumnMap::searchKeysFromRow($attrs);
        $mapped = WsLingkunganUdaraColumnMap::normalizeRowForUdaraTable($attrs);

        if ($search !== []) {
            WsValueUdara::updateOrCreate($search, $mapped);

            return true;
        }

        WsValueUdara::create($mapped);

        return true;
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    private static function queryUdara(array $criteria)
    {
        $query = WsValueUdara::query();
        self::applyCriteria($query, $criteria, true);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    private static function queryLingkungan(array $criteria)
    {
        $query = WsValueLingkungan::query();
        self::applyCriteria($query, $criteria, false);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $criteria
     */
    private static function applyCriteria($query, array $criteria, bool $forUdara): void
    {
        $flip = array_flip(WsLingkunganUdaraColumnMap::RELATION_MAP);
        $applied = [];

        foreach ($criteria as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if ($forUdara) {
                $column = WsLingkunganUdaraColumnMap::lingkunganColumnToUdara($key) ?? $key;
            } else {
                $column = $flip[$key] ?? $key;
                if (isset(WsLingkunganUdaraColumnMap::RELATION_MAP[$key])) {
                    $column = $key;
                }
            }

            if (isset($applied[$column])) {
                continue;
            }

            $query->where($column, $value);
            $applied[$column] = true;
        }
    }
}