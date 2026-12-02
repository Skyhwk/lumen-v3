<?php

namespace App\Services;

use App\Models\Colorimetri;
use App\Models\Subkontrak;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WorksheetKodeAnalisaService
{
    private const NOT_APPROVED_CACHE_SEC = 30;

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

    public static function subkontrakExpression(): string
    {
        return '(SELECT MAX(dka.kode_analisa)
            FROM data_kode_analisa dka
            INNER JOIN parameter p
                ON p.id = dka.id_parameter
                AND p.is_active = 1
                AND p.id_kategori = 1
                AND p.nama_lab = subkontrak.parameter
            INNER JOIN konfigurasi_label_parameter klp
                ON klp.id_parameter = dka.id_parameter
                AND klp.is_active = 1
                AND klp.nama_parameter = subkontrak.parameter
                AND klp.regen = dka.jenis_botol
            WHERE dka.no_sampel = subkontrak.no_sampel
                AND dka.nama_parameter = subkontrak.parameter)';
    }

    public static function listingQuery(Request $request, bool $lightRelations = false): Builder
    {
        $query = Colorimetri::query()
            ->where('colorimetri.is_approved', $request->approve)
            ->where('colorimetri.is_active', true)
            ->where('colorimetri.is_total', false)
            ->where('colorimetri.template_stp', $request->template_stp)
            ->select('colorimetri.*');

        if ($lightRelations) {
            $query->with([
                'ws_value' => function ($q) {
                    $q->select('id', 'id_colorimetri', 'hasil');
                },
                'order_detail' => function ($q) {
                    $q->select('no_sampel', 'tanggal_terima', 'kategori_3', 'tanggal_sampling')
                        ->where('is_active', true);
                },
            ]);
        } else {
            $query->with(['ws_value', 'order_detail']);
        }

        return $query;
    }

    /** Badge saat tab Approved: pakai cache saja jika ada (hindari COUNT ekstra). */
    public static function notApprovedCountForList(Request $request): int
    {
        $templateStp = $request->template_stp;
        if ($templateStp === null || $templateStp === '') {
            return 0;
        }

        $key = 'worksheet_air_not_approved:' . $templateStp;
        if ((int) $request->approve === 1) {
            $cached = Cache::get($key);
            if ($cached !== null) {
                return (int) $cached;
            }
        }

        return self::notApprovedCount($templateStp);
    }

    public static function subkontrakListingQuery(Request $request, string $parameter): Builder
    {
        return Subkontrak::query()
            ->with(['ws_value', 'order_detail'])
            ->leftJoin('order_detail', 'order_detail.no_sampel', '=', 'subkontrak.no_sampel')
            ->where('subkontrak.parameter', $parameter)
            ->where('subkontrak.is_approve', $request->approve)
            ->where('subkontrak.is_active', true)
            ->where('subkontrak.is_total', false)
            ->select('subkontrak.*');
    }

    public static function notApprovedCount($templateStp): int
    {
        if ($templateStp === null || $templateStp === '') {
            return 0;
        }

        $key = 'worksheet_air_not_approved:' . $templateStp;

        return (int) Cache::remember($key, self::NOT_APPROVED_CACHE_SEC, function () use ($templateStp) {
            return (int) DB::table('colorimetri')
                ->where('is_approved', 0)
                ->where('is_active', true)
                ->where('is_total', false)
                ->where('template_stp', $templateStp)
                ->count();
        });
    }

    public static function subkontrakNotApprovedCount(string $parameter): int
    {
        if ($parameter === '') {
            return 0;
        }

        $key = 'worksheet_subkontrak_not_approved:' . $parameter;

        return (int) Cache::remember($key, self::NOT_APPROVED_CACHE_SEC, function () use ($parameter) {
            return Subkontrak::query()
                ->where('parameter', $parameter)
                ->where('is_approve', 0)
                ->where('is_active', true)
                ->where('is_total', false)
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

    public static function forgetSubkontrakNotApprovedCount(string $parameter): void
    {
        if ($parameter === '') {
            return;
        }
        Cache::forget('worksheet_subkontrak_not_approved:' . $parameter);
    }

    public static function filter($query, $keyword, bool $subkontrak = false): void
    {
        $keyword = trim((string) $keyword);
        if ($keyword === '') {
            return;
        }

        $expr = $subkontrak ? self::subkontrakExpression() : self::expression();
        $query->whereRaw($expr . ' like ?', ['%' . $keyword . '%']);
    }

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