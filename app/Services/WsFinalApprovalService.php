<?php

namespace App\Services;

use App\Helpers\HelperSatuan;
use App\Models\Colorimetri;
use App\Models\DataLapanganAir;
use App\Models\Gravimetri;
use App\Models\HasilAnalisaAir;
use App\Models\HasilDirectUdara;
use App\Models\MasterBakumutu;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\Subkontrak;
use App\Models\Titrimetri;
use App\Models\WsFinalApprovalDetail;
use App\Models\WsFinalApprovalHeader;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WsFinalApprovalService
{
    private static $parameterRegulationCache = [];
    private static $hasTableCache = [];
    private static $hasColumnCache = [];
    private static $orderDetailCache = [];

    private static function hasTableCached(string $table): bool
    {
        if (!isset(self::$hasTableCache[$table])) {
            self::$hasTableCache[$table] = Schema::hasTable($table);
        }
        return self::$hasTableCache[$table];
    }

    private static function hasColumnCached(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (!isset(self::$hasColumnCache[$key])) {
            self::$hasColumnCache[$key] = Schema::hasColumn($table, $column);
        }
        return self::$hasColumnCache[$key];
    }

    private static function parameterSources(?string $category = null): array
    {
        if ($category !== null && mb_strtolower(trim($category)) === 'air') {
            return [
                \App\Models\Colorimetri::class,
                \App\Models\Gravimetri::class,
                \App\Models\Titrimetri::class,
                \App\Models\Subkontrak::class,
            ];
        }

        return self::PARAMETER_SOURCES;
    }

    private const KPGI_FIELD_SOURCES = [
        13 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        14 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        15 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        16 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        17 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        18 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        19 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        20 => [\App\Models\DataLapanganGetaran::class, \App\Models\DataLapanganGetaranPersonal::class],
        21 => [\App\Models\DataLapanganIklimPanas::class, \App\Models\DataLapanganIklimDingin::class],
        23 => [\App\Models\DataLapanganKebisingan::class, \App\Models\DataLapanganKebisinganPersonal::class],
        24 => [\App\Models\DataLapanganKebisingan::class, \App\Models\DataLapanganKebisinganPersonal::class],
        25 => [\App\Models\DataLapanganKebisingan::class, \App\Models\DataLapanganKebisinganPersonal::class],
        26 => [\App\Models\DataLapanganKebisingan::class, \App\Models\DataLapanganKebisinganPersonal::class],
        28 => [\App\Models\DataLapanganCahaya::class],
        31 => [\App\Models\DataLapanganEmisiKendaraan::class],
        32 => [\App\Models\DataLapanganEmisiKendaraan::class],
        116 => [\App\Models\DataLapanganEmisiKendaraan::class],
    ];

    private const PARAMETER_SOURCES = [
        \App\Models\Colorimetri::class,
        \App\Models\DebuPersonalHeader::class,
        \App\Models\DirectLainHeader::class,
        \App\Models\DustFallHeader::class,
        \App\Models\EmisiCerobongHeader::class,
        \App\Models\ErgonomiHeader::class,
        \App\Models\GetaranHeader::class,
        \App\Models\Gravimetri::class,
        \App\Models\IklimHeader::class,
        \App\Models\IsokinetikHeader::class,
        \App\Models\KebisinganHeader::class,
        \App\Models\LingkunganHeader::class,
        \App\Models\MedanLmHeader::class,
        \App\Models\MicrobioHeader::class,
        \App\Models\PartikulatHeader::class,
        \App\Models\PencahayaanHeader::class,
        \App\Models\PsikologiHeader::class,
        \App\Models\SinarUvHeader::class,
        \App\Models\Subkontrak::class,
        \App\Models\SwabTestHeader::class,
        \App\Models\Titrimetri::class,
    ];

    public static function syncParameter(Model $source, bool $refreshStatus = true, ?OrderDetail $orderDetail = null): void
    {
        $noSampel = $source->getAttribute('no_sampel');
        if (!$noSampel || !$source->getAttribute('parameter')) {
            return;
        }

        $orderDetail = $orderDetail ?: self::findOrderDetail($noSampel);

        if (!$orderDetail) {
            return;
        }

        // Bypass untuk subkategori Udara Lingkungan Kerja, Udara Lingkungan Hidup / Udara Ambient, dan Emisi Sumber Tidak Bergerak
        // Perkecualian khusus untuk parameter Ergonomi, Legionella, & Gelombang Elektro/Mikro agar tetap diproses
        $isException = $orderDetail->kategori_3 && (
            str_contains(strtolower($orderDetail->kategori_3), 'ergonomi') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'ergonomi') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'psikologi') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'legionella') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'gelombang elektro') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'gelombang mikro')
        );

        if (!$isException && $orderDetail->kategori_3 && (
            str_contains(strtolower($orderDetail->kategori_3), 'lingkungan kerja') ||
            str_contains(strtolower($orderDetail->kategori_3), 'lingkungan hidup') ||
            str_contains(strtolower($orderDetail->kategori_3), 'ambient') ||
            str_contains(strtolower($orderDetail->kategori_3), 'tidak bergerak')
        )) {
            return;
        }

        // Bypass untuk kategori Air
        $kategoriName = self::categoryName($orderDetail->kategori_2);
        if ($kategoriName && mb_strtolower($kategoriName) === 'air') {
            return;
        }

        $headerId = self::upsertHeader($orderDetail);
        if ($headerId === 0) {
            return;
        }
        $parameterLab = self::stringValue($source->getAttribute('parameter'));

        if (self::isParameterSource($source)) {
            if ($parameterLab !== null) {
                $parameterRegulasi = self::findParameterRegulasi(
                    $orderDetail,
                    $parameterLab,
                    $source
                ) ?: '';

                DB::table('ws_final_approval_detail')->updateOrInsert([
                    'ws_final_approval_header_id' => $headerId,
                    'no_sampel' => $noSampel,
                    'parameter_lab' => self::limit($parameterLab, 70),
                ], [
                    'parameter_regulasi' => self::limit($parameterRegulasi, 100),
                    'hasil' => self::extractResult($source),
                ]);
            }
        } else {
            self::deleteParameterDetail($headerId, $parameterLab, $noSampel);
            return;
        }

        if ($refreshStatus) {
            self::refreshApprovalStatus($orderDetail);
        }
    }

    public static function rejectParameter(Model $source): void
    {
        $noSampel = self::stringValue($source->getAttribute('no_sampel'));
        $parameterLab = self::stringValue($source->getAttribute('parameter'));

        if ($noSampel === null || $parameterLab === null) {
            return;
        }

        $orderDetail = self::findOrderDetail($noSampel);
        if (!$orderDetail) {
            return;
        }

        // Bypass untuk subkategori Udara Lingkungan Kerja, Udara Lingkungan Hidup / Udara Ambient, dan Emisi Sumber Tidak Bergerak
        if ($orderDetail->kategori_3 && (
            str_contains(strtolower($orderDetail->kategori_3), 'lingkungan kerja') ||
            str_contains(strtolower($orderDetail->kategori_3), 'lingkungan hidup') ||
            str_contains(strtolower($orderDetail->kategori_3), 'ambient') ||
            str_contains(strtolower($orderDetail->kategori_3), 'tidak bergerak')
        )) {
            return;
        }

        // Bypass untuk kategori Air
        $kategoriName = self::categoryName($orderDetail->kategori_2);
        if ($kategoriName && mb_strtolower($kategoriName) === 'air') {
            return;
        }

        self::deleteParameterDetail(self::upsertHeader($orderDetail), $parameterLab, $noSampel);
    }

    public static function finalizeSample(OrderDetail $orderDetail, bool $approved, ?string $approvedBy = null): void
    {
        // Bypass untuk subkategori Udara Lingkungan Kerja, Udara Lingkungan Hidup / Udara Ambient, dan Emisi Sumber Tidak Bergerak
        // Perkecualian khusus untuk parameter Ergonomi, Legionella, & Gelombang Elektro/Mikro agar tetap diproses
        $isException = $orderDetail->kategori_3 && (
            str_contains(strtolower($orderDetail->kategori_3), 'ergonomi') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'ergonomi') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'psikologi') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'legionella') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'gelombang elektro') ||
            str_contains(strtolower((string)$orderDetail->parameter), 'gelombang mikro')
        );

        if (!$isException && $orderDetail->kategori_3 && (
            str_contains(strtolower($orderDetail->kategori_3), 'lingkungan kerja') ||
            str_contains(strtolower($orderDetail->kategori_3), 'lingkungan hidup') ||
            str_contains(strtolower($orderDetail->kategori_3), 'ambient') ||
            str_contains(strtolower($orderDetail->kategori_3), 'tidak bergerak')
        )) {
            return;
        }

        // Bypass untuk kategori Air
        $kategoriName = self::categoryName($orderDetail->kategori_2);
        if ($kategoriName && mb_strtolower($kategoriName) === 'air') {
            return;
        }

        $headerId = self::upsertHeader($orderDetail);
        if ($headerId === 0) {
            return;
        }

        if (!$approved) {
            // Header disimpan per LHP, jadi reject satu sampel hanya boleh menghapus detail sampel itu.
            DB::table('ws_final_approval_detail')
                ->where('ws_final_approval_header_id', $headerId)
                ->where('no_sampel', $orderDetail->no_sampel)
                ->delete();

            // TQC membaca snapshot lewat header is_approved = 1. Sampel lain yang masih di TQC
            // harus tetap bisa dibaca selama detailnya masih ada.
            $remaining = OrderDetail::where('cfr', $orderDetail->cfr)
                ->where('is_active', true)
                ->whereIn('status', [1, 2])
                ->exists();

            if (!$remaining) {
                DB::table('ws_final_approval_header')
                    ->where('id', $headerId)
                    ->update([
                        'is_approved' => 0,
                        'approved_by' => null,
                        'approved_at' => null,
                    ]);
            }

            return;
        }

        self::syncApprovedParameters($orderDetail->no_sampel, $orderDetail);
        self::syncAirFieldParameters($orderDetail);
        self::syncEmisiKendaraanFieldParameters($orderDetail);

        self::refreshApprovalStatus($orderDetail, $approvedBy);
    }

    public static function parameterSourceClasses(): array
    {
        return self::PARAMETER_SOURCES;
    }

    public static function repairEmptyDetailResults(array $options = []): array
    {
        $dryRun = filter_var($options['dry_run'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $limit = (int) ($options['limit'] ?? 0);
        $noSampel = self::stringValue($options['no_sampel'] ?? null);
        $categoryFilter = self::stringValue($options['category'] ?? null);

        $summary = [
            'checked' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'missing_order_detail' => 0,
            'missing_source' => 0,
            'empty_result' => 0,
            'errors' => 0,
            'dry_run' => $dryRun,
        ];
        $changes = [];
        $skipped = [];
        $errors = [];

        $query = DB::table('ws_final_approval_detail as d')
            ->join('ws_final_approval_header as h', 'h.id', '=', 'd.ws_final_approval_header_id')
            ->select([
                'd.id',
                'd.ws_final_approval_header_id',
                'd.no_sampel',
                'd.parameter_lab',
                'd.parameter_regulasi',
                'd.hasil',
                'h.kategori',
                'h.no_sampel as header_no_sampel',
            ])
            ->where(function ($query) {
                $query->where('d.hasil', '[]')
                    ->orWhereRaw("TRIM(COALESCE(d.hasil, '')) = '[]'");
            })
            ->orderBy('d.id');

        if ($noSampel !== null) {
            $query->where('d.no_sampel', $noSampel);
        }

        if ($categoryFilter !== null) {
            $query->where('h.kategori', $categoryFilter);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        foreach ($query->get() as $detail) {
            $summary['checked']++;

            try {
                $orderDetail = self::findOrderDetail($detail->no_sampel);
                if (!$orderDetail) {
                    $summary['missing_order_detail']++;
                    $skipped[] = self::repairMessage($detail, 'order_detail tidak ditemukan');
                    continue;
                }

                $repair = self::resolveRepairResultForDetail($detail, $orderDetail);
                if (!$repair['source_found']) {
                    $summary['missing_source']++;
                    $skipped[] = self::repairMessage($detail, 'source approved tidak ditemukan');
                    continue;
                }

                if ($repair['hasil'] === null || $repair['hasil'] === '') {
                    $summary['empty_result']++;
                    $skipped[] = self::repairMessage($detail, 'hasil source masih kosong');
                    continue;
                }

                $newResult = self::limit((string) $repair['hasil'], 50);
                $changes[] = [
                    'detail_id' => $detail->id,
                    'no_sampel' => $detail->no_sampel,
                    'parameter_lab' => $detail->parameter_lab,
                    'kategori' => self::categoryName($orderDetail->kategori_2) ?: $detail->kategori,
                    'source' => $repair['source'],
                    'before' => $detail->hasil,
                    'after' => $newResult,
                ];

                if (!$dryRun) {
                    DB::table('ws_final_approval_detail')
                        ->where('id', $detail->id)
                        ->update(['hasil' => $newResult]);
                }

                $summary['updated']++;
            } catch (\Throwable $e) {
                $summary['errors']++;
                $errors[] = [
                    'detail_id' => $detail->id,
                    'no_sampel' => $detail->no_sampel,
                    'parameter_lab' => $detail->parameter_lab,
                    'message' => $e->getMessage(),
                ];
            }
        }

        $summary['unchanged'] = max(0, $summary['checked']
            - $summary['updated']
            - $summary['missing_order_detail']
            - $summary['missing_source']
            - $summary['empty_result']
            - $summary['errors']);

        return [
            'summary' => $summary,
            'changes' => array_slice($changes, 0, 100),
            'skipped' => array_slice($skipped, 0, 100),
            'errors' => array_slice($errors, 0, 100),
        ];
    }

    private static function resolveRepairResultForDetail($detail, OrderDetail $orderDetail): array
    {
        $category = self::categoryName($orderDetail->kategori_2) ?: $detail->kategori;
        $sources = self::parameterSources($category);

        foreach ($sources as $modelClass) {
            $source = self::findApprovedSourceForDetail($modelClass, $detail);
            if (!$source) {
                continue;
            }

            $hasil = self::extractResult($source, $orderDetail);
            if ($hasil !== null && $hasil !== '') {
                $hasil = self::stringValue($hasil);
                if ($hasil !== null && !self::rejectPlaceholderResult($hasil)) {
                    return [
                        'source_found' => true,
                        'source' => class_basename($modelClass),
                        'hasil' => $hasil,
                    ];
                }
            }

            return [
                'source_found' => true,
                'source' => class_basename($modelClass),
                'hasil' => null,
            ];
        }

        return [
            'source_found' => false,
            'source' => null,
            'hasil' => null,
        ];
    }

    private static function findApprovedSourceForDetail(string $modelClass, $detail): ?Model
    {
        if (!class_exists($modelClass)) {
            return null;
        }

        $model = new $modelClass();
        $table = $model->getTable();
        if (!self::hasColumnCached($table, 'no_sampel') || !self::hasColumnCached($table, 'parameter')) {
            return null;
        }

        $approvalColumn = self::approvalColumn($table);
        if ($approvalColumn === null) {
            return null;
        }

        $query = $modelClass::where('no_sampel', $detail->no_sampel)
            ->where($approvalColumn, 1);

        if (self::hasColumnCached($table, 'is_active')) {
            $query->where('is_active', true);
        }

        $parameterLab = self::stringValue($detail->parameter_lab);
        if ($parameterLab !== null) {
            $exact = (clone $query)->where('parameter', $parameterLab)->orderByDesc('id')->first();
            if ($exact instanceof Model) {
                return $exact;
            }
        }

        $normalizedTarget = self::normalizeParameter($parameterLab);
        return $query->orderByDesc('id')
            ->get()
            ->first(function (Model $source) use ($normalizedTarget) {
                return self::normalizeParameter($source->getAttribute('parameter')) === $normalizedTarget;
            });
    }

    private static function repairMessage($detail, string $reason): array
    {
        return [
            'detail_id' => $detail->id,
            'no_sampel' => $detail->no_sampel,
            'parameter_lab' => $detail->parameter_lab,
            'reason' => $reason,
        ];
    }
    public static function finalizeLhpFromLhpTables(OrderDetail $orderDetail, bool $approved, ?string $approvedBy = null): void
    {
        $headerId = self::upsertHeader($orderDetail);

        if (!$approved) {
            DB::table('ws_final_approval_detail')
                ->where('ws_final_approval_header_id', $headerId)
                ->delete();

            DB::table('ws_final_approval_header')
                ->where('id', $headerId)
                ->update([
                    'is_approved' => 0,
                    'approved_by' => null,
                    'approved_at' => null,
                ]);

            return;
        }

        $orderDetails = self::lhpOrderDetails($orderDetail);

        // Eager load semua relasi LHP untuk performa maksimal (menghindari N+1 query)
        $orderDetails->load([
            'lhps_air',
            'lhps_padatan',
            'lhps_emisi',
            'lhps_emisi_c',
            'lhps_emisi_isokinetik',
            'lhps_getaran',
            'lhps_kebisingan',
            'lhps_kebisingan_personal',
            'lhps_ling',
            'lhps_medanlm',
            'lhps_pencahayaan',
            'lhps_sinaruv',
            'lhps_iklim',
            'lhps_swab_udara',
            'lhps_microbiologi'
        ]);

        $lhpRelations = [
            'lhps_air' => ['detail' => 'lhpsAirDetail', 'custom' => 'lhpsAirCustom'],
            'lhps_padatan' => ['detail' => 'lhpsPadatanDetail', 'custom' => 'lhpsPadatanCustom'],
            'lhps_emisi' => ['detail' => 'lhpsEmisiDetail', 'custom' => null],
            'lhps_emisi_c' => ['detail' => 'lhpsEmisiCDetail', 'custom' => null],
            'lhps_emisi_isokinetik' => ['detail' => 'lhpsEmisiIsokinetikDetail', 'custom' => null],
            'lhps_getaran' => ['detail' => 'lhpsGetaranDetail', 'custom' => null],
            'lhps_kebisingan' => ['detail' => 'lhpsKebisinganDetail', 'custom' => null],
            'lhps_kebisingan_personal' => ['detail' => 'lhpsKebisinganPersonalDetail', 'custom' => null],
            'lhps_ling' => ['detail' => 'lhpsLingDetail', 'custom' => null],
            'lhps_medanlm' => ['detail' => 'lhpsMedanLMDetail', 'custom' => null],
            'lhps_pencahayaan' => ['detail' => 'lhpsPencahayaanDetail', 'custom' => null],
            'lhps_sinaruv' => ['detail' => 'lhpsSinarUVDetail', 'custom' => null],
            'lhps_iklim' => ['detail' => 'lhpsIklimDetail', 'custom' => null],
            'lhps_swab_udara' => ['detail' => 'lhpsSwabTesDetail', 'custom' => null],
            'lhps_microbiologi' => ['detail' => 'lhpsMicrobiologiDetailSampel', 'custom' => null],
        ];

        $orderDetails->each(function (OrderDetail $detail) use ($headerId, $lhpRelations) {
            foreach ($lhpRelations as $relationName => $config) {
                $lhpHeader = $detail->{$relationName};
                if (!$lhpHeader) {
                    continue;
                }

                $detailRelation = $config['detail'];
                $lhpDetails = $lhpHeader->{$detailRelation} ?? collect();
                $insertedParams = [];

                foreach ($lhpDetails as $lhpDetail) {
                    // Filter berdasarkan no_sampel jika kolom no_sampel tersedia di data detail
                    $lhpDetailNoSampel = $lhpDetail->no_sampel ?? null;
                    if ($lhpDetailNoSampel !== null && trim((string)$lhpDetailNoSampel) !== '' && trim((string)$lhpDetailNoSampel) !== trim((string)$detail->no_sampel)) {
                        continue;
                    }

                    $parameterLab = $lhpDetail->parameter_lab
                        ?? $lhpDetail->parameter
                        ?? $lhpDetail->param
                        ?? $lhpDetail->parameter_uji
                        ?? null;

                    if ($parameterLab === null || trim((string)$parameterLab) === '') {
                        $paramsArray = self::arrayValue($detail->parameter);
                        if (!empty($paramsArray)) {
                            $firstParam = $paramsArray[0];
                            if (str_contains($firstParam, ';')) {
                                $parameterLab = explode(';', $firstParam)[1];
                            } else {
                                $parameterLab = $firstParam;
                            }
                        }
                    }

                    $hasil = null;
                    if (isset($lhpDetail->hasil_terkoreksi) && trim((string)$lhpDetail->hasil_terkoreksi) !== '' && trim((string)$lhpDetail->hasil_terkoreksi) !== '-') {
                        $hasil = $lhpDetail->hasil_terkoreksi;
                    } elseif (isset($lhpDetail->terkoreksi) && trim((string)$lhpDetail->terkoreksi) !== '' && trim((string)$lhpDetail->terkoreksi) !== '-') {
                        $hasil = $lhpDetail->terkoreksi;
                    } elseif (isset($lhpDetail->hasil_uji) && trim((string)$lhpDetail->hasil_uji) !== '' && trim((string)$lhpDetail->hasil_uji) !== '-') {
                        $hasil = $lhpDetail->hasil_uji;
                    } elseif (isset($lhpDetail->C) && trim((string)$lhpDetail->C) !== '' && trim((string)$lhpDetail->C) !== '-') {
                        $hasil = $lhpDetail->C;
                    } elseif (isset($lhpDetail->hasil) && trim((string)$lhpDetail->hasil) !== '' && trim((string)$lhpDetail->hasil) !== '-') {
                        $hasil = $lhpDetail->hasil;
                    } else {
                        $hasil = $lhpDetail->hasil_terkoreksi
                            ?? $lhpDetail->terkoreksi
                            ?? $lhpDetail->hasil_uji
                            ?? $lhpDetail->C
                            ?? $lhpDetail->hasil
                            ?? '';
                    }

                    if ($hasil !== null && $hasil !== '') {
                        $decoded = json_decode($hasil, true);
                        if (is_array($decoded)) {
                            $hasil = reset($decoded);
                        }
                    } else {
                        $hasil = '';
                    }

                    if (!$parameterLab) {
                        continue;
                    }

                    $parameterRegulasi = self::findParameterRegulasi($detail, $parameterLab) ?: '';

                    DB::table('ws_final_approval_detail')->updateOrInsert([
                        'ws_final_approval_header_id' => $headerId,
                        'no_sampel' => $detail->no_sampel,
                        'parameter_lab' => self::limit($parameterLab, 70),
                    ], [
                        'no_sampel' => $detail->no_sampel,
                        'parameter_regulasi' => self::limit($parameterRegulasi, 100),
                        'hasil' => $hasil,
                    ]);

                    $insertedParams[strtolower(trim($parameterLab))] = true;
                }

                if (!empty($config['custom'])) {
                    $customRelation = $config['custom'];
                    $lhpCustoms = $lhpHeader->{$customRelation} ?? collect();

                    foreach ($lhpCustoms as $lhpCustom) {
                        // Filter berdasarkan no_sampel jika kolom no_sampel tersedia di data kustom
                        $lhpCustomNoSampel = $lhpCustom->no_sampel ?? null;
                        if ($lhpCustomNoSampel !== null && trim((string)$lhpCustomNoSampel) !== '' && trim((string)$lhpCustomNoSampel) !== trim((string)$detail->no_sampel)) {
                            continue;
                        }

                        $parameterLab = $lhpCustom->parameter_lab
                            ?? $lhpCustom->parameter
                            ?? $lhpCustom->param
                            ?? $lhpCustom->parameter_uji
                            ?? null;

                        if ($parameterLab === null || trim((string)$parameterLab) === '') {
                            $paramsArray = self::arrayValue($detail->parameter);
                            if (!empty($paramsArray)) {
                                $firstParam = $paramsArray[0];
                                if (str_contains($firstParam, ';')) {
                                    $parameterLab = explode(';', $firstParam)[1];
                                } else {
                                    $parameterLab = $firstParam;
                                }
                            }
                        }

                        $hasil = null;
                        if (isset($lhpCustom->hasil_terkoreksi) && trim((string)$lhpCustom->hasil_terkoreksi) !== '' && trim((string)$lhpCustom->hasil_terkoreksi) !== '-') {
                            $hasil = $lhpCustom->hasil_terkoreksi;
                        } elseif (isset($lhpCustom->terkoreksi) && trim((string)$lhpCustom->terkoreksi) !== '' && trim((string)$lhpCustom->terkoreksi) !== '-') {
                            $hasil = $lhpCustom->terkoreksi;
                        } elseif (isset($lhpCustom->hasil_uji) && trim((string)$lhpCustom->hasil_uji) !== '' && trim((string)$lhpCustom->hasil_uji) !== '-') {
                            $hasil = $lhpCustom->hasil_uji;
                        } elseif (isset($lhpCustom->C) && trim((string)$lhpCustom->C) !== '' && trim((string)$lhpCustom->C) !== '-') {
                            $hasil = $lhpCustom->C;
                        } elseif (isset($lhpCustom->hasil) && trim((string)$lhpCustom->hasil) !== '' && trim((string)$lhpCustom->hasil) !== '-') {
                            $hasil = $lhpCustom->hasil;
                        } else {
                            $hasil = $lhpCustom->hasil_terkoreksi
                                ?? $lhpCustom->terkoreksi
                                ?? $lhpCustom->hasil_uji
                                ?? $lhpCustom->C
                                ?? $lhpCustom->hasil
                                ?? '';
                        }

                        if ($hasil !== null && $hasil !== '') {
                            $decoded = json_decode($hasil, true);
                            if (is_array($decoded)) {
                                $hasil = reset($decoded);
                            }
                        } else {
                            $hasil = '';
                        }

                        if (!$parameterLab) {
                            continue;
                        }

                        // Jika nama parameter sudah dimasukkan dari detail utama, lewati data custom ini
                        $paramKey = strtolower(trim($parameterLab));
                        if (isset($insertedParams[$paramKey])) {
                            continue;
                        }

                        $parameterRegulasi = self::findParameterRegulasi($detail, $parameterLab) ?: '';

                        DB::table('ws_final_approval_detail')->updateOrInsert([
                            'ws_final_approval_header_id' => $headerId,
                            'no_sampel' => $detail->no_sampel,
                            'parameter_lab' => self::limit($parameterLab, 70),
                        ], [
                            'no_sampel' => $detail->no_sampel,
                            'parameter_regulasi' => self::limit($parameterRegulasi, 100),
                            'hasil' => $hasil,
                        ]);
                    }
                }
            }

            // Penanganan Ergonomi
            $isErgonomi = false;
            if ($detail->kategori_3 && str_contains(strtolower($detail->kategori_3), 'ergonomi')) {
                $isErgonomi = true;
            } elseif ($detail->kategori_2 && str_contains(strtolower($detail->kategori_2), 'ergonomi')) {
                $isErgonomi = true;
            }

            if ($isErgonomi) {
                $paramsArray = self::arrayValue($detail->parameter);

                // Fallback jika array parameter di order detail kosong, coba cari di lhps_ergonomi_header
                if (empty($paramsArray) && class_exists(\App\Models\LhpsErgonomiHeader::class)) {
                    $ergonomiHeader = \App\Models\LhpsErgonomiHeader::where('no_sampel', $detail->no_sampel)
                        ->where('is_active', true)
                        ->first();
                    if ($ergonomiHeader) {
                        $ergonomiDetails = $ergonomiHeader->lhpsErgonomiDetail ?? collect();
                        foreach ($ergonomiDetails as $eDetail) {
                            $paramName = $eDetail->parameter_lab ?? $eDetail->parameter ?? $eDetail->param ?? $eDetail->parameter_uji;
                            if ($paramName) {
                                $paramsArray[] = $paramName;
                            }
                        }
                    }
                }

                foreach ($paramsArray as $paramRaw) {
                    $parameterLab = $paramRaw;
                    if (str_contains($paramRaw, ';')) {
                        $parameterLab = explode(';', $paramRaw)[1];
                    }

                    if (!$parameterLab || trim((string)$parameterLab) === '') {
                        continue;
                    }

                    $parameterRegulasi = self::findParameterRegulasi($detail, $parameterLab) ?: '';
                    $hasil = 'Sudah dianalisa';

                    DB::table('ws_final_approval_detail')->updateOrInsert([
                        'ws_final_approval_header_id' => $headerId,
                        'no_sampel' => $detail->no_sampel,
                        'parameter_lab' => self::limit($parameterLab, 70),
                    ], [
                        'no_sampel' => $detail->no_sampel,
                        'parameter_regulasi' => self::limit($parameterRegulasi, 100),
                        'hasil' => $hasil,
                    ]);
                }
            }
        });

        $orderDetails->each(function (OrderDetail $detail) use ($headerId) {
            self::syncAirFieldParametersToHeader($headerId, $detail);
        });

        self::refreshApprovalStatusFromDetailsFromHistory($headerId, $orderDetails, $orderDetail->cfr);
    }

    private static function refreshApprovalStatusFromDetailsFromHistory(int $headerId, $orderDetails, ?string $noLhp): void
    {
        $required = $orderDetails
            ->flatMap(function (OrderDetail $detail) {
                return collect(self::arrayValue($detail->parameter))
                    ->map(function ($parameter) use ($detail) {
                        return self::sampleParameterKey($detail->no_sampel, $parameter);
                    });
            })
            ->filter()
            ->unique()
            ->values();

        $approved = DB::table('ws_final_approval_detail')
            ->where('ws_final_approval_header_id', $headerId)
            ->get(['no_sampel', 'parameter_lab'])
            ->map(function ($detail) {
                return self::sampleParameterKey($detail->no_sampel, $detail->parameter_lab);
            })
            ->filter()
            ->unique()
            ->values();

        $complete = $required->isNotEmpty()
            && $required->diff($approved)->isEmpty();

        $approvedBy = null;
        $approvedAt = null;

        $sampleAndLhpNumbers = $orderDetails->pluck('no_sampel')
            ->merge($orderDetails->pluck('cfr'))
            ->filter()
            ->unique()
            ->all();

        $history = null;
        if (!empty($sampleAndLhpNumbers)) {
            $history = DB::table('history_app_reject')
                ->where(function ($query) use ($sampleAndLhpNumbers) {
                    $query->whereIn('no_sampel', $sampleAndLhpNumbers)
                        ->orWhereIn('no_lhp', $sampleAndLhpNumbers);
                })
                ->where('status', 'approve')
                ->where('menu', 'like', '%WS Final%')
                ->orderBy('id', 'desc')
                ->first();
        }

        if ($history) {
            $approvedBy = $history->approved_by;
            $approvedAt = $history->approved_at;
        } elseif ($complete) {
            $approvedBy = 'system';
            $approvedAt = Carbon::now()->format('Y-m-d H:i:s');
        }

        DB::table('ws_final_approval_header')
            ->where('id', $headerId)
            ->update([
                'is_approved' => $complete ? 1 : 0,
                'approved_by' => self::limit($approvedBy, 100),
                'approved_at' => $approvedAt,
            ]);
    }

    private static function lhpOrderDetails(OrderDetail $orderDetail)
    {
        $cfr = $orderDetail->cfr;

        if ($cfr !== null && $cfr !== '') {
            return OrderDetail::where('cfr', $cfr)
                ->where('is_active', true)
                ->get();
        }

        return collect([$orderDetail]);
    }

    private static function sampleParameterKey(?string $noSampel, ?string $parameter): string
    {
        $noSampel = trim((string) $noSampel);
        $parameter = self::normalizeParameter($parameter);

        return "{$noSampel}#{$parameter}";
    }

    public static function finalizeLhp(OrderDetail $orderDetail, bool $approved, ?string $approvedBy = null): void
    {
        $headerId = self::upsertHeader($orderDetail);

        if (!$approved) {
            DB::table('ws_final_approval_detail')
                ->where('ws_final_approval_header_id', $headerId)
                ->delete();

            DB::table('ws_final_approval_header')
                ->where('id', $headerId)
                ->update([
                    'is_approved' => 0,
                    'approved_by' => null,
                    'approved_at' => null,
                ]);

            return;
        }

        $orderDetails = self::lhpOrderDetails($orderDetail);
        $detailsBySample = $orderDetails->keyBy('no_sampel');
        $samples = $detailsBySample->keys()->filter()->values();

        foreach (self::PARAMETER_SOURCES as $modelClass) {
            if (!class_exists($modelClass)) {
                continue;
            }

            $model = new $modelClass();
            $table = $model->getTable();

            if (!Schema::hasColumn($table, 'no_sampel') || !Schema::hasColumn($table, 'parameter')) {
                continue;
            }

            $approvalColumn = self::approvalColumn($table);
            if ($approvalColumn === null) {
                continue;
            }

            $query = $modelClass::whereIn('no_sampel', $samples)
                ->where($approvalColumn, 1);

            if (Schema::hasColumn($table, 'is_active')) {
                $query->where('is_active', true);
            }

            $query->get()->each(function (Model $source) use ($headerId, $detailsBySample) {
                self::upsertDetailFromSource($headerId, $detailsBySample, $source);
            });
        }

        $orderDetails->each(function (OrderDetail $detail) use ($headerId) {
            self::syncAirFieldParametersToHeader($headerId, $detail);
        });

        self::refreshApprovalStatusFromDetails($headerId, $orderDetails, $approvedBy);
    }

    public static function finalizeSamples(iterable $orderDetails, bool $approved, ?string $approvedBy = null): void
    {
        foreach ($orderDetails as $orderDetail) {
            if ($orderDetail instanceof OrderDetail) {
                self::finalizeSample($orderDetail, $approved, $approvedBy);
            }
        }
    }

    public static function progressBySample(iterable $orderDetails): array
    {
        $orderDetails = collect($orderDetails)
            ->filter(function ($orderDetail) {
                return $orderDetail instanceof OrderDetail && $orderDetail->no_sampel;
            })
            ->values();

        if ($orderDetails->isEmpty()) {
            return [];
        }

        $approvedBySample = collect();
        $onlyKpgi = $orderDetails->every(function ($orderDetail) {
            return self::kpgiCategoryId($orderDetail) !== null;
        });

        if (!$onlyKpgi) {
            $thisSources = self::progressParameterSources($orderDetails);
            self::fillApprovedParameters($orderDetails, $thisSources, $approvedBySample);
        }

        $fieldSamples = self::kpgiFieldSamples($orderDetails);

        return $orderDetails->mapWithKeys(function (OrderDetail $orderDetail) use ($approvedBySample, $fieldSamples) {
            $kpgiCategoryId = self::kpgiCategoryId($orderDetail);

            if ($kpgiCategoryId !== null) {
                $sampleKey = $kpgiCategoryId . '|' . $orderDetail->no_sampel;
                $tested = isset($fieldSamples[$sampleKey]) ? 1 : 0;

                return [
                    $orderDetail->no_sampel => [
                        'tested' => $tested,
                        'total' => 1,
                        'is_complete' => $tested === 1,
                    ],
                ];
            }

            $required = collect(self::arrayValue($orderDetail->parameter))
                ->map(function ($parameter) {
                    return self::normalizeParameter($parameter);
                })
                ->filter()
                ->unique()
                ->values();

            $approved = collect($approvedBySample->get($orderDetail->no_sampel, []))
                ->map(function ($parameter) {
                    return self::normalizeParameter($parameter);
                })
                ->filter()
                ->unique()
                ->values();

            $tested = $required->intersect($approved)->count();
            $total = $required->count();

            return [
                $orderDetail->no_sampel => [
                    'tested' => $tested,
                    'total' => $total,
                    'is_complete' => $total > 0 && $tested === $total,
                ],
            ];
        })->all();
    }

    private static function progressParameterSources($orderDetails)
    {
        $isLingkunganKerja = $orderDetails->contains(function ($orderDetail) {
            return $orderDetail->kategori_3 && (
                str_contains(strtolower($orderDetail->kategori_3), 'lingkungan kerja') ||
                str_contains(strtolower($orderDetail->kategori_3), 'lingkungan hidup') ||
                str_contains(strtolower($orderDetail->kategori_3), 'ambient') ||
                str_contains(strtolower($orderDetail->kategori_3), 'tidak bergerak') ||
                str_contains(strtolower($orderDetail->kategori_3), 'isokinetik')
            );
        });

        $categories = $orderDetails->map(function ($orderDetail) {
            return self::categoryName($orderDetail->kategori_2);
        })->filter()->unique()->values();

        $sources = collect();
        if ($categories->isEmpty()) {
            $sources = collect(self::PARAMETER_SOURCES);
        } else {
            foreach ($categories as $category) {
                $sources = $sources->concat(self::parameterSources($category));
            }
            $sources = $sources->unique()->values();
        }

        return [$sources, $isLingkunganKerja];
    }

    private static function fillApprovedParameters($orderDetails, array $sourceMeta, $approvedBySample): void
    {
        [$sources, $isLingkunganKerja] = $sourceMeta;
        $noSampel = $orderDetails->pluck('no_sampel')->unique()->values();

        foreach ($sources as $modelClass) {
            if (!class_exists($modelClass)) {
                continue;
            }

            $model = new $modelClass();
            $table = $model->getTable();

            if (!self::hasColumnCached($table, 'no_sampel') || !self::hasColumnCached($table, 'parameter')) {
                continue;
            }

            $approvalColumn = self::approvalColumn($table, $isLingkunganKerja);
            if ($approvalColumn === null) {
                continue;
            }

            $query = $modelClass::whereIn('no_sampel', $noSampel)
                ->where($approvalColumn, 1);

            if (self::hasColumnCached($table, 'is_active')) {
                $query->where('is_active', true);
            }

            $query->get(['no_sampel', 'parameter'])
                ->each(function (Model $source) use ($approvedBySample) {
                    $sample = $source->getAttribute('no_sampel');
                    $parameters = $approvedBySample->get($sample, []);
                    $parameters[] = $source->getAttribute('parameter');
                    $approvedBySample->put($sample, $parameters);
                });
        }

        app(HasilDirectUdaraReader::class)->reconcileProgress($orderDetails, $approvedBySample);
        app(\App\Services\WsFinalUdaraLingkunganHasilService::class)->mergeProgress($orderDetails, $approvedBySample);
    }

    private static function kpgiFieldSamples($orderDetails): array
    {
        $fieldSamples = [];
        $pending = [];

        foreach ($orderDetails as $orderDetail) {
            if (!$orderDetail instanceof OrderDetail || !$orderDetail->no_sampel) {
                continue;
            }

            $categoryId = self::kpgiCategoryId($orderDetail);
            if ($categoryId === null) {
                continue;
            }

            foreach (self::KPGI_FIELD_SOURCES[$categoryId] ?? [] as $modelClass) {
                $pending[$modelClass][$categoryId][$orderDetail->no_sampel] = $orderDetail->no_sampel;
            }
        }

        foreach ($pending as $modelClass => $samplesByCategory) {
            if (!class_exists($modelClass)) {
                continue;
            }

            $model = new $modelClass();
            $table = $model->getTable();

            if (!self::hasColumnCached($table, 'no_sampel')) {
                continue;
            }

            $samples = collect($samplesByCategory)->flatten()->filter()->unique()->values();
            if ($samples->isEmpty()) {
                continue;
            }

            $query = $modelClass::whereIn('no_sampel', $samples);
            if (self::hasColumnCached($table, 'is_active')) {
                $query->where('is_active', true);
            }

            $found = $query->pluck('no_sampel')->flip();
            foreach ($samplesByCategory as $categoryId => $categorySamples) {
                foreach ($categorySamples as $sample) {
                    if ($found->has($sample)) {
                        $fieldSamples[$categoryId . '|' . $sample] = true;
                    }
                }
            }
        }

        return $fieldSamples;
    }

    private static function kpgiCategoryId(OrderDetail $orderDetail): ?int
    {
        $categoryId = self::numericValue(strtok((string) $orderDetail->kategori_3, '-'));

        return $categoryId !== null && array_key_exists($categoryId, self::KPGI_FIELD_SOURCES)
            ? $categoryId
            : null;
    }

    public static function applyEmisiYearMonthSort(iterable $rows, $filterYear)
    {
        $rows = collect($rows)->values();
        $filterYear = (int) $filterYear;
        $currentYear = (int) date('Y');
        $currentMonth = (int) date('n');

        if ($filterYear === $currentYear) {
            $monthPriority = [$currentMonth => 0];
            $priority = 1;
            for ($month = 1; $month <= 12; $month++) {
                if ($month !== $currentMonth) {
                    $monthPriority[$month] = $priority++;
                }
            }
        } else {
            $monthPriority = [];
            for ($month = 1; $month <= 12; $month++) {
                $monthPriority[$month] = $month;
            }
        }

        return $rows->map(function ($row) use ($monthPriority) {
            $timestamp = strtotime($row->tanggal_sampling ?? '');
            $month = $timestamp ? (int) date('n', $timestamp) : 99;
            $row->month_sort = $monthPriority[$month] ?? 99;

            return $row;
        })->values();
    }

    public static function appendProgressAndFilter(iterable $rows, $request)
    {
        $rows = collect($rows)->values();

        if ($rows->isNotEmpty()) {
            $firstRow = $rows->first();
            $kategori2 = isset($firstRow->kategori_2) ? strtolower($firstRow->kategori_2) : '';
            $kategori3 = isset($firstRow->kategori_3) ? strtolower($firstRow->kategori_3) : '';

            // Bypass subkategori yang dilarang diotak-atik karena sudah produksi
            // Perkecualian khusus untuk parameter Ergonomi & Gelombang Elektro agar tetap dihitung progress CFR-nya
            $isBypassedSubcategory = (
                str_contains($kategori3, 'lingkungan kerja') ||
                str_contains($kategori3, 'lingkungan hidup') ||
                str_contains($kategori3, 'ambient') ||
                str_contains($kategori3, 'tidak bergerak') ||
                str_contains($kategori3, 'isokinetik')
            ) && !(
                str_contains($kategori3, 'ergonomi') ||
                str_contains(strtolower($firstRow->parameter ?? ''), 'ergonomi') ||
                str_contains(strtolower($firstRow->parameter ?? ''), 'gelombang elektro')
            );

            // Cek apakah ini kategori Udara atau Emisi yang di-group per CFR/LHP dan bukan subkategori bypass
            $isGroupedByCfr = (str_contains($kategori2, 'udara') || str_contains($kategori2, 'emisi')) && !$isBypassedSubcategory;

            if ($isGroupedByCfr) {
                // Ambil semua cfr unik dari rows
                $cfrs = $rows->pluck('cfr')->filter()->unique()->values();

                // Tarik semua order_detail untuk cfr tersebut yang is_active = 1 dan status = 0
                // (tanpa memedulikan tanggal_terima null atau tidak)
                $allOrderDetails = OrderDetail::whereIn('cfr', $cfrs)
                    ->where('is_active', true)
                    ->where('status', 0)
                    ->get([
                        'id',
                        'cfr',
                        'no_order',
                        'no_sampel',
                        'nama_perusahaan',
                        'tanggal_sampling',
                        'tanggal_terima',
                        'kategori_2',
                        'kategori_3',
                        'parameter',
                    ]);

                // Kelompokkan order_detail berdasarkan cfr
                $orderDetailsByCfr = $allOrderDetails->groupBy('cfr');

                // Update no_sampel di setiap row agar mencakup seluruh sampel untuk cfr tersebut
                $rows->each(function ($row) use ($orderDetailsByCfr) {
                    $cfr = $row->cfr;
                    if ($cfr && isset($orderDetailsByCfr[$cfr])) {
                        $cfrDetails = $orderDetailsByCfr[$cfr];
                        $row->no_sampel = $cfrDetails->pluck('no_sampel')->unique()->implode(', ');

                        // Update tanggal_sampling dan tanggal_terima agar mencakup seluruh sampel CFR
                        $row->tanggal_sampling = $cfrDetails->pluck('tanggal_sampling')->filter()->unique()->implode(', ');
                        $row->tanggal_terima = $cfrDetails->pluck('tanggal_terima')->filter()->unique()->implode(', ');
                    }
                });

                // Gunakan allOrderDetails untuk menghitung progressBySample
                $orderDetails = $allOrderDetails;
            } else {
                // Default logic untuk kategori lain (seperti Air, Padatan, dan subkategori bypass)
                $samples = $rows
                    ->flatMap(function ($row) {
                        return self::sampleNamesFromRow($row);
                    })
                    ->filter()
                    ->unique()
                    ->values();
                $orderDetails = OrderDetail::whereIn('no_sampel', $samples)
                    ->where('is_active', true)
                    ->get();
            }
        } else {
            $orderDetails = collect();
        }

        $progressBySample = self::progressBySample($orderDetails);

        return $rows->filter(function ($row) use ($progressBySample, $request) {
            $summary = collect(self::sampleNamesFromRow($row))
                ->reduce(function ($carry, $sample) use ($progressBySample) {
                    $progress = $progressBySample[$sample] ?? [
                        'tested' => 0,
                        'total' => 0,
                        'is_complete' => false,
                    ];

                    $carry['tested'] += $progress['tested'];
                    $carry['total'] += $progress['total'];

                    return $carry;
                }, ['tested' => 0, 'total' => 0]);

            $row->progress = $summary['tested'] . ' / ' . $summary['total'];
            $isComplete = $summary['total'] > 0 && $summary['tested'] === $summary['total'];

            if ($request->uji_status === 'lengkap') {
                return $isComplete;
            }

            if ($request->uji_status === 'belum_lengkap') {
                return !$isComplete;
            }

            return true;
        })->values();
    }

    private static function sampleNamesFromRow($row): array
    {
        $value = data_get($row, 'no_sampel');

        if ($value === null || $value === '') {
            return [];
        }

        return collect(explode(',', (string) $value))
            ->map(fn($sample) => trim($sample))
            ->filter()
            ->values()
            ->all();
    }

    private static function upsertHeader(OrderDetail $orderDetail, array $approval = []): int
    {
        if (!self::hasTableCached('ws_final_approval_header')) {
            return 0;
        }

        $row = array_merge([
            'no_order' => self::limit($orderDetail->no_order, 50),
            'no_lhp' => self::limit($orderDetail->cfr, 50),
            'periode' => self::limit($orderDetail->periode, 50),
            'parameter' => self::jsonValue($orderDetail->parameter),
            'kategori' => self::limit(self::categoryName($orderDetail->kategori_2), 70),
            'sub_kategori' => self::limit(self::categoryName($orderDetail->kategori_3), 70),
            'regulasi' => self::jsonValue($orderDetail->regulasi),
            'nama_titik' => self::limit($orderDetail->keterangan_1, 50),
        ], $approval);

        $existing = DB::table('ws_final_approval_header')
            ->where('no_lhp', $orderDetail->cfr)
            ->first();

        if ($existing) {
            DB::table('ws_final_approval_header')
                ->where('id', $existing->id)
                ->update($row);
            return (int) $existing->id;
        }

        return (int) DB::table('ws_final_approval_header')->insertGetId($row);
    }

    private static function findOrderDetail(string $noSampel): ?OrderDetail
    {
        if (!array_key_exists($noSampel, self::$orderDetailCache)) {
            self::$orderDetailCache[$noSampel] = OrderDetail::where('no_sampel', $noSampel)
                ->where('is_active', true)
                ->orderByDesc('id')
                ->first();
        }
        return self::$orderDetailCache[$noSampel];
    }

    private static function deleteParameterDetail(int $headerId, ?string $parameterLab, string $noSampel): void
    {
        if ($headerId === 0 || !self::hasTableCached('ws_final_approval_header')) {
            return;
        }

        if ($parameterLab !== null) {
            DB::table('ws_final_approval_detail')
                ->where('ws_final_approval_header_id', $headerId)
                ->where('no_sampel', $noSampel)
                ->where('parameter_lab', self::limit($parameterLab, 70))
                ->delete();
        }

        DB::table('ws_final_approval_header')
            ->where('id', $headerId)
            ->update([
                'is_approved' => 0,
                'approved_by' => null,
                'approved_at' => null,
            ]);
    }

    private static function isParameterSource(Model $source): bool
    {
        if (!$source->getAttribute('no_sampel') || !$source->getAttribute('parameter')) {
            return false;
        }

        if (array_key_exists('lhps', $source->getAttributes())) {
            return (int) $source->getAttribute('lhps') === 1;
        }

        return (int) $source->getAttribute('is_approve') === 1
            || (int) $source->getAttribute('is_approved') === 1;
    }

    private static function syncApprovedParameters(string $noSampel, ?OrderDetail $orderDetail = null): void
    {
        $orderDetail = $orderDetail ?: self::findOrderDetail($noSampel);
        $category = $orderDetail ? self::categoryName($orderDetail->kategori_2) : null;
        $sources = self::parameterSources($category);

        foreach ($sources as $modelClass) {
            if (!class_exists($modelClass)) {
                continue;
            }

            $model = new $modelClass();
            $table = $model->getTable();

            if (!self::hasColumnCached($table, 'no_sampel') || !self::hasColumnCached($table, 'parameter')) {
                continue;
            }

            $approvalColumn = self::approvalColumn($table);
            if ($approvalColumn === null) {
                continue;
            }

            $modelClass::where('no_sampel', $noSampel)
                ->where($approvalColumn, 1)
                ->get()
                ->each(function (Model $source) use ($orderDetail) {
                    self::syncParameter($source, false, $orderDetail);
                });
        }
    }

    private static function syncAirFieldParameters(OrderDetail $orderDetail): void
    {
        self::syncAirFieldParametersToHeader(self::upsertHeader($orderDetail), $orderDetail);
    }

    private static function syncAirFieldParametersToHeader(int $headerId, OrderDetail $orderDetail): void
    {
        if (mb_strtolower((string) self::categoryName($orderDetail->kategori_2)) !== 'air') {
            return;
        }

        $fieldData = self::approvedAirFieldData($orderDetail->no_sampel);
        if (!$fieldData) {
            return;
        }

        $headerId = self::upsertHeader($orderDetail);
        if ($headerId === 0) {
            return;
        }

        foreach (self::airFieldParameterValues($orderDetail, $fieldData) as $parameterLab => $result) {
            DB::table('ws_final_approval_detail')->updateOrInsert([
                'ws_final_approval_header_id' => $headerId,
                'no_sampel' => $orderDetail->no_sampel,
                'parameter_lab' => self::limit($parameterLab, 70),
            ], [
                'parameter_regulasi' => self::limit(
                    self::findParameterRegulasi($orderDetail, $parameterLab) ?: '',
                    100
                ),
                'hasil' => $result,
            ]);
        }
    }

    private static function syncEmisiKendaraanFieldParameters(OrderDetail $orderDetail): void
    {
        self::syncEmisiKendaraanFieldParametersToHeader(self::upsertHeader($orderDetail), $orderDetail);
    }

    private static function syncEmisiKendaraanFieldParametersToHeader(int $headerId, OrderDetail $orderDetail): void
    {
        $category = self::categoryName($orderDetail->kategori_2);
        if (mb_strtolower((string) $category) !== 'emisi') {
            return;
        }

        $subKategori = self::categoryName($orderDetail->kategori_3);
        $normalizedSub = mb_strtolower((string) $subKategori);
        if (!str_contains($normalizedSub, 'kendaraan') && !str_contains($normalizedSub, 'bergerak')) {
            return;
        }

        $fieldData = \App\Models\DataLapanganEmisiKendaraan::where('no_sampel', $orderDetail->no_sampel)
            ->where('is_approve', 1)
            ->orderByDesc('id')
            ->first();

        if (!$fieldData) {
            return;
        }

        $headerId = self::upsertHeader($orderDetail);
        if ($headerId === 0) {
            return;
        }

        foreach (self::arrayValue($orderDetail->parameter) as $parameter) {
            $parameterLab = self::stripIdentifier($parameter);
            $normalized = mb_strtolower(trim($parameterLab));
            $result = null;

            if ($normalized === 'co' || str_contains($normalized, 'co (bensin)') || str_contains($normalized, 'co (gas)')) {
                $co = $fieldData->co;
                if ($co !== null && floatval($co) < 0.02) {
                    $co = '<0.02';
                }
                $result = $co;
            } elseif ($normalized === 'hc' || str_contains($normalized, 'hc (bensin)') || str_contains($normalized, 'hc (gas)')) {
                $result = $fieldData->hc;
            } elseif ($normalized === 'opasitas' || str_contains($normalized, 'opasitas (solar)')) {
                $result = $fieldData->opasitas;
            }

            if ($result !== null && $result !== '') {
                DB::table('ws_final_approval_detail')->updateOrInsert([
                    'ws_final_approval_header_id' => $headerId,
                    'no_sampel' => $orderDetail->no_sampel,
                    'parameter_lab' => self::limit($parameterLab, 70),
                ], [
                    'parameter_regulasi' => self::limit(
                        self::findParameterRegulasi($orderDetail, $parameterLab) ?: '',
                        100
                    ),
                    'hasil' => self::fieldResultValue($result),
                ]);
            }
        }
    }

    private static function upsertDetailFromSource(int $headerId, $detailsBySample, Model $source): void
    {
        $noSampel = self::stringValue($source->getAttribute('no_sampel'));
        $parameterLab = self::stringValue($source->getAttribute('parameter'));

        if ($noSampel === null || $parameterLab === null) {
            return;
        }

        $orderDetail = $detailsBySample->get($noSampel);
        if (!$orderDetail instanceof OrderDetail) {
            return;
        }

        DB::table('ws_final_approval_detail')->updateOrInsert([
            'ws_final_approval_header_id' => $headerId,
            'no_sampel' => $noSampel,
            'parameter_lab' => self::limit($parameterLab, 70),
        ], [
            'no_sampel' => $noSampel,
            'parameter_regulasi' => self::limit(
                self::findParameterRegulasi($orderDetail, $parameterLab, $source) ?: '',
                100
            ),
            'hasil' => self::limit(self::extractResult($source, $orderDetail), 50),
        ]);
    }

    private static function refreshApprovalStatus(OrderDetail $orderDetail, ?string $approvedBy = null): void
    {
        $headerId = self::upsertHeader($orderDetail);
        if ($headerId === 0) {
            return;
        }
        $required = collect(self::arrayValue($orderDetail->parameter))
            ->map(function ($parameter) {
                return self::normalizeParameter($parameter);
            })
            ->filter()
            ->unique()
            ->values();

        $approvedParameters = self::approvedParameterNames($orderDetail->no_sampel, $orderDetail);

        if (mb_strtolower((string) self::categoryName($orderDetail->kategori_2)) === 'air') {
            $fieldData = self::approvedAirFieldData($orderDetail->no_sampel);

            if ($fieldData) {
                $approvedParameters = array_merge(
                    $approvedParameters,
                    array_keys(self::airFieldParameterValues($orderDetail, $fieldData))
                );
            }
        }

        if (mb_strtolower((string) self::categoryName($orderDetail->kategori_2)) === 'emisi') {
            $subKategori = self::categoryName($orderDetail->kategori_3);
            $normalizedSub = mb_strtolower((string) $subKategori);
            if (str_contains($normalizedSub, 'kendaraan') || str_contains($normalizedSub, 'bergerak')) {
                $fieldData = \App\Models\DataLapanganEmisiKendaraan::where('no_sampel', $orderDetail->no_sampel)
                    ->where('is_approve', 1)
                    ->orderByDesc('id')
                    ->first();

                if ($fieldData) {
                    $emisiParams = [];
                    foreach (self::arrayValue($orderDetail->parameter) as $parameter) {
                        $parameterLab = self::stripIdentifier($parameter);
                        $normalized = mb_strtolower(trim($parameterLab));
                        if ($normalized === 'co' || str_contains($normalized, 'co (bensin)') || str_contains($normalized, 'co (gas)')) {
                            if ($fieldData->co !== null && $fieldData->co !== '') {
                                $emisiParams[] = $parameterLab;
                            }
                        } elseif ($normalized === 'hc' || str_contains($normalized, 'hc (bensin)') || str_contains($normalized, 'hc (gas)')) {
                            if ($fieldData->hc !== null && $fieldData->hc !== '') {
                                $emisiParams[] = $parameterLab;
                            }
                        } elseif ($normalized === 'opasitas' || str_contains($normalized, 'opasitas (solar)')) {
                            if ($fieldData->opasitas !== null && $fieldData->opasitas !== '') {
                                $emisiParams[] = $parameterLab;
                            }
                        }
                    }
                    $approvedParameters = array_merge($approvedParameters, $emisiParams);
                }
            }
        }

        $approved = collect($approvedParameters)
            ->map(function ($parameter) {
                return self::normalizeParameter($parameter);
            })
            ->filter()
            ->unique()
            ->values();

        $complete = $required->isNotEmpty()
            && $required->diff($approved)->isEmpty();

        DB::table('ws_final_approval_header')
            ->where('id', $headerId)
            ->update([
                'is_approved' => $complete ? 1 : 0,
                'approved_by' => $complete
                    ? self::limit($approvedBy ?: self::currentUserName(), 100)
                    : null,
                'approved_at' => $complete
                    ? Carbon::now()->format('Y-m-d H:i:s')
                    : null,
            ]);
    }

    private static function refreshApprovalStatusFromDetails(int $headerId, $orderDetails, ?string $approvedBy = null): void
    {
        $required = $orderDetails
            ->flatMap(function (OrderDetail $detail) {
                return collect(self::arrayValue($detail->parameter))
                    ->map(function ($parameter) use ($detail) {
                        return self::sampleParameterKey($detail->no_sampel, $parameter);
                    });
            })
            ->filter()
            ->unique()
            ->values();

        $approved = DB::table('ws_final_approval_detail')
            ->where('ws_final_approval_header_id', $headerId)
            ->get(['no_sampel', 'parameter_lab'])
            ->map(function ($detail) {
                return self::sampleParameterKey($detail->no_sampel, $detail->parameter_lab);
            })
            ->filter()
            ->unique()
            ->values();

        $complete = $required->isNotEmpty()
            && $required->diff($approved)->isEmpty();

        DB::table('ws_final_approval_header')
            ->where('id', $headerId)
            ->update([
                'is_approved' => $complete ? 1 : 0,
                'approved_by' => $complete
                    ? self::limit($approvedBy ?: self::currentUserName(), 100)
                    : null,
                'approved_at' => $complete
                    ? Carbon::now()->format('Y-m-d H:i:s')
                    : null,
            ]);
    }

    // private static function refreshApprovalStatusFromDetails(int $headerId, $orderDetails, ?string $approvedBy = null): void
    // {
    //     $required = $orderDetails
    //         ->flatMap(function (OrderDetail $detail) {
    //             return collect(self::arrayValue($detail->parameter))
    //                 ->map(function ($parameter) use ($detail) {
    //                     return self::sampleParameterKey($detail->no_sampel, $parameter);
    //                 });
    //         })
    //         ->filter()
    //         ->unique()
    //         ->values();

    //     $approved = DB::table('ws_final_approval_detail')
    //         ->where('ws_final_approval_header_id', $headerId)
    //         ->get(['no_sampel', 'parameter_lab'])
    //         ->map(function ($detail) {
    //             return self::sampleParameterKey($detail->no_sampel, $detail->parameter_lab);
    //         })
    //         ->filter()
    //         ->unique()
    //         ->values();

    //     $complete = $required->isNotEmpty()
    //         && $required->diff($approved)->isEmpty();

    //     DB::table('ws_final_approval_header')
    //         ->where('id', $headerId)
    //         ->update([
    //             'is_approved' => $complete ? 1 : 0,
    //             'approved_by' => $complete
    //                 ? self::limit($approvedBy ?: self::currentUserName(), 100)
    //                 : null,
    //             'approved_at' => $complete
    //                 ? Carbon::now()->format('Y-m-d H:i:s')
    //                 : null,
    //         ]);
    // }

    private static function approvedParameterNames(string $noSampel, ?OrderDetail $orderDetail = null): array
    {
        $parameters = [];
        $orderDetail = $orderDetail ?: self::findOrderDetail($noSampel);
        $category = $orderDetail ? self::categoryName($orderDetail->kategori_2) : null;
        $sources = self::parameterSources($category);

        foreach ($sources as $modelClass) {
            if (!class_exists($modelClass)) {
                continue;
            }

            $model = new $modelClass();
            $table = $model->getTable();

            if (!self::hasColumnCached($table, 'no_sampel') || !self::hasColumnCached($table, 'parameter')) {
                continue;
            }

            $approvalColumn = self::approvalColumn($table);
            if ($approvalColumn === null) {
                continue;
            }

            $parameters = array_merge(
                $parameters,
                $modelClass::where('no_sampel', $noSampel)
                    ->where($approvalColumn, 1)
                    ->pluck('parameter')
                    ->all()
            );
        }

        return $parameters;
    }

    private static function approvedAirFieldData(string $noSampel): ?DataLapanganAir
    {
        $query = DataLapanganAir::where('no_sampel', $noSampel);
        $table = (new DataLapanganAir())->getTable();

        if (self::hasColumnCached($table, 'is_approve')) {
            $query->where('is_approve', 1);
        }

        return $query->orderByDesc('id')->first();
    }

    private static function airFieldParameterValues(OrderDetail $orderDetail, DataLapanganAir $fieldData): array
    {
        $values = [];

        foreach (self::arrayValue($orderDetail->parameter) as $parameter) {
            $parameterLab = self::stripIdentifier($parameter);
            $normalized = mb_strtolower(trim($parameterLab));
            $result = null;

            if ($normalized === 'ph') {
                $result = $fieldData->ph;
            } elseif ($normalized === 'suhu' || $normalized === 'suhu (na)') {
                $result = $fieldData->suhu_air;
            } elseif (str_contains($normalized, 'debit air')) {
                $result = $fieldData->debit_air;
            }

            if ($result !== null && $result !== '') {
                $values[$parameterLab] = self::fieldResultValue($result);
            }
        }

        return $values;
    }

    private static function fieldResultValue($value): ?string
    {
        $value = self::stringValue($value);

        if (
            $value !== null
            && str_contains($value, 'Data By Customer')
            && preg_match('/\((.*?)\)/', $value, $matches)
        ) {
            return trim($matches[1]);
        }

        return $value;
    }

    private static function approvalColumn(string $table, bool $isLingkunganKerja = false): ?string
    {
        $columns = ['is_approve', 'is_approved', 'lhps'];

        foreach ($columns as $column) {
            if (self::hasColumnCached($table, $column)) {
                return $column;
            }
        }

        return null;
    }

    private static function extractResult(Model $source, ?OrderDetail $orderDetail = null): ?string
    {
        if ($source instanceof \App\Models\ErgonomiHeader || $source instanceof \App\Models\PsikologiHeader) {
            return 'Sudah Dilakukan Analisa';
        }

        $isIsokinetik = $source instanceof \App\Models\IsokinetikHeader;
        $isEmisiCerobong = $source instanceof \App\Models\EmisiCerobongHeader;
        $satuan = self::resolveSatuan($source, $orderDetail);

        if ($isIsokinetik) {
            $result = self::extractIsokinetikResult($source);
            if ($result !== null) {
                return $result;
            }
        }

        $udaraResult = self::extractUdaraRelationResult($source, $satuan);
        if ($udaraResult !== null) {
            return $udaraResult;
        }

        foreach (['ws_value', 'ws_udara', 'ws_value_linkungan', 'ws_value_cerobong'] as $relation) {
            if (!method_exists($source, $relation)) {
                continue;
            }

            try {
                $value = $source->{$relation}()->first();
            } catch (\Throwable $e) {
                continue;
            }
            if (!$value) {
                continue;
            }

            if ($isIsokinetik) {
                $result = self::extractIsokinetikResult($value);
                if ($result !== null) {
                    return $result;
                }
            }

            if ($isEmisiCerobong) {
                $result = self::extractEmisiCerobongResult($value, $satuan);
                if ($result !== null) {
                    return $result;
                }
            }

            if (self::isUdaraValue($value)) {
                $result = self::extractUdaraResult($value, $satuan);
                if ($result !== null) {
                    return $result;
                }
            }

            $result = self::extractFirstFilledAttribute($value, ['hasil', 'hasil1', 'nilai', 'C', 'C1', 'C2']);
            if ($result !== null) {
                return $result;
            }
        }

        foreach (['hasil', 'hasil1', 'hasil_akhir', 'hasil_uji', 'hasil_pengujian', 'nilai', 'C', 'C1', 'C2'] as $field) {
            if (!array_key_exists($field, $source->getAttributes())) {
                continue;
            }

            $value = $source->getAttribute($field);
            if ($value !== null && $value !== '') {
                $value = self::stringValue($value);
                if (!self::rejectPlaceholderResult($value)) {
                    return $value;
                }
            }
        }

        return null;
    }

    private static function extractIsokinetikResult(Model $value): ?string
    {
        $result = self::extractFirstFilledAttribute($value, [
            'f_koreksi_c',
            'f_koreksi_c1',
            'f_koreksi_c2',
            'f_koreksi_c3',
            'f_koreksi_c4',
            'f_koreksi_c5',
            'C',
            'C1',
            'C2',
            'C3',
            'C4',
            'C5',
        ]);

        if ($result !== null) {
            return $result;
        }

        $raw = self::extractFirstFilledAttribute($value, ['hasil_isokinetik']);
        if ($raw === null || $raw === '[]') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return self::rejectPlaceholderResult($raw) ? null : $raw;
        }

        if (empty($decoded)) {
            return null;
        }

        return self::jsonValue($decoded);
    }

    private static function extractUdaraRelationResult(Model $source, ?string $satuan = null): ?string
    {
        if (!method_exists($source, 'ws_udara')) {
            return null;
        }

        try {
            $value = $source->ws_udara()->first();
        } catch (\Throwable $e) {
            return null;
        }

        if (!$value || !self::isUdaraValue($value)) {
            return null;
        }

        return self::extractUdaraResult($value, $satuan);
    }

    private static function extractEmisiCerobongResult(Model $value, ?string $satuan = null): ?string
    {
        $index = $satuan !== null ? HelperSatuan::emisi($satuan) : null;
        if ($index !== null) {
            $suffix = (string) $index;
            $result = self::extractFirstFilledAttribute($value, [
                'f_koreksi_c' . $suffix,
                'C' . $suffix,
            ]);

            if ($result !== null) {
                return $result;
            }
        }

        $correctedFields = array_merge(['f_koreksi_c'], array_map(function ($index) {
            return 'f_koreksi_c' . $index;
        }, range(1, 10)));

        $result = self::extractFirstFilledAttribute($value, $correctedFields);
        if ($result !== null) {
            return $result;
        }

        return self::extractFirstFilledAttribute(
            $value,
            array_merge(['C'], array_map(function ($index) {
                return 'C' . $index;
            }, range(1, 10)))
        );
    }

    private static function isUdaraValue(Model $value): bool
    {
        return $value instanceof \App\Models\WsValueUdara
            || array_key_exists('f_koreksi_1', $value->getAttributes())
            || array_key_exists('hasil19', $value->getAttributes());
    }

    private static function extractUdaraResult(Model $value, ?string $satuan = null): ?string
    {
        $index = $satuan !== null ? HelperSatuan::udara($satuan) : null;
        if ($index !== null && $index !== '') {
            $result = self::extractFirstFilledAttribute($value, ['f_koreksi_' . $index]);
            if ($result !== null) {
                return $result;
            }
        }

        $result = self::extractFirstFilledAttribute($value, array_map(function ($index) {
            return 'f_koreksi_' . $index;
        }, range(1, 19)));

        if ($result !== null) {
            return $result;
        }

        if ($index !== null && $index !== '') {
            $result = self::extractFirstFilledAttribute($value, ['hasil' . $index]);
            if ($result !== null) {
                return $result;
            }
        }

        return self::extractFirstFilledAttribute($value, array_map(function ($index) {
            return 'hasil' . $index;
        }, range(1, 19)));
    }

    private static function extractFirstFilledAttribute(Model $model, array $fields): ?string
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $model->getAttributes())) {
                continue;
            }

            $value = $model->getAttribute($field);
            if ($value !== null && $value !== '') {
                $value = self::stringValue($value);
                return self::rejectPlaceholderResult($value) ? null : $value;
            }
        }

        return null;
    }

    private static function rejectPlaceholderResult(?string $value): bool
    {
        return $value !== null && in_array(mb_strtolower(trim($value)), ['nows'], true);
    }

    private static function resolveSatuan(Model $source, ?OrderDetail $orderDetail): ?string
    {
        if (!$orderDetail) {
            return null;
        }

        $parameterId = self::resolveParameterId($source, $orderDetail);
        if ($parameterId === null) {
            return null;
        }

        $regulasiIds = self::regulationIds($orderDetail);
        if (!empty($regulasiIds)) {
            $satuan = MasterBakumutu::where('id_parameter', $parameterId)
                ->whereIn('id_regulasi', $regulasiIds)
                ->where('is_active', true)
                ->value('satuan');

            if ($satuan !== null && $satuan !== '') {
                return $satuan;
            }
        }

        return Parameter::where('id', $parameterId)->value('satuan');
    }

    private static function resolveParameterId(Model $source, OrderDetail $orderDetail): ?int
    {
        $sourceParameterId = self::numericValue($source->getAttribute('id_parameter'));
        if ($sourceParameterId !== null) {
            return $sourceParameterId;
        }

        $parameterLab = self::stringValue($source->getAttribute('parameter'));
        if ($parameterLab === null) {
            return null;
        }

        $normalizedParameterLab = self::normalizeParameter($parameterLab);

        return collect(self::arrayValue($orderDetail->parameter))
            ->map(function ($parameter) {
                $value = self::stringValue($parameter) ?: '';
                $parts = explode(';', $value, 2);

                return [
                    'id' => isset($parts[1]) && ctype_digit(trim($parts[0]))
                        ? (int) trim($parts[0])
                        : null,
                    'nama_lab' => trim(isset($parts[1]) ? $parts[1] : $parts[0]),
                ];
            })
            ->first(function ($parameter) use ($normalizedParameterLab) {
                return $parameter['id'] !== null
                    && self::normalizeParameter($parameter['nama_lab']) === $normalizedParameterLab;
            })['id'] ?? null;
    }

    private static function regulationIds(OrderDetail $orderDetail): array
    {
        return collect(self::arrayValue($orderDetail->regulasi))
            ->map(function ($regulasi) {
                $value = self::stringValue($regulasi) ?: '';
                $parts = explode('-', $value, 2);

                return ctype_digit(trim($parts[0])) ? (int) trim($parts[0]) : null;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private static function findParameterRegulasi(
        OrderDetail $orderDetail,
        string $parameterLab,
        ?Model $source = null
    ): ?string {
        $headerParameters = collect(self::arrayValue($orderDetail->parameter))
            ->map(function ($parameter) {
                $value = self::stringValue($parameter) ?: '';
                $parts = explode(';', $value, 2);

                return [
                    'id' => isset($parts[1]) && ctype_digit(trim($parts[0]))
                        ? (int) trim($parts[0])
                        : null,
                    'nama_lab' => trim(isset($parts[1]) ? $parts[1] : $parts[0]),
                ];
            })
            ->filter(function ($parameter) {
                return $parameter['id'] !== null;
            })
            ->values();

        $sourceParameterId = $source
            ? self::numericValue($source->getAttribute('id_parameter'))
            : null;

        if (
            $sourceParameterId !== null
            && $headerParameters->contains('id', $sourceParameterId)
        ) {
            return self::parameterRegulationName($sourceParameterId);
        }

        $normalizedParameterLab = self::normalizeParameter($parameterLab);
        $headerParameter = $headerParameters->first(function ($parameter) use ($normalizedParameterLab) {
            return self::normalizeParameter($parameter['nama_lab']) === $normalizedParameterLab;
        });

        if (!$headerParameter) {
            return null;
        }

        return self::parameterRegulationName($headerParameter['id']);
    }

    private static function parameterRegulationName(int $parameterId): ?string
    {
        if (!array_key_exists($parameterId, self::$parameterRegulationCache)) {
            self::$parameterRegulationCache[$parameterId] = Parameter::where('id', $parameterId)
                ->value('nama_regulasi');
        }

        return self::$parameterRegulationCache[$parameterId];
    }

    private static function arrayValue($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $value === null || $value === '' ? [] : [$value];
    }

    private static function jsonValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && json_decode($value, true) !== null) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private static function stringValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private static function numericValue($value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function stripIdentifier($value): string
    {
        $value = self::stringValue($value) ?: '';
        $parts = explode(';', $value, 2);

        return trim(count($parts) === 2 ? $parts[1] : $parts[0]);
    }

    private static function normalizeParameter($value): string
    {
        return mb_strtolower(trim(self::stripIdentifier($value)));
    }

    private static function categoryName($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $parts = explode('-', (string) $value, 2);

        return trim(count($parts) === 2 ? $parts[1] : $parts[0]);
    }

    private static function limit($value, int $length): ?string
    {
        $value = self::stringValue($value);

        return $value === null ? null : mb_substr($value, 0, $length);
    }

    private static function currentUserName(): ?string
    {
        $request = app('request');
        $user = $request->attributes->get('user');

        if ($user && isset($user->karyawan) && $user->karyawan) {
            return $user->karyawan->nama_lengkap;
        }

        return $request->header('token');
    }

    public static function validateAndApprove(array $data, ?string $karyawan): array
    {
        $id = $data['id'] ?? null;
        $keterangan_1 = $data['keterangan_1'] ?? null;
        $detailData = $data['detail_data'] ?? [];

        if (!$id) {
            return [
                'success' => false,
                'message' => 'Data Not Found.!',
                'status' => 401
            ];
        }

        DB::beginTransaction();
        try {
            $orderDetail = OrderDetail::where('id', $id)->first();
            if (!$orderDetail) {
                DB::rollBack();
                return [
                    'success' => false,
                    'message' => 'Data Not Found.!',
                    'status' => 401
                ];
            }

            $orderDetail->status = 1;
            $orderDetail->keterangan_1 = $keterangan_1;
            $orderDetail->save();

            $kategori = self::categoryName($orderDetail->kategori_2);
            $subKategori = self::categoryName($orderDetail->kategori_3);
            $menu = 'WS Final ' . ($kategori ?? 'Udara');

            \App\Models\HistoryAppReject::insert([
                'no_lhp'      => $orderDetail->cfr,
                'no_sampel'   => $orderDetail->no_sampel,
                'kategori_2'  => $orderDetail->kategori_2,
                'kategori_3'  => $orderDetail->kategori_3,
                'menu'        => $menu,
                'status'      => 'approve',
                'approved_at' => Carbon::now(),
                'approved_by' => $karyawan,
            ]);

            if (self::hasTableCached('ws_final_approval_header')) {
                $existingHeader = DB::table('ws_final_approval_header')
                    ->where('no_lhp', $orderDetail->cfr)
                    ->first();

                if ($existingHeader) {
                    DB::table('ws_final_approval_header')
                        ->where('no_lhp', $orderDetail->cfr)
                        ->update([
                            'is_approved' => 1,
                            'approved_by' => self::limit($karyawan, 100),
                            'approved_at' => Carbon::now(),
                        ]);
                    $headerId = $existingHeader->id;
                } else {
                    $headerId = DB::table('ws_final_approval_header')->insertGetId([
                        'no_order'     => self::limit($orderDetail->no_order, 50),
                        'no_lhp'       => self::limit($orderDetail->cfr, 50),
                        'periode'      => self::limit($orderDetail->periode ?? '', 50),
                        'parameter'    => self::jsonValue($orderDetail->parameter),
                        'kategori'     => self::limit($kategori, 70),
                        'sub_kategori' => self::limit($subKategori, 70),
                        'regulasi'     => self::jsonValue($orderDetail->regulasi),
                        'nama_titik'   => self::limit($keterangan_1, 50),
                        'is_approved'  => 1,
                        'approved_by'  => self::limit($karyawan, 100),
                        'approved_at'  => Carbon::now(),
                    ]);
                }

                if (!empty($detailData) && is_array($detailData)) {
                    // Extract id_kategori from kategori_2 (e.g. "4-Udara" -> 4, "5-Emisi" -> 5)
                    $idKategori = 4;
                    if ($orderDetail->kategori_2) {
                        $idKategori = (int) explode('-', $orderDetail->kategori_2)[0];
                    }

                    foreach ($detailData as $detail) {
                        $parameterLab = isset($detail['parameter']) ? trim($detail['parameter']) : null;
                        if (!$parameterLab) {
                            continue;
                        }

                        $parameterRegulasi = '';
                        $parameterId       = isset($detail['id_parameter']) ? $detail['id_parameter'] : null;
                        if ($parameterId) {
                            $parameterRegulasi = DB::table('parameter')
                                ->where('id', $parameterId)
                                ->value('nama_regulasi') ?? '';
                        } else {
                            $parameterRegulasi = DB::table('parameter')
                                ->where('nama_lab', $parameterLab)
                                ->where('id_kategori', $idKategori)
                                ->value('nama_regulasi') ?? '';
                        }

                        $hasil = isset($detail['nilai_uji']) ? trim($detail['nilai_uji']) : '';

                        $existingDetail = DB::table('ws_final_approval_detail')
                            ->where('ws_final_approval_header_id', $headerId)
                            ->where('no_sampel', $orderDetail->no_sampel)
                            ->where('parameter_lab', self::limit($parameterLab, 70))
                            ->first();

                        if ($existingDetail) {
                            DB::table('ws_final_approval_detail')
                                ->where('id', $existingDetail->id)
                                ->update([
                                    'parameter_regulasi' => self::limit($parameterRegulasi, 100),
                                    'hasil'              => $hasil,
                                ]);
                        } else {
                            DB::table('ws_final_approval_detail')->insert([
                                'ws_final_approval_header_id' => $headerId,
                                'no_sampel'                   => $orderDetail->no_sampel,
                                'parameter_lab'               => self::limit($parameterLab, 70),
                                'parameter_regulasi'          => self::limit($parameterRegulasi, 100),
                                'hasil'                       => $hasil,
                            ]);
                        }
                    }
                }
            }

            if (Schema::hasTable('ws_final_approval_header')) {
                if (mb_strtolower((string) self::categoryName($orderDetail->kategori_2)) === 'air') {
                    self::syncAirFieldParameters($orderDetail);
                } elseif (mb_strtolower((string) self::categoryName($orderDetail->kategori_2)) === 'emisi') {
                    self::syncEmisiKendaraanFieldParameters($orderDetail);
                }
            }

            DB::commit();

            return [
                'success' => true,
                'message' => 'Data hasbeen Approved.!',
                'status'  => 200,
            ];
        } catch (\Throwable $e) {
            DB::rollBack();
            return [
                'success' => false,
                'message' => $e->getMessage(),
                'status'  => 400,
            ];
        }
    }

    public static function approve($data, ?string $karyawan)
    {
        DB::beginTransaction();

        try {
            $noSampel = is_object($data) ? ($data->no_sampel ?? null) : ($data['no_sampel'] ?? null);
            $idWs = is_object($data) ? ($data->id_ws ?? null) : ($data['id_ws'] ?? null);

            if (!$noSampel && $idWs) {
                $hasilRow = HasilAnalisaAir::find($idWs);
                $noSampel = $hasilRow->no_sampel ?? null;
            }

            $orderDetail = OrderDetail::where('no_sampel', $noSampel)->first();
            if (!$orderDetail) {
                DB::rollBack();
                return [
                    'success' => false,
                    'message' => 'Order Detail Not Found!',
                    'status'  => 401
                ];
            }

            $parameterArray = self::arrayValue($orderDetail->parameter);
            $totalParameter = count($parameterArray);
            $approvedParameters = WsFinalApprovalDetail::where('no_sampel', $orderDetail->no_sampel)->count();

            $isApproved = ($totalParameter > 0 && $approvedParameters >= $totalParameter);

            $headerId = self::upsertHeader($orderDetail, [
                'is_approved' => $isApproved ? 1 : 0,
                'approved_by' => self::limit($karyawan, 100),
                'approved_at' => $isApproved ? Carbon::now() : null,
            ]);

            $parameterLab = is_object($data) ? ($data->parameter ?? null) : ($data['parameter'] ?? null);
            $templateStp  = is_object($data) ? ($data->id_stp ?? $data->template_stp ?? null) : ($data['id_stp'] ?? $data['template_stp'] ?? null);
            $idSource     = is_object($data) ? ($data->id_ws ?? $data->id ?? null) : ($data['id_ws'] ?? $data['id'] ?? null);
            $dataType     = is_object($data) ? ($data->data_type ?? $data->type ?? null) : ($data['data_type'] ?? $data['type'] ?? null);
            $kategoriName = self::categoryName($orderDetail->kategori_2);
            $isAir = mb_strtolower((string) $kategoriName) === 'air';

            if ($parameterLab) {
                $itemSource = null;
                $nilaiHasilUjiReq = is_object($data) ? ($data->hasil ?? $data->nilai_uji ?? null) : ($data['hasil'] ?? $data['nilai_uji'] ?? null);

                if ($idSource) {
                    if ($isAir || $dataType === 'hasil_analisa_air' || $idWs) {
                        $itemSource = HasilAnalisaAir::find($idSource);
                    } elseif ($templateStp == 4) {
                        $itemSource = Titrimetri::where('id', $idSource)->first();
                    } elseif ($templateStp == 3) {
                        $itemSource = Gravimetri::where('id', $idSource)->first();
                    } elseif (in_array($templateStp, [7, 2, 5, 6, 8, 34, 76])) {
                        $itemSource = Colorimetri::where('id', $idSource)->first();
                    } elseif ($dataType == 'emisi_cerobong_header') {
                        $itemSource = \App\Models\EmisiCerobongHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'lingkungan') {
                        $itemSource = \App\Models\LingkunganHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'direct') {
                        $itemSource = \App\Models\DirectLainHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'medan_lm') {
                        $itemSource = \App\Models\MedanLmHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'microbio') {
                        $itemSource = \App\Models\MicrobioHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'debu_personal') {
                        $itemSource = \App\Models\DebuPersonalHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'partikulat') {
                        $itemSource = \App\Models\PartikulatHeader::where('id', $idSource)->first();
                    } elseif ($dataType == 'sinar_uv') {
                        $itemSource = \App\Models\SinarUvHeader::where('id', $idSource)->first();
                    } else {
                        $itemSource = Subkontrak::where('id', $idSource)->first();
                    }
                }

                if ($itemSource instanceof HasilAnalisaAir) {
                    $lhpsStatus = $itemSource->approved_tc_at ? 1 : 0;
                    if (!$parameterLab && $itemSource->nama_parameter) {
                        $parameterLab = $itemSource->nama_parameter;
                    }
                } else {
                    $lhpsStatus = $itemSource ? (int) ($itemSource->lhps ?? 1) : 1;
                }

                // baca apakah sudah di approve atau belum
                if ($lhpsStatus === 1) {
                    $nilaiHasilUji = $nilaiHasilUjiReq;
                    if ($nilaiHasilUji === null && $itemSource instanceof HasilAnalisaAir) {
                        $input = is_array($itemSource->input_analis) ? $itemSource->input_analis : [];
                        $nilaiHasilUji = $input['faktor_koreksi'] ?? $itemSource->hasil_analisa;
                    }
                    if ($nilaiHasilUji === null && $itemSource instanceof Model) {
                        $nilaiHasilUji = self::extractResult($itemSource, $orderDetail);
                    }
                    if ($nilaiHasilUji === null && $itemSource) {
                        $nilaiHasilUji = is_object($itemSource) ? ($itemSource->hasil ?? $itemSource->nilai_uji ?? '') : '';
                    }
                    if ($nilaiHasilUji === null) {
                        $nilaiHasilUji = '';
                    }

                    $idKategori = 1;
                    if ($orderDetail->kategori_2) {
                        $idKategori = (int) explode('-', $orderDetail->kategori_2)[0];
                    }
                    $parameterRegulasi = Parameter::where('nama_lab', $parameterLab)
                        ->where('id_kategori', $idKategori)
                        ->value('nama_regulasi') ?? $parameterLab;

                    WsFinalApprovalDetail::updateOrInsert([
                        'ws_final_approval_header_id' => $headerId,
                        'no_sampel'                   => $orderDetail->no_sampel,
                        'parameter_lab'               => self::limit($parameterLab, 70),
                    ], [
                        'parameter_regulasi'          => self::limit($parameterRegulasi, 100),
                        'hasil'                       => self::limit((string)$nilaiHasilUji, 50),
                        'snapshot'                    => self::jsonValue($data),
                        'approved_by'                 => self::limit($karyawan, 100),
                        'approved_at'                 => Carbon::now(),
                    ]);
                } elseif (!$itemSource instanceof HasilAnalisaAir) {
                    WsFinalApprovalDetail::where('ws_final_approval_header_id', $headerId)
                        ->where('no_sampel', $orderDetail->no_sampel)
                        ->where('parameter_lab', self::limit($parameterLab, 70))
                        ->delete();
                }
            }

            DB::commit();

            return [
                'success'   => true,
                'message'   => 'Approved successfully!',
                'header_id' => $headerId,
                'status'    => 200
            ];
        } catch (\Throwable $th) {
            DB::rollBack();
            return [
                'success' => false,
                'message' => $th->getMessage(),
                'status'  => 500
            ];
        }
    }

    private static function buildDirectUdaraSnapshot(
        HasilDirectUdara $direct,
        OrderDetail $orderDetail,
        ?string $actor = null
    ): array {
        $hasilAnalisa = is_array($direct->hasil_analisa) ? $direct->hasil_analisa : [];
        $hasilKoreksi = is_array($direct->hasil_analisa_koreksi) ? $direct->hasil_analisa_koreksi : [];
        $evaluasiTc   = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];

        $legacyWs = $direct->legacy_ws_value_udara_id
            ? \App\Models\WsValueUdara::find($direct->legacy_ws_value_udara_id)
            : null;

        $nab      = $evaluasiTc['nab'] ?? ($hasilAnalisa['nab'] ?? ($legacyWs->nab ?? null));
        $tindakan = $evaluasiTc['tindakan'] ?? ($legacyWs->tindakan ?? null);
        $satuan   = $hasilKoreksi['satuan'] ?? ($hasilAnalisa['satuan'] ?? ($legacyWs->satuan ?? null));

        return [
            'source'                   => 'hasil_direct_udara',
            'id_hasil_direct_udara'    => (int) $direct->id,
            'id_order_detail'          => (int) $direct->id_order_detail,
            'no_sampel'                => $orderDetail->no_sampel,
            'no_lhp'                   => $orderDetail->cfr,
            'id_parameter'             => (int) $direct->id_parameter,
            'parameter'                => $direct->nama_parameter,
            'kode_menu'                => $direct->kode_menu,
            'kelompok_hasil'           => $direct->kelompok_hasil,
            'legacy_header_type'       => $direct->legacy_header_type,
            'legacy_header_id'         => $direct->legacy_header_id,
            'legacy_ws_value_udara_id' => $direct->legacy_ws_value_udara_id,
            'input_fdl'                => is_array($direct->input_fdl) ? $direct->input_fdl : [],
            'hasil_analisa'            => $hasilAnalisa,
            'tipe_koreksi'             => $direct->tipe_koreksi,
            'input_koreksi'            => is_array($direct->input_koreksi) ? $direct->input_koreksi : [],
            'hasil_analisa_koreksi'    => $hasilKoreksi,
            'evaluasi_tc'              => array_merge($evaluasiTc, [
                'nab'      => $nab,
                'tindakan' => $tindakan,
            ]),
            'nab'                      => $nab,
            'tindakan'                 => $tindakan,
            'satuan'                   => $satuan,
            'note'                     => $direct->note,
            'approved_tc_by'           => $direct->approved_tc_by ?: $actor,
            'approved_tc_at'           => $direct->approved_tc_at ?: Carbon::now()->format('Y-m-d H:i:s'),
        ];
    }

    private static function extractDirectUdaraHasil(array $snapshot): string
    {
        $koreksi = is_array($snapshot['hasil_analisa_koreksi'] ?? null) ? $snapshot['hasil_analisa_koreksi'] : [];
        $analisa = is_array($snapshot['hasil_analisa'] ?? null) ? $snapshot['hasil_analisa'] : [];

        $candidates = [
            $koreksi['hasil1'] ?? null,
            $koreksi['hasil2'] ?? null,
            $koreksi['hasil3'] ?? null,
            $analisa['hasil1'] ?? null,
            $analisa['leq'] ?? null,
            $analisa['hasil_asli'] ?? null,
            $analisa['hasil2'] ?? null,
            $analisa['hasil3'] ?? null,
        ];

        foreach ($candidates as $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            return is_array($value)
                ? (json_encode($value, JSON_UNESCAPED_UNICODE) ?: '')
                : trim((string) $value);
        }

        return '';
    }

    public static function approveDirectUdara(
        HasilDirectUdara $direct,
        ?string $karyawan = null,
        ?OrderDetail $orderDetail = null
    ): array {
        $orderDetail = $orderDetail
            ?: ($direct->id_order_detail ? OrderDetail::where('id', $direct->id_order_detail)->first() : null)
            ?: ($direct->no_sampel ? self::findOrderDetail((string) $direct->no_sampel) : null);

        if (!$orderDetail) {
            return ['success' => false, 'message' => 'Order Detail tidak ditemukan.', 'status' => 404];
        }

        $parameterLab = self::stringValue($direct->nama_parameter)
            ?: ($direct->id_parameter ? self::stringValue(Parameter::where('id', $direct->id_parameter)->value('nama_lab')) : null);

        if ($parameterLab === null) {
            return ['success' => false, 'message' => 'Parameter hasil direct tidak ditemukan.', 'status' => 422];
        }

        $headerId = self::upsertHeader($orderDetail);
        if ($headerId === 0) {
            return ['success' => false, 'message' => 'Gagal menyimpan ws_final_approval_header.', 'status' => 500];
        }

        $actor = $karyawan ?: ($direct->approved_tc_by ?: self::currentUserName());
        $isApproved = (int) $direct->is_active === 1 && (int) $direct->lhps === 1;

        if (!$isApproved) {
            WsFinalApprovalDetail::where('ws_final_approval_header_id', $headerId)
                ->where('no_sampel', $orderDetail->no_sampel)
                ->where('parameter_lab', self::limit($parameterLab, 70))
                ->delete();

            self::refreshApprovalStatusFromDetails($headerId, self::lhpOrderDetails($orderDetail), $actor);

            return [
                'success'   => true,
                'message'   => 'Snapshot approval berhasil dibatalkan.',
                'header_id' => $headerId,
                'status'    => 200,
            ];
        }

        $parameterRegulasi = ($direct->id_parameter ? self::parameterRegulationName((int) $direct->id_parameter) : null)
            ?: self::findParameterRegulasi($orderDetail, $parameterLab)
            ?: $parameterLab;

        $snapshot = self::buildDirectUdaraSnapshot($direct, $orderDetail, $actor);
        $hasil    = self::extractDirectUdaraHasil($snapshot);
        $approvedAt = $direct->approved_tc_at
            ? Carbon::parse($direct->approved_tc_at)->format('Y-m-d H:i:s')
            : Carbon::now()->format('Y-m-d H:i:s');

        WsFinalApprovalDetail::updateOrInsert([
            'ws_final_approval_header_id' => $headerId,
            'no_sampel'                   => $orderDetail->no_sampel,
            'parameter_lab'               => self::limit($parameterLab, 70),
        ], [
            'parameter_regulasi' => self::limit($parameterRegulasi, 100),
            'hasil'              => self::limit($hasil, 50),
            'snapshot'           => self::jsonValue($snapshot),
            'approved_by'        => self::limit($actor, 255),
            'approved_at'        => $approvedAt,
            'is_active'          => 1,
        ]);

        self::refreshApprovalStatusFromDetails($headerId, self::lhpOrderDetails($orderDetail), $actor);

        return [
            'success'   => true,
            'message'   => 'Snapshot approval berhasil disimpan.',
            'header_id' => $headerId,
            'status'    => 200,
        ];
    }

    public static function approveDirectUdaraBatch(
        iterable $directs,
        ?string $karyawan = null,
        $orderDetails = null
    ): void {
        $byId     = collect();
        $bySample = collect();

        if ($orderDetails !== null) {
            $items    = collect($orderDetails)->filter(fn($item) => $item instanceof OrderDetail);
            $byId     = $items->keyBy('id');
            $bySample = $items->keyBy('no_sampel');
        }

        foreach ($directs as $direct) {
            if (!$direct instanceof HasilDirectUdara) {
                continue;
            }

            $orderDetail = $byId->get($direct->id_order_detail)
                ?: $bySample->get($direct->no_sampel);

            self::approveDirectUdara($direct, $karyawan, $orderDetail);
        }
    }

    public static function rejectDirectUdara(
        HasilDirectUdara $direct,
        ?OrderDetail $orderDetail = null
    ): void {
        $orderDetail = $orderDetail
            ?: ($direct->id_order_detail ? OrderDetail::where('id', $direct->id_order_detail)->first() : null)
            ?: ($direct->no_sampel ? self::findOrderDetail((string) $direct->no_sampel) : null);

        if (!$orderDetail) {
            return;
        }

        $parameterLab = self::stringValue($direct->nama_parameter)
            ?: ($direct->id_parameter ? self::stringValue(Parameter::where('id', $direct->id_parameter)->value('nama_lab')) : null);

        if ($parameterLab === null) {
            return;
        }

        $header = DB::table('ws_final_approval_header')
            ->where('no_lhp', $orderDetail->cfr)
            ->first();

        if (!$header) {
            return;
        }

        // WsFinalApprovalDetail::where('ws_final_approval_header_id', $header->id)
        //     ->where('no_sampel', $orderDetail->no_sampel)
        //     ->where('parameter_lab', self::limit($parameterLab, 70))
        //     ->delete();

        // self::refreshApprovalStatusFromDetails((int) $header->id, self::lhpOrderDetails($orderDetail), null);
    }
}
