<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * Shared column filters for Draft/LHP DataTables (date + sub kategori).
 */
class DraftLhpDatatableFilterService
{
    /**
     * Query-based DataTables filters + flat addColumn fields.
     *
     * @param  mixed  $datatables  Yajra DataTable instance
     * @param  string|null  $lhpsRelation  e.g. lhps_air, lhps_kebisingan (null = skip nested date filters)
     * @param  string  $tanggalLhpColumn  column name on LHP header for tanggal LHP
     * @param  string  $updatedAtColumn   column name on LHP header used as "Updated At" (often created_at)
     */
    public static function apply(
        $datatables,
        ?string $lhpsRelation = null,
        string $tanggalLhpColumn = 'tanggal_lhp',
        string $updatedAtColumn = 'created_at'
    ) {
        $datatables
            ->filterColumn('tanggal_sampling', DateColumnFilterService::datatablesFilter('order_detail.tanggal_sampling'))
            ->filterColumn('tanggal_terima', DateColumnFilterService::datatablesFilter('order_detail.tanggal_terima'))
            ->filterColumn('sub_kategori', function ($query, $keyword) {
                $keyword = trim((string) $keyword);
                if ($keyword === '') {
                    return;
                }
                $query->where(function ($q) use ($keyword) {
                    $q->where('kategori_3', $keyword)
                        ->orWhere('kategori_3', 'like', '%' . $keyword . '%');
                });
            })
            ->addColumn('sub_kategori', function ($item) {
                return $item->kategori_3 ?? null;
            });

        if ($lhpsRelation) {
            $datatables
                ->filterColumn('tanggal_lhp', function ($query, $keyword) use ($lhpsRelation, $tanggalLhpColumn) {
                    $keyword = trim((string) $keyword);
                    if ($keyword === '') {
                        return;
                    }
                    $query->whereHas($lhpsRelation, function ($q) use ($keyword, $tanggalLhpColumn) {
                        DateColumnFilterService::apply($q, $tanggalLhpColumn, $keyword);
                    });
                })
                ->filterColumn('updated_at', function ($query, $keyword) use ($lhpsRelation, $updatedAtColumn) {
                    $keyword = trim((string) $keyword);
                    if ($keyword === '') {
                        return;
                    }
                    $query->whereHas($lhpsRelation, function ($q) use ($keyword, $updatedAtColumn) {
                        DateColumnFilterService::apply($q, $updatedAtColumn, $keyword);
                    });
                })
                ->addColumn('tanggal_lhp', function ($item) use ($lhpsRelation, $tanggalLhpColumn) {
                    $rel = $item->{$lhpsRelation} ?? null;
                    return $rel->{$tanggalLhpColumn} ?? null;
                })
                ->addColumn('updated_at', function ($item) use ($lhpsRelation, $updatedAtColumn) {
                    $rel = $item->{$lhpsRelation} ?? null;
                    return $rel->{$updatedAtColumn} ?? null;
                });
        }

        return $datatables;
    }

    /**
     * Flatten searchable fields on a collection before Datatables::of($collection).
     * Needed so column search (YYYY-MM / YYYY-MM-DD / id-nama) hits the right attributes.
     */
    public static function flattenCollection(
        Collection $rows,
        $lhpsRelation = null,
        string $tanggalLhpColumn = 'tanggal_lhp',
        string $updatedAtColumn = 'created_at'
    ): Collection {
        // Align keywords with Yajra collection escape (see syncSearchKeywordsWithHtmlEscape).
        self::syncSearchKeywordsWithHtmlEscape();

        // $lhpsRelation may be a string, or an array of candidate relations
        // (first non-null loaded relation wins) for multi-category controllers.
        $relations = array_values(array_filter((array) $lhpsRelation));

        return $rows->map(function ($item) use ($relations, $tanggalLhpColumn, $updatedAtColumn) {
            $item->setAttribute('sub_kategori', $item->kategori_3 ?? null);

            // Aggregated queries alias tanggal_sampling as tanggal_tugas.
            $attrs = $item->getAttributes();
            if (!array_key_exists('tanggal_sampling', $attrs) && array_key_exists('tanggal_tugas', $attrs)) {
                $item->setAttribute('tanggal_sampling', $attrs['tanggal_tugas']);
            }

            if (!empty($relations)) {
                $rel = null;
                foreach ($relations as $relation) {
                    $candidate = $item->{$relation} ?? null;
                    if ($candidate) {
                        $rel = $candidate;
                        break;
                    }
                }
                $item->setAttribute('tanggal_lhp', $rel->{$tanggalLhpColumn} ?? null);
                $item->setAttribute('updated_at', $rel->{$updatedAtColumn} ?? null);
            }

            return $item;
        });
    }

    /**
     * Yajra CollectionDataTable escapes every cell (config escape=*) BEFORE columnSearch.
     * So keyword "Lengan & Tangan" never matches escaped value "Lengan &amp; Tangan".
     * Parentheses in names also break default regex search. Normalize request keywords
     * to match escaped cells and force plain substring search.
     */
    public static function syncSearchKeywordsWithHtmlEscape(): void
    {
        $request = request();

        $columns = $request->input('columns');
        if (is_array($columns)) {
            foreach ($columns as $i => $col) {
                if (!is_array($col)) {
                    continue;
                }
                $keyword = $col['search']['value'] ?? null;
                if ($keyword === null || $keyword === '') {
                    continue;
                }
                $columns[$i]['search']['value'] = e((string) $keyword);
                $columns[$i]['search']['regex'] = 'false';
            }
            $request->merge(['columns' => $columns]);
        }

        $search = $request->input('search');
        if (is_array($search) && isset($search['value']) && $search['value'] !== '' && $search['value'] !== null) {
            $search['value'] = e((string) $search['value']);
            $search['regex'] = 'false';
            $request->merge(['search' => $search]);
        }
    }
}
