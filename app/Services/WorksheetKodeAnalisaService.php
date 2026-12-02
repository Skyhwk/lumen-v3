<?php

namespace App\Services;

use App\Models\Colorimetri;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WorksheetKodeAnalisaService
{
    private const NOT_APPROVED_CACHE_SEC = 30;

    /**
     * Subquery skalar untuk filter/sort kode (bukan di SELECT utama agar COUNT tidak memindai join).
     */
    public static function expression(): string
    {
        return '(SELECT MAX(dka.kode_analisa)
            FROM data_kode_analisa dka
            INNER JOIN parameter p
                ON p.id = dka.id_parameter
                AND p.is_active = 1
                AND p.id_kategori = 1
                AND p.nama_lab = colorimetri.parameter
            INNER JOIN konfigurasi_label_parameter klp
                ON klp.id_parameter = dka.id_parameter
                AND klp.is_active = 1
                AND klp.nama_parameter = colorimetri.parameter
                AND klp.regen = dka.jenis_botol
            WHERE dka.no_sampel = colorimetri.no_sampel
                AND dka.nama_parameter = colorimetri.parameter)';
    }

    /** Query daftar tanpa subquery kode — COUNT + pagination tetap di tabel colorimetri saja. */
    public static function listingQuery(Request $request): Builder
    {
        return Colorimetri::query()
            ->with(['ws_value', 'order_detail'])
            ->where('colorimetri.is_approved', $request->approve)
            ->where('colorimetri.is_active', true)
            ->where('colorimetri.is_total', false)
            ->where('colorimetri.template_stp', $request->template_stp)
            ->select('colorimetri.*');
    }

    public static function notApprovedCount($templateStp): int
    {
        if ($templateStp === null || $templateStp === '') {
            return 0;
        }

        $key = 'worksheet_air_not_approved:' . $templateStp;

        return (int) Cache::remember($key, self::NOT_APPROVED_CACHE_SEC, function () use ($templateStp) {
            return Colorimetri::query()
                ->where('is_approved', 0)
                ->where('is_active', true)
                ->where('is_total', false)
                ->where('template_stp', $templateStp)
                ->count();
        });
    }

    public static function forgetNotApprovedCount($templateStp): void
    {
        if ($templateStp === null || $templateStp === '') {
            return;
        }
        Cache::forget('worksheet_air_not_approved:' . $templateStp);
    }

    public static function filter($query, $keyword): void
    {
        $keyword = trim((string) $keyword);
        if ($keyword === '') {
            return;
        }

        $query->whereRaw(self::expression() . ' like ?', ['%' . $keyword . '%']);
    }

    public static function applyListingOrder($query, Request $request): void
    {
        $query->orderByRaw('
            CASE
                WHEN colorimetri.tanggal_terima IS NULL THEN 1
                ELSE 0
            END,
            colorimetri.tanggal_terima DESC
        ');

        $allowed = [
            'no_sampel',
            'parameter',
            'jenis_pengujian',
            'hp',
            'fp',
            'note',
            'notes_reject',
            'created_by',
            'created_at',
            'approved_by',
            'approved_at',
            'tanggal_terima',
            'kode_analisa',
        ];

        $orders = $request->input('order', []);
        $columns = $request->input('columns', []);
        if (!is_array($orders) || !is_array($columns)) {
            return;
        }

        foreach ($orders as $order) {
            $index = $order['column'] ?? null;
            if ($index === null || !isset($columns[$index])) {
                continue;
            }

            $column = $columns[$index];
            $name = $column['name'] ?? '';
            if ($name === '' || $name === null) {
                $name = $column['data'] ?? '';
            }
            if (!is_string($name) || !in_array($name, $allowed, true)) {
                continue;
            }

            $direction = strtolower((string) ($order['dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
            if ($name === 'kode_analisa') {
                $query->orderByRaw(self::expression() . ' ' . $direction);
                continue;
            }

            $query->orderBy('colorimetri.' . $name, $direction);
        }
    }

    /** Sisipkan kode_analisa ke baris halaman saat ini (batch query, bukan per baris di SQL utama). */
    public static function enrichJsonResponse(JsonResponse $response): JsonResponse
    {
        $payload = $response->getData(true);
        if (!empty($payload['data']) && is_array($payload['data'])) {
            $payload['data'] = self::enrichDataRows($payload['data']);
        }

        return response()->json($payload);
    }

    public static function enrichDataRows(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $noSampel = [];
        $parameters = [];
        foreach ($rows as $row) {
            $ns = $row['no_sampel'] ?? null;
            $par = $row['parameter'] ?? null;
            if ($ns !== null && $ns !== '' && $par !== null && $par !== '') {
                $noSampel[$ns] = true;
                $parameters[$par] = true;
            }
        }

        $kodeMap = self::fetchKodeMap(array_keys($noSampel), array_keys($parameters));

        foreach ($rows as &$row) {
            $key = ($row['no_sampel'] ?? '') . '|' . ($row['parameter'] ?? '');
            $row['kode_analisa'] = $kodeMap[$key] ?? null;
        }
        unset($row);

        return $rows;
    }

  /**
     * Satu query untuk seluruh baris halaman (tipikal 10–100 pasang no_sampel + parameter).
     *
     * @param  array<int, string>  $noSampelList
     * @param  array<int, string>  $parameterList
     * @return array<string, string>
     */
    protected static function fetchKodeMap(array $noSampelList, array $parameterList): array
    {
        if ($noSampelList === [] || $parameterList === []) {
            return [];
        }

        $rows = DB::table('data_kode_analisa as dka')
            ->join('parameter as p', function ($join) {
                $join->on('p.id', '=', 'dka.id_parameter')
                    ->where('p.is_active', '=', 1)
                    ->where('p.id_kategori', '=', 1)
                    ->whereColumn('p.nama_lab', 'dka.nama_parameter');
            })
            ->join('konfigurasi_label_parameter as klp', function ($join) {
                $join->on('klp.id_parameter', '=', 'dka.id_parameter')
                    ->where('klp.is_active', '=', 1)
                    ->whereColumn('klp.nama_parameter', 'dka.nama_parameter')
                    ->whereColumn('klp.regen', 'dka.jenis_botol');
            })
            ->whereIn('dka.no_sampel', $noSampelList)
            ->whereIn('dka.nama_parameter', $parameterList)
            ->groupBy('dka.no_sampel', 'dka.nama_parameter')
            ->selectRaw('dka.no_sampel, dka.nama_parameter, MAX(dka.kode_analisa) as kode_analisa')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[$row->no_sampel . '|' . $row->nama_parameter] = $row->kode_analisa;
        }

        return $map;
    }
}