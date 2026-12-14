<?php

namespace App\Services;

use App\Models\Sector;
use App\Models\Subkontrak;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Yajra\Datatables\Datatables;

class WorksheetAirIndex
{
    public static function make(
        Request $request,
        Sector $worksheet,
        ?callable $formatResult = null,
        ?string $parameter = null
    ): JsonResponse {
        $worksheetTable = $worksheet->getTable();
        $isSubkontrak = $worksheet instanceof Subkontrak;
        $approvalColumn = $worksheet->qualifyColumn($isSubkontrak ? 'is_approve' : 'is_approved');
        $missingKodeAnalisa = 'N/A';
        $kodeAnalisa = $worksheet->matchingDataKodeAnalisa()
            ->selectRaw("CONCAT(TRIM(kode_analisa), ' - ', TRIM(no_urut))");
        $kodeAnalisaSql = 'COALESCE((' . $kodeAnalisa->toSql() . '), ?)';
        $kodeAnalisaBindings = array_merge($kodeAnalisa->getBindings(), [$missingKodeAnalisa]);

        $base = $worksheet->newQuery()->where("$worksheetTable.is_active", true)
            ->where("$worksheetTable.is_total", false);
        if (!$isSubkontrak) {
            $base->where("$worksheetTable.template_stp", $request->template_stp);
        } elseif ($parameter !== null) {
            $base->where("$worksheetTable.parameter", $parameter);
        }

        $year = filter_var($request->input('year'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1900, 'max_range' => 9998],
        ]) ?: Carbon::now('Asia/Jakarta')->year;
        $base->where("$worksheetTable.created_at", '>=', "$year-01-01")
            ->where("$worksheetTable.created_at", '<', ($year + 1) . '-01-01');

        $data = (clone $base)->with('ws_value', 'order_detail')
            ->where($approvalColumn, $request->approve)
            ->select("$worksheetTable.*")
            ->withDataKodeAnalisa();

        $filterDate = function ($query, $column, $keyword) {
            if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/D', $keyword, $parts)
                && checkdate((int) $parts[2], (int) ($parts[3] ?? 1), (int) $parts[1])) {
                $from = Carbon::createFromDate((int) $parts[1], (int) $parts[2], (int) ($parts[3] ?? 1))->startOfDay();
                $to = isset($parts[3]) ? $from->copy()->addDay() : $from->copy()->addMonth();

                $query->where($column, '>=', $from->toDateString())
                    ->where($column, '<', $to->toDateString());
            } else {
                $query->where($column, 'like', "%{$keyword}%");
            }
        };

        $orderDetailRelation = Relation::noConstraints(fn () => $worksheet->order_detail());
        $orderDetail = $orderDetailRelation
            ->getRelationExistenceQuery($orderDetailRelation->getQuery(), $data, [])
            ->orderBy('order_detail.id')
            ->limit(1);
        $receiptDate = $isSubkontrak
            ? (clone $orderDetail)->select('order_detail.tanggal_terima')
            : "$worksheetTable.tanggal_terima";
        if (!$request->input('order')) {
            $data->orderByDesc($receiptDate);
        }
        $wsValueRelation = Relation::noConstraints(fn () => $worksheet->ws_value());
        $wsValue = $wsValueRelation
            ->getRelationExistenceQuery($wsValueRelation->getQuery(), $data, [])
            ->orderBy('ws_value_air.id')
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

            ->filterColumn('tanggal_terima', function ($query, $keyword) use ($filterDate) {
                $query->whereHas('order_detail', function ($query) use ($keyword, $filterDate) {
                    $filterDate($query, 'order_detail.tanggal_terima', $keyword);
                });
            })

            ->filterColumn('tanggal_sampling', function ($query, $keyword) use ($filterDate) {
                $query->whereHas('order_detail', function ($query) use ($keyword, $filterDate) {
                    $filterDate($query, 'order_detail.tanggal_sampling', $keyword);
                });
            })

            ->filterColumn('created_at', function ($query, $keyword) use ($filterDate, $worksheetTable) {
                $filterDate($query, "$worksheetTable.created_at", $keyword);
            })

            ->filterColumn('approved_at', function ($query, $keyword) use ($filterDate, $worksheetTable) {
                $filterDate($query, "$worksheetTable.approved_at", $keyword);
            })

            ->orderColumn('tanggal_terima', function ($query, $direction) use ($receiptDate) {
                $query->orderBy($receiptDate, $direction);
            })

            ->orderColumn('tanggal_sampling', function ($query, $direction) use ($orderDetail) {
                $query->orderBy((clone $orderDetail)->select('order_detail.tanggal_sampling'), $direction);
            })

            ->orderColumn('kategori_3', function ($query, $direction) use ($orderDetail) {
                $query->orderBy((clone $orderDetail)->select('order_detail.kategori_3'), $direction);
            })

            ->orderColumn('hasil', function ($query, $direction) use ($wsValue) {
                $query->orderBy((clone $wsValue)->select('ws_value_air.hasil'), $direction);
            })

            ->orderColumn('hasil_2', function ($query, $direction) use ($wsValue) {
                $query->orderBy((clone $wsValue)->select('ws_value_air.hasil_2'), $direction);
            })

            ->filterColumn('hasil_2', function ($query, $keyword) {
                $query->whereHas('ws_value', function ($query) use ($keyword) {
                    $query->where('hasil_2', 'like', "%{$keyword}%");
                });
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

            ->filter(function ($query) use ($request, $worksheetTable) {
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
                        $query->where("$worksheetTable.$columnName", 'like', "%{$searchValue}%");
                    }
                }
            });

        if ($formatResult !== null) {
            $table->addColumn('hasil', $formatResult);
        }

        if ($isSubkontrak && $parameter !== null) {
            $table->editColumn('hasil_json', function ($item) {
                return json_decode($item->ws_value->hasil_json ?? '{}', true) ?? [];
            });
        }

        if ($request->boolean('include_tab_counts')) {
            $table->with('tab_counts', [
                'pending' => (clone $base)->where($approvalColumn, false)->count(),
            ]);
        }

        return $table->make(true);
    }
}
