<?php

namespace App\Services;

use App\Models\DebuPersonalHeader;
use App\Models\DustFallHeader;
use App\Models\LingkunganHeader;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Yajra\DataTables\QueryDataTable;

class GravimetriUdaraIndex
{
    public const SOURCES = [
        'lingkungan' => LingkunganHeader::class,
        'dustfall' => DustFallHeader::class,
        'debu_personal' => DebuPersonalHeader::class,
    ];

    public static function make(Request $request): JsonResponse
    {
        $year = WorksheetUdaraIndex::year($request);
        $union = null;

        foreach (self::SOURCES as $source => $modelClass) {
            $model = new $modelClass();
            $base = $model->newQuery()
                ->where('is_active', true)
                ->where('template_stp', $request->template_stp)
                ->where('created_at', '>=', "$year-01-01")
                ->where('created_at', '<', ($year + 1) . '-01-01');

            $relation = Relation::noConstraints(fn () => $model->order_detail());
            $detail = $relation->getRelationExistenceQuery($relation->getQuery(), $base, [])
                ->orderBy('order_detail.id')
                ->limit(1);
            $code = $model->matchingDataKodeAnalisa()
                ->selectRaw("CONCAT(TRIM(kode_analisa), ' - ', TRIM(no_urut))");

            $rows = $base->select('id', 'no_sampel', 'parameter', 'tanggal_terima', 'created_at', 'created_by', 'approved_at', 'approved_by', 'is_approved')
                ->selectRaw('? as worksheet_source', [$source])
                ->selectSub((clone $detail)->select('order_detail.tanggal_terima'), 'receipt_filter_date')
                ->selectSub((clone $detail)->select('order_detail.tanggal_sampling'), 'tanggal_sampling')
                ->selectSub((clone $detail)->select('order_detail.kategori_3'), 'kategori_3')
                ->selectRaw('COALESCE((' . $code->toSql() . '), ?) as kode_analisa', array_merge($code->getBindings(), ['N/A']))
                ->toBase();

            $union = $union === null ? $rows : $union->unionAll($rows);
        }

        $base = $union->getConnection()->query()->fromSub($union, 'worksheet_rows');
        $query = (clone $base)->select('worksheet_rows.*')->where('is_approved', $request->approve);
        if (!$request->input('order')) {
            $query->orderByDesc('created_at')->orderBy('worksheet_source')->orderByDesc('id');
        }

        $table = new class($query) extends QueryDataTable {
            public function results()
            {
                // Load details only for the rows selected by server-side pagination.
                $rows = parent::results();
                $detailsBySource = $rows->groupBy('worksheet_source')->map(function ($group, $source) {
                    $model = GravimetriUdaraIndex::SOURCES[$source];
                    return $model::with('order_detail', 'ws_udara', 'ws_value')
                        ->whereKey($group->pluck('id')->all())
                        ->get()
                        ->keyBy('id');
                });

                return $rows->map(function ($row) use ($detailsBySource) {
                    $detail = $detailsBySource[$row->worksheet_source]->get($row->id);
                    if ($detail === null) {
                        return $row;
                    }

                    $detail->setAttribute('worksheet_source', $row->worksheet_source);
                    $detail->setAttribute('kode_analisa', $row->kode_analisa);
                    return $detail;
                });
            }
        };

        $table->orderColumn('created_at', 'created_at $1, worksheet_source asc, id desc')
            ->orderColumn('tanggal_terima', 'tanggal_terima $1, worksheet_source asc, id desc')
            ->orderColumn('kategori_3', 'kategori_3 $1')
            ->filterColumn('kategori_3', function ($query, $keyword) {
                $query->where('kategori_3', 'like', "%{$keyword}%");
            })
            ->filterColumn('tanggal_terima', function ($query, $keyword) {
                WorksheetUdaraIndex::filterDate($query, 'receipt_filter_date', $keyword);
            })
            ->filterColumn('tanggal_sampling', function ($query, $keyword) {
                WorksheetUdaraIndex::filterDate($query, 'tanggal_sampling', $keyword);
            })
            ->filterColumn('created_at', function ($query, $keyword) {
                WorksheetUdaraIndex::filterDate($query, 'created_at', $keyword);
            })
            ->filterColumn('approved_at', function ($query, $keyword) {
                WorksheetUdaraIndex::filterDate($query, 'approved_at', $keyword);
            })
            ->addColumn('tanggal_terima', function ($item) {
                return $item->order_detail->tanggal_terima ?? $item->tanggal_terima ?? '-';
            })
            ->addColumn('kategori_3', function ($item) {
                return $item->order_detail->kategori_3 ?? $item->kategori_3 ?? '-';
            })
            ->editColumn('inputan_analis', function ($item) {
                return $item instanceof DustFallHeader && $item->inputan_analis
                    ? json_decode($item->inputan_analis, true)
                    : null;
            })
            ->removeColumn('receipt_filter_date');
        WorksheetUdaraIndex::formatShifts($table);

        if ($request->boolean('include_tab_counts')) {
            $table->with('tab_counts', ['pending' => (clone $base)->where('is_approved', false)->count()]);
        }

        return $table->make(true);
    }
}
