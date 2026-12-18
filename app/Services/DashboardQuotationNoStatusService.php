<?php

namespace App\Services;

use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardQuotationNoStatusService
{
    private const LIST_STATUSES = ['cold', 'warm', 'hot', 'ordered', 'no_status'];

    public function resolveStatus($quote): string
    {
        $flag = strtolower(trim((string) $quote->flag_status));
        $status = strtolower(trim((string) $quote->status_quotation));

        if ($flag === 'ordered') {
            return 'ordered';
        }

        if ($flag === 'void') {
            return 'void';
        }

        if (in_array($status, ['cold', 'warm', 'hot'], true)) {
            return $status;
        }

        return 'no_status';
    }

    /**
     * @param  int[]|null  $salesIds  null = semua sales (filter SMS mode all)
     */
    public function list(?array $salesIds, Carbon $startDate, Carbon $endDate, string $status = 'no_status'): array
    {
        $status = $this->normalizeListStatus($status);

        return collect([QuotationNonKontrak::class, QuotationKontrakH::class])
            ->flatMap(function ($model) use ($salesIds, $startDate, $endDate) {
                $query = $model::query()
                    ->with([
                        'pelanggan:id_pelanggan,nama_pelanggan',
                        'sales:id,nama_lengkap',
                    ])
                    ->where('is_active', 1)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->when($salesIds !== null, fn ($query) => $query->whereIn('sales_id', $salesIds));
                DashboardQuotationQuery::excludeAutoPromo($query);

                return $query->get([
                    'no_document',
                    'pelanggan_ID',
                    'flag_status',
                    'status_quotation',
                    'sales_id',
                    'biaya_akhir',
                ]);
            })
            ->filter(fn ($quote) => $this->resolveStatus($quote) === $status)
            ->unique('no_document')
            ->sortBy('no_document')
            ->values()
            ->map(fn ($quote) => [
                'no_document' => $quote->no_document,
                'nama_perusahaan' => optional($quote->pelanggan)->nama_pelanggan ?: '-',
                'sales_penanggung_jawab' => optional($quote->sales)->nama_lengkap ?: '-',
                'biaya_akhir' => $this->normalizeBiayaAkhir($quote->biaya_akhir ?? null),
            ])
            ->all();
    }

    public function datatable(Request $request, ?array $salesIds, Carbon $startDate, Carbon $endDate, string $status = 'no_status'): array
    {
        $rows = collect($this->list($salesIds, $startDate, $endDate, $status));
        $recordsTotal = $rows->count();

        $globalSearch = strtolower(trim((string) $request->input('search.value', '')));
        if ($globalSearch !== '') {
            $rows = $rows->filter(function (array $row) use ($globalSearch) {
                return $this->rowMatchesNeedle($row, $globalSearch);
            });
        }

        $columnFields = ['no_document', 'nama_perusahaan', 'sales_penanggung_jawab', 'biaya_akhir'];
        $columns = $request->input('columns', []);
        if (is_array($columns)) {
            foreach ($columns as $index => $column) {
                if (!is_array($column)) {
                    continue;
                }
                $columnSearch = trim((string) ($column['search']['value'] ?? ''));
                if ($columnSearch === '') {
                    continue;
                }
                $dataKey = $column['data'] ?? ($columnFields[$index] ?? null);
                if (!in_array($dataKey, $columnFields, true)) {
                    continue;
                }
                $needle = strtolower($columnSearch);
                $rows = $rows->filter(function (array $row) use ($dataKey, $needle) {
                    if ($dataKey === 'biaya_akhir') {
                        if ($row['biaya_akhir'] === null) {
                            return str_contains('—', $needle) || str_contains('-', $needle);
                        }
                        return str_contains((string) $row['biaya_akhir'], $needle)
                            || str_contains(number_format((float) $row['biaya_akhir'], 0, ',', '.'), $needle);
                    }
                    return str_contains(strtolower((string) ($row[$dataKey] ?? '')), $needle);
                });
            }
        }

        $recordsFiltered = $rows->count();

        $orderColumnIndex = (int) $request->input('order.0.column', 0);
        $orderDir = strtolower((string) $request->input('order.0.dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $sortField = $columnFields[$orderColumnIndex] ?? 'no_document';
        if (is_array($columns) && isset($columns[$orderColumnIndex]['data'])) {
            $orderDataKey = $columns[$orderColumnIndex]['data'];
            if (in_array($orderDataKey, $columnFields, true)) {
                $sortField = $orderDataKey;
            }
        }

        if ($sortField === 'biaya_akhir') {
            $rows = $rows->sortBy(
                function (array $row) {
                    return $row['biaya_akhir'] === null ? -1 : (float) $row['biaya_akhir'];
                },
                SORT_REGULAR,
                $orderDir === 'desc'
            );
        } else {
            $rows = $orderDir === 'desc'
                ? $rows->sortByDesc($sortField, SORT_NATURAL | SORT_FLAG_CASE)
                : $rows->sortBy($sortField, SORT_NATURAL | SORT_FLAG_CASE);
        }

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 10);

        if ($length > 0) {
            $rows = $rows->slice($start, $length)->values();
        } else {
            $rows = $rows->values();
        }

        return [
            'draw' => (int) $request->input('draw', 0),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $rows->all(),
        ];
    }

    private function normalizeListStatus(string $status): string
    {
        $status = strtolower(trim($status));
        if (!in_array($status, self::LIST_STATUSES, true)) {
            throw new \InvalidArgumentException('Status quotation tidak valid.');
        }

        return $status;
    }

    private function rowMatchesNeedle(array $row, string $needle): bool
    {
        foreach (['no_document', 'nama_perusahaan', 'sales_penanggung_jawab'] as $field) {
            if (str_contains(strtolower((string) ($row[$field] ?? '')), $needle)) {
                return true;
            }
        }

        if ($row['biaya_akhir'] !== null) {
            $amount = (string) $row['biaya_akhir'];
            $formatted = number_format((float) $row['biaya_akhir'], 0, ',', '.');
            if (str_contains($amount, $needle) || str_contains($formatted, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * null/blank → null (FE tampil —); angka termasuk 0 tetap dikirim.
     *
     * @param  mixed  $value
     * @return float|null
     */
    private function normalizeBiayaAkhir($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }
}
