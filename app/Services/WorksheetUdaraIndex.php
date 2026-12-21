<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Yajra\Datatables\Datatables;

class WorksheetUdaraIndex
{
    public static function make(Request $request, Builder $base, $approved, ?callable $decorate = null): JsonResponse
    {
        $worksheet = $base->getModel();
        $headerTable = $worksheet->getTable();
        $missingKodeAnalisa = 'N/A';
        $kodeAnalisa = $worksheet->matchingDataKodeAnalisa()
            ->selectRaw("CONCAT(TRIM(kode_analisa), ' - ', TRIM(no_urut))");
        $kodeAnalisaSql = 'COALESCE((' . $kodeAnalisa->toSql() . '), ?)';
        $kodeAnalisaBindings = array_merge($kodeAnalisa->getBindings(), [$missingKodeAnalisa]);

        $year = self::year($request);
        $base->where("$headerTable.created_at", '>=', "$year-01-01")
            ->where("$headerTable.created_at", '<', ($year + 1) . '-01-01');

        $data = (clone $base)->with('ws_value', 'order_detail')
            ->where("$headerTable.is_approved", $approved)
            ->select("$headerTable.*")
            ->withDataKodeAnalisa();

        $orderDetailRelation = Relation::noConstraints(fn () => $worksheet->order_detail());
        $orderDetail = $orderDetailRelation
            ->getRelationExistenceQuery($orderDetailRelation->getQuery(), $data, [])
            ->orderBy('order_detail.id')
            ->limit(1);
        if (!$request->input('order')) {
            $data->orderByDesc("$headerTable.created_at");
        }
        $wsValueRelation = Relation::noConstraints(fn () => $worksheet->ws_value());
        $wsValue = $wsValueRelation
            ->getRelationExistenceQuery($wsValueRelation->getQuery(), $data, [])
            ->orderBy($wsValueRelation->getRelated()->getQualifiedKeyName())
            ->limit(1);

        $table = Datatables::of($data)
            ->addColumn('kode_analisa', function ($item) use ($missingKodeAnalisa) {
                return $item->dataKodeAnalisa->kode_lengkap ?? $missingKodeAnalisa;
            })
            ->removeColumn('data_kode_analisa_id', 'data_kode_analisa')

            ->filterColumn('kode_analisa', function ($query, $keyword) use ($kodeAnalisaSql, $kodeAnalisaBindings) {
                $query->whereRaw(
                    $kodeAnalisaSql . ' like ?',
                    array_merge($kodeAnalisaBindings, ["%{$keyword}%"])
                );
            })

            ->orderColumn('kode_analisa', $kodeAnalisaSql . ' $1', $kodeAnalisaBindings)

            ->addColumn('tanggal_terima', function ($item) {
                return $item->order_detail->tanggal_terima ?? '-';
            })

            ->addColumn('kategori_3', function ($item) {
                return $item->order_detail->kategori_3 ?? '-';
            })

            ->filterColumn('tanggal_terima', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    self::filterDate($query, 'order_detail.tanggal_terima', $keyword);
                });
            })

            ->filterColumn('tanggal_sampling', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    self::filterDate($query, 'order_detail.tanggal_sampling', $keyword);
                });
            })

            ->filterColumn('created_at', function ($query, $keyword) use ($headerTable) {
                self::filterDate($query, "$headerTable.created_at", $keyword);
            })

            ->filterColumn('approved_at', function ($query, $keyword) use ($headerTable) {
                self::filterDate($query, "$headerTable.approved_at", $keyword);
            })

            ->orderColumn('tanggal_terima', $headerTable . '.tanggal_terima $1')

            ->orderColumn('tanggal_sampling', function ($query, $direction) use ($orderDetail) {
                $query->orderBy((clone $orderDetail)->select('order_detail.tanggal_sampling'), $direction);
            })

            ->orderColumn('kategori_3', function ($query, $direction) use ($orderDetail) {
                $query->orderBy((clone $orderDetail)->select('order_detail.kategori_3'), $direction);
            })

            ->orderColumn('hasil', function ($query, $direction) use ($wsValue) {
                $query->orderBy((clone $wsValue)->select($wsValue->qualifyColumn('hasil')), $direction);
            })

            ->filterColumn('kategori_3', function ($query, $keyword) {
                $query->whereHas('order_detail', function ($query) use ($keyword) {
                    $query->where('kategori_3', 'like', "%{$keyword}%");
                });
            })

            ->filterColumn('hasil', function ($query, $keyword) {
                $query->whereHas('ws_value', function ($query) use ($keyword) {
                    $query->where('hasil', 'like', "%{$keyword}%");
                });
            })

            ->filterColumn('ws_value.hasil', function ($query, $keyword) {
                $query->whereHas('ws_value', function ($query) use ($keyword) {
                    $query->where('hasil', 'like', "%{$keyword}%");
                });
            })

            ->filter(function ($query) use ($request, $headerTable) {
                foreach ($request->input('columns', []) as $column) {
                    $columnName = ($column['name'] ?? '') ?: ($column['data'] ?? '');
                    $searchValue = $column['search']['value'] ?? '';
                    if ($searchValue !== '' && in_array($columnName, [
                        'no_sampel',
                        'parameter',
                        'jenis_pengujian',
                        'approved_by',
                        'created_by',
                        'note',
                        'notes_reject',
                    ], true)) {
                        $query->where("$headerTable.$columnName", 'like', "%{$searchValue}%");
                    }
                }
            });

        self::formatShifts($table);
        if ($decorate !== null) {
            $decorate($table);
        }

        if ($request->boolean('include_tab_counts')) {
            $table->with('tab_counts', [
                'pending' => (clone $base)->where("$headerTable.is_approved", false)->count(),
            ]);
        }

        return $table->make(true);
    }

    public static function year(Request $request): int
    {
        return filter_var($request->input('year'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1900, 'max_range' => 9998],
        ]) ?: Carbon::now('Asia/Jakarta')->year;
    }

    public static function filterDate($query, string $column, string $keyword): void
    {
        if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/D', $keyword, $parts)
            && checkdate((int) $parts[2], (int) ($parts[3] ?? 1), (int) $parts[1])) {
            $from = Carbon::createFromDate((int) $parts[1], (int) $parts[2], (int) ($parts[3] ?? 1))->startOfDay();
            $to = isset($parts[3]) ? $from->copy()->addDay() : $from->copy()->addMonth();

            $query->where($column, '>=', $from->toDateString())
                ->where($column, '<', $to->toDateString());
        } else {
            $query->where($column, 'like', "%{$keyword}%");
        }
    }

    public static function formatShifts($table): void
    {
        $table->editColumn('data_pershift', function ($data) {
            return !empty($data->data_pershift) ? json_decode($data->data_pershift, true) : null;
        })->editColumn('data_shift', function ($data) {
            return !empty($data->data_shift) ? json_decode($data->data_shift, true) : null;
        });
    }
}
