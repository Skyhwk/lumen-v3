<?php

namespace App\Services;

use App\Models\DirectLainHeader;
use App\Models\HasilDirectUdara;
use App\Models\IklimHeader;
use App\Models\LingkunganHeader;
use App\Models\OrderDetail;
use App\Models\PartikulatHeader;
use App\Models\PencahayaanHeader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class HasilDirectUdaraReader
{
    public const MENUS = [
        'LINGKUNGAN_HIDUP',
        'LINGKUNGAN_KERJA',
        'DIRECT_LAIN',
        'PARTIKULAT_METER',
        'IKLIM_PANAS',
        'IKLIM_DINGIN',
        'PENCAHAYAAN',
    ];

    private const HEADER_TABLE = [
        'isbb_header' => true,
        'pencahayaan_header' => true,
        'lingkungan_header' => true,
        'directlain_header' => true,
        'partikulat_header' => true,
    ];

    private const PROGRESS_MODEL_MENUS = [
        IklimHeader::class => ['IKLIM_PANAS', 'IKLIM_DINGIN'],
        PencahayaanHeader::class => ['PENCAHAYAAN'],
        LingkunganHeader::class => ['LINGKUNGAN_HIDUP', 'LINGKUNGAN_KERJA'],
        DirectLainHeader::class => ['DIRECT_LAIN'],
        PartikulatHeader::class => ['PARTIKULAT_METER'],
    ];

    private $directCache = [];
    private $orderCache = [];

    public function mode(string $menu): string
    {
        if (!in_array($menu, self::MENUS, true)) {
            throw new RuntimeException('Kode menu pembacaan Direct Udara tidak dikenal.');
        }

        $mode = config('direct_udara_read.menus.' . $menu, 'legacy');
        if (!in_array($mode, ['legacy', 'compare', 'direct'], true)) {
            throw new RuntimeException("Mode pembacaan Direct Udara untuk {$menu} tidak valid.");
        }

        return $mode;
    }

    public function hydrate($rows)
    {
        $asBuilder = $rows instanceof Builder;
        if ($asBuilder) {
            $rows = $rows->get();
        }
        if ($rows instanceof Model) {
            $hydrated = $this->hydrateCollection(collect([$rows]));
            return $hydrated->first();
        }
        if (!$rows instanceof Collection) {
            $rows = collect($rows);
        }

        return $this->hydrateCollection($rows);
    }

    public function reconcileProgress($orderDetails, $approvedBySample): void
    {
        $needsRead = false;
        foreach (self::MENUS as $menu) {
            if ($this->mode($menu) !== 'legacy') {
                $needsRead = true;
                break;
            }
        }
        if (!$needsRead) {
            return;
        }

        $orderDetails = collect($orderDetails)->filter(function ($orderDetail) {
            return $orderDetail instanceof OrderDetail && $orderDetail->no_sampel;
        })->values();
        if ($orderDetails->isEmpty()) {
            return;
        }

        $samples = $orderDetails->pluck('no_sampel')->unique()->values();
        $ordersBySample = $orderDetails->keyBy('no_sampel');
        $directRows = $this->loadDirectForSamples($samples->all());
        $legacyBySample = $this->legacyApprovedNames($samples->all(), $ordersBySample);

        foreach ($samples as $sample) {
            $order = $ordersBySample->get($sample);
            $current = collect($approvedBySample->get($sample, []))->filter()->values();
            $legacyNames = collect($legacyBySample[$sample] ?? []);
            $replacement = collect();

            foreach (self::MENUS as $menu) {
                $mode = $this->mode($menu);
                $menuLegacy = $legacyNames->where('menu', $menu)->pluck('parameter')->filter()->unique()->values();
                $approvedPairedHeaderIds = $legacyNames
                    ->where('menu', $menu)
                    ->where('paired', true)
                    ->pluck('header_id')
                    ->map(function ($id) {
                        return (int) $id;
                    })
                    ->all();
                // Aksi reject existing hanya mengubah header legacy. Progress Direct mengikuti header yang masih approved.
                $menuDirect = $directRows
                    ->where('no_sampel', $sample)
                    ->where('kode_menu', $menu)
                    ->where('is_approved', true)
                    ->filter(function ($row) use ($approvedPairedHeaderIds) {
                        return in_array((int) $row->legacy_header_id, $approvedPairedHeaderIds, true);
                    })
                    ->pluck('nama_parameter')
                    ->filter()
                    ->unique()
                    ->values();
                $pairedLegacy = $legacyNames->where('menu', $menu)->where('paired', true)->pluck('parameter');
                $historical = $menuLegacy->reject(function ($name) use ($pairedLegacy) {
                    return $pairedLegacy->contains($name);
                })->values();

                if ($mode === 'compare' || $mode === 'direct') {
                    $expected = $menuDirect->merge($historical)->unique()->values();
                    if ($expected->sort()->values()->all() !== $menuLegacy->sort()->values()->all()) {
                        Log::warning('Direct Udara progress berbeda', [
                            'menu' => $menu,
                            'order_id' => $order ? $order->id : null,
                            'legacy_count' => $menuLegacy->count(),
                            'direct_count' => $expected->count(),
                        ]);
                    }
                }

                if ($mode === 'direct') {
                    $replacement = $replacement->merge($menuDirect)->merge($historical);
                } else {
                    $replacement = $replacement->merge($menuLegacy);
                }
            }

            $kept = $current->reject(function ($name) use ($legacyNames) {
                return $legacyNames->pluck('parameter')->contains($name);
            });
            $approvedBySample->put($sample, $kept->merge($replacement)->filter()->unique()->values()->all());
        }
    }

    private function hydrateCollection(Collection $rows): Collection
    {
        $headers = $rows->filter(function ($row) {
            return $row instanceof Model && isset(self::HEADER_TABLE[$row->getTable()]);
        })->values();
        if ($headers->isEmpty()) {
            return $rows;
        }

        $samples = $headers->pluck('no_sampel')->filter()->unique()->values();
        $directRows = $this->loadDirectForSamples($samples->all());
        $orders = $this->loadOrders($samples->all());
        $dropIds = [];

        foreach ($headers as $header) {
            $menu = $this->menuForHeader($header, $orders->get($header->no_sampel), $directRows);
            if ($menu === null) {
                continue;
            }
            $mode = $this->mode($menu);
            if ($mode === 'legacy') {
                continue;
            }

            $pair = $this->pairForHeader($header, $menu, $directRows);
            if ($pair === 'ambiguous') {
                Log::warning('Direct Udara pasangan ambigu', [
                    'menu' => $menu,
                    'header_id' => $header->getKey(),
                    'order_id' => optional($orders->get($header->no_sampel))->id,
                ]);
                continue;
            }
            if (!$pair) {
                continue;
            }

            $diffs = $this->compareHeader($header, $pair, $menu);
            if ($diffs) {
                Log::warning('Direct Udara selisih pembacaan', [
                    'menu' => $menu,
                    'direct_id' => $pair->id,
                    'header_id' => $header->getKey(),
                    'order_id' => $pair->id_order_detail,
                    'fields' => $diffs,
                ]);
            }

            if ($mode !== 'direct') {
                continue;
            }
            if (!$pair->is_approved) {
                $dropIds[] = spl_object_hash($header);
                continue;
            }

            $this->overlayHeader($header, $pair, $menu);
        }

        if (!$dropIds) {
            return $rows;
        }

        return $rows->reject(function ($row) use ($dropIds) {
            return $row instanceof Model && in_array(spl_object_hash($row), $dropIds, true);
        })->values();
    }

    private function menuForHeader(Model $header, $order, Collection $directRows): ?string
    {
        $table = $header->getTable();
        if ($table === 'directlain_header') {
            return 'DIRECT_LAIN';
        }
        if ($table === 'partikulat_header') {
            return 'PARTIKULAT_METER';
        }
        if ($table === 'pencahayaan_header') {
            return 'PENCAHAYAAN';
        }
        if ($table === 'isbb_header') {
            $parameter = strtoupper((string) $header->getAttribute('parameter'));
            if (strpos($parameter, 'IKD') !== false) {
                return 'IKLIM_DINGIN';
            }
            if ($header->relationLoaded('iklim_dingin') && $header->iklim_dingin && strpos($parameter, 'ISBB') === false) {
                return 'IKLIM_DINGIN';
            }
            return 'IKLIM_PANAS';
        }
        if ($table === 'lingkungan_header') {
            $matched = $directRows->first(function ($row) use ($header) {
                return $row->legacy_header_type === 'lingkungan_header'
                    && (int) $row->legacy_header_id === (int) $header->getKey();
            });
            if ($matched) {
                return $matched->kode_menu;
            }
            $kategori = strtolower((string) optional($order)->kategori_3);
            if (strpos($kategori, 'ambient') !== false || strpos($kategori, 'lingkungan hidup') !== false) {
                return 'LINGKUNGAN_HIDUP';
            }
            return 'LINGKUNGAN_KERJA';
        }

        return null;
    }

    private function pairForHeader(Model $header, string $menu, Collection $directRows)
    {
        $matches = $directRows->filter(function ($row) use ($header, $menu) {
            if ($row->kode_menu !== $menu) {
                return false;
            }
            if ($row->legacy_header_type !== $header->getTable() || (int) $row->legacy_header_id !== (int) $header->getKey()) {
                return false;
            }
            if ($menu === 'PENCAHAYAAN') {
                return true;
            }
            $headerParam = $header->getAttribute('id_parameter');
            return $headerParam === null || (int) $row->id_parameter === (int) $headerParam;
        })->values();

        if ($matches->count() > 1) {
            return 'ambiguous';
        }

        return $matches->first();
    }

    private function compareHeader(Model $header, HasilDirectUdara $pair, string $menu): array
    {
        $diffs = [];
        foreach ($this->mappedValues($header, $pair, $menu) as $field => $directValue) {
            $legacyValue = $this->legacyValue($header, $field);
            if (!$this->equivalent($legacyValue, $directValue)) {
                $diffs[] = $field;
            }
        }

        return $diffs;
    }

    private function overlayHeader(Model $header, HasilDirectUdara $pair, string $menu): void
    {
        foreach ($this->mappedValues($header, $pair, $menu) as $field => $directValue) {
            $legacyValue = $this->legacyValue($header, $field);
            // Koreksi/edit nilai existing masih menulis ke tabel legacy. Jika nilainya sudah berubah, pertahankan hasil aksi itu.
            if ($this->isCorrectionField($field) && !$this->isBlank($legacyValue) && !$this->equivalent($legacyValue, $directValue)) {
                continue;
            }
            $value = $this->equivalent($legacyValue, $directValue)
                ? $legacyValue
                : $this->serializeLike($legacyValue, $directValue);
            $this->assignValue($header, $field, $value);
        }
    }

    private function mappedValues(Model $header, HasilDirectUdara $pair, string $menu): array
    {
        $hasil = is_array($pair->hasil_analisa) ? $pair->hasil_analisa : [];
        $map = [];

        if ($menu === 'IKLIM_PANAS') {
            if (array_key_exists('hasil1', $hasil)) {
                $map['ws_udara.hasil1'] = $hasil['hasil1'];
            }
            if (array_key_exists('hasil2', $hasil)) {
                $map['ws_udara.hasil2'] = $hasil['hasil2'];
            } elseif (array_key_exists('hasil_2', $hasil)) {
                $map['ws_udara.hasil2'] = $hasil['hasil_2'];
            }
        } elseif ($menu === 'IKLIM_DINGIN') {
            if (array_key_exists('hasil1', $hasil)) {
                $map['ws_udara.hasil1'] = $hasil['hasil1'];
            }
            if (array_key_exists('hasil_asli', $hasil)) {
                $map['ws_udara.hasil_asli'] = $hasil['hasil_asli'];
            }
            if (array_key_exists('rata_suhu', $hasil)) {
                $map['rata_suhu'] = $hasil['rata_suhu'];
            }
            if (array_key_exists('rata_kecepatan_angin', $hasil)) {
                $map['rata_kecepatan_angin'] = $hasil['rata_kecepatan_angin'];
            }
        } elseif ($menu === 'PENCAHAYAAN') {
            if (array_key_exists('hasil1', $hasil)) {
                $map['ws_udara.hasil1'] = $hasil['hasil1'];
            }
            if (array_key_exists('satuan', $hasil)) {
                $map['ws_udara.satuan'] = $hasil['satuan'];
            }
        } elseif ($menu === 'DIRECT_LAIN') {
            foreach (['hasil1', 'hasil2', 'hasil3', 'hasil4', 'hasil5', 'hasil15', 'hasil16', 'hasil17', 'hasil23', 'satuan'] as $field) {
                if (array_key_exists($field, $hasil)) {
                    $map['ws_udara.' . $field] = $hasil[$field];
                }
            }
        } elseif ($menu === 'PARTIKULAT_METER') {
            foreach (['hasil1', 'hasil2', 'hasil16', 'hasil17', 'satuan'] as $field) {
                if (array_key_exists($field, $hasil)) {
                    $map['ws_udara.' . $field] = $hasil[$field];
                }
            }
            if (array_key_exists('pengukuran', $hasil)) {
                $map['pengukuran'] = $hasil['pengukuran'];
            }
        } else {
            foreach (['hasil5', 'hasil8', 'hasil12', 'hasil18', 'satuan'] as $field) {
                if (array_key_exists($field, $hasil)) {
                    $map['ws_udara.' . $field] = $hasil[$field];
                }
            }
            foreach (['C4', 'C7', 'C11', 'C17'] as $field) {
                if (array_key_exists($field, $hasil)) {
                    $map['ws_value_linkungan.' . $field] = $hasil[$field];
                }
            }
        }

        $koreksi = is_array($pair->hasil_analisa_koreksi) ? $pair->hasil_analisa_koreksi : [];
        foreach ($koreksi as $field => $value) {
            if (!is_string($field)) {
                continue;
            }
            if (strpos($field, 'f_koreksi_c') === 0) {
                $map['ws_value_linkungan.' . $field] = $value;
            } elseif (strpos($field, 'f_koreksi_') === 0) {
                $map['ws_udara.' . $field] = $value;
            }
        }

        return $map;
    }

    private function isCorrectionField(string $field): bool
    {
        return strpos($field, 'f_koreksi') !== false;
    }

    private function isBlank($value): bool
    {
        return $value === null || $value === '';
    }

    private function legacyValue(Model $header, string $field)
    {
        if (strpos($field, '.') === false) {
            return $header->getAttribute($field);
        }
        [$relation, $attribute] = explode('.', $field, 2);
        if (!$header->relationLoaded($relation) || !$header->{$relation}) {
            return null;
        }

        return $header->{$relation}->getAttribute($attribute);
    }

    private function assignValue(Model $header, string $field, $value): void
    {
        if (strpos($field, '.') === false) {
            $header->setAttribute($field, $value);
            return;
        }
        [$relation, $attribute] = explode('.', $field, 2);
        if ($header->relationLoaded($relation) && $header->{$relation}) {
            $header->{$relation}->setAttribute($attribute, $value);
        }
    }

    private function equivalent($legacy, $direct): bool
    {
        $legacy = $this->normalize($legacy);
        $direct = $this->normalize($direct);
        if (is_array($legacy) && is_array($direct)) {
            if (count($legacy) !== count($direct)) {
                return false;
            }
            foreach ($legacy as $key => $value) {
                if (!array_key_exists($key, $direct) || !$this->equivalent($value, $direct[$key])) {
                    return false;
                }
            }
            return true;
        }
        if ($this->isNumericValue($legacy) && $this->isNumericValue($direct)) {
            return (float) $legacy == (float) $direct;
        }

        return $legacy === $direct || (string) $legacy === (string) $direct;
    }

    private function normalize($value)
    {
        if (is_string($value)) {
            $trim = trim($value);
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $decoded = json_decode($trim, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $decoded;
                }
            }
        }

        return $value;
    }

    private function isNumericValue($value): bool
    {
        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
            && !is_bool($value);
    }

    private function serializeLike($legacy, $value)
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }
        if (is_string($legacy) && (is_int($value) || is_float($value))) {
            return (string) $value;
        }

        return $value;
    }

    private function loadDirectForSamples(array $samples): Collection
    {
        $samples = array_values(array_unique(array_filter($samples)));
        if (!$samples) {
            return collect();
        }
        $missing = array_values(array_diff($samples, array_keys($this->directCache)));
        if ($missing) {
            $rows = HasilDirectUdara::whereIn('no_sampel', $missing)
                ->whereIn('kode_menu', self::MENUS)
                ->where('is_active', 1)
                ->get();
            foreach ($missing as $sample) {
                $this->directCache[$sample] = $rows->where('no_sampel', $sample)->values();
            }
        }

        return collect($samples)->flatMap(function ($sample) {
            return $this->directCache[$sample] ?? [];
        })->values();
    }

    private function loadOrders(array $samples): Collection
    {
        $missing = array_values(array_diff($samples, array_keys($this->orderCache)));
        if ($missing) {
            $orders = OrderDetail::whereIn('no_sampel', $missing)
                ->where('is_active', 1)
                ->get(['id', 'no_sampel', 'kategori_3']);
            foreach ($missing as $sample) {
                $this->orderCache[$sample] = $orders->firstWhere('no_sampel', $sample);
            }
        }

        return collect($this->orderCache);
    }

    private function legacyApprovedNames(array $samples, Collection $ordersBySample): array
    {
        $result = [];
        $directRows = $this->loadDirectForSamples($samples);

        $sources = [
            [IklimHeader::class, 'is_approve'],
            [PencahayaanHeader::class, 'is_approved'],
            [LingkunganHeader::class, 'is_approved'],
            [DirectLainHeader::class, 'is_approve'],
            [PartikulatHeader::class, 'is_approve'],
        ];

        foreach ($sources as [$modelClass, $approvalColumn]) {
            $query = $modelClass::whereIn('no_sampel', $samples)->where($approvalColumn, 1);
            $model = new $modelClass();
            if (Schema::hasColumn($model->getTable(), 'is_active')) {
                $query->where('is_active', 1);
            }
            foreach ($query->get() as $header) {
                $menu = $this->menuForHeader($header, $ordersBySample->get($header->no_sampel), $directRows);
                if ($menu === null) {
                    continue;
                }
                $pair = $this->pairForHeader($header, $menu, $directRows);
                $result[$header->no_sampel][] = [
                    'menu' => $menu,
                    'parameter' => $header->getAttribute('parameter'),
                    'paired' => $pair instanceof HasilDirectUdara,
                    'header_id' => $header->getKey(),
                ];
            }
        }

        return $result;
    }
}
