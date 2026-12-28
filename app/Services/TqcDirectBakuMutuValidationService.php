<?php

namespace App\Services;

use App\Helpers\HelperSatuan;
use App\Models\DataLapanganCahaya;
use App\Models\DataLapanganEmisiKendaraan;
use App\Models\DataLapanganEmisiOrder;
use App\Models\GetaranHeader;
use App\Models\IklimHeader;
use App\Models\KebisinganHeader;
use App\Models\MasterBakumutu;
use App\Models\MasterRegulasi;
use App\Models\MedanLmHeader;
use App\Models\OrderDetail;
use App\Models\ParameterFdl;
use App\Models\PencahayaanHeader;
use App\Models\SinarUVHeader;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use App\Services\MdlEmisiKendaraanService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TqcDirectBakuMutuValidationService
{
    public const STATUS_TIDAK_MEMENUHI = 'tidak_memenuhi';
    public const STATUS_MEMENUHI = 'memenuhi';
    public const STATUS_TIDAK_DAPAT_DIBANDINGKAN = 'tidak_dapat_dibandingkan';
    public const STATUS_TANPA_BAKU_MUTU = 'tanpa_baku_mutu';

    private TqcBakuMutuValidationService $comparator;
    private TqcDirectNabResolver $nabResolver;

    public function __construct(?TqcBakuMutuValidationService $comparator = null, ?TqcDirectNabResolver $nabResolver = null)
    {
        $this->comparator = $comparator ?: new TqcBakuMutuValidationService();
        $this->nabResolver = $nabResolver ?: new TqcDirectNabResolver();
    }

    public function menuConfig(string $menu): array
    {
        $map = [
            TqcApproval::MENU_KEBISINGAN => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => ['23-Kebisingan', '24-Kebisingan (24 Jam)', '25-Kebisingan (Indoor)', '26-Kualitas Udara Dalam Ruang'],
                'exclude_p8j' => true,
                'resolver' => 'kebisingan',
                'default_jenis' => 'max',
            ],
            TqcApproval::MENU_KEBISINGAN_PERSONAL => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => [TqcApproval::KATEGORI_3_KEBISINGAN_PERSONAL],
                'include_p8j' => true,
                'resolver' => 'kebisingan_personal',
                'default_jenis' => 'max',
            ],
            TqcApproval::MENU_PENCAHAYAAN => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => [TqcApproval::KATEGORI_3_PENCAHAYAAN],
                'resolver' => 'pencahayaan',
                'default_jenis' => 'min',
            ],
            TqcApproval::MENU_GETARAN => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => ['13-Getaran', '14-Getaran (Bangunan)', '15-Getaran (Kejut Bangunan)', '16-Getaran (Kejut Bangunan)', '18-Getaran (Lingkungan)', '19-Getaran (Mesin)'],
                'resolver' => 'getaran',
                'default_jenis' => 'max',
            ],
            TqcApproval::MENU_GETARAN_PERSONAL => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => ['17-Getaran (Lengan & Tangan)', '20-Getaran (Seluruh Tubuh)'],
                'resolver' => 'getaran_personal',
                'default_jenis' => 'max',
            ],
            TqcApproval::MENU_IKLIM_KERJA => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => [TqcApproval::KATEGORI_3_IKLIM],
                'resolver' => 'iklim',
                'default_jenis' => 'max',
            ],
            TqcApproval::MENU_MEDAN_MAGNET => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => [TqcApproval::KATEGORI_3_ULK],
                'resolver' => 'medan_magnet',
                'default_jenis' => 'max',
                'medan_scope' => 'medan',
            ],
            TqcApproval::MENU_GELOMBANG_MIKRO => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => [TqcApproval::KATEGORI_3_ULK],
                'resolver' => 'gelombang_mikro',
                'default_jenis' => 'max',
                'medan_scope' => 'gelombang',
            ],
            TqcApproval::MENU_SINAR_UV => [
                'kategori_2' => TqcApproval::KATEGORI_2_UDARA,
                'kategori_3' => [TqcApproval::KATEGORI_3_ULK],
                'include_sinar_uv' => true,
                'resolver' => 'sinar_uv',
                'default_jenis' => 'max',
            ],
            TqcApproval::MENU_EMISI_KENDARAAN => [
                'kategori_2' => TqcApproval::KATEGORI_2_EMISI,
                'exclude_kategori_3' => [TqcApproval::KATEGORI_3_EMISI_STB, TqcApproval::KATEGORI_3_EMISI_ISO],
                'resolver' => 'emisi_kendaraan',
                'default_jenis' => 'max',
            ],
        ];

        if (!isset($map[$menu])) {
            throw new \InvalidArgumentException('Menu TQC Direct tidak dikenali: ' . $menu);
        }

        return $map[$menu];
    }

    public function querySamples(string $menu): Builder
    {
        $cfg = $this->menuConfig($menu);
        $query = OrderDetail::query()
            ->where('is_active', true)
            ->where('status', 1)
            ->where('kategori_2', $cfg['kategori_2']);

        if (!empty($cfg['kategori_3'])) {
            $query->whereIn('kategori_3', $cfg['kategori_3']);
        }
        if (!empty($cfg['exclude_kategori_3'])) {
            $query->whereNotIn('kategori_3', $cfg['exclude_kategori_3']);
        }
        if (!empty($cfg['exclude_p8j'])) {
            $query->where('parameter', 'not like', '%Kebisingan (P8J)%');
        }
        if (!empty($cfg['include_p8j'])) {
            $query->where('parameter', 'like', '%Kebisingan (P8J)%');
        }
        if (!empty($cfg['include_sinar_uv'])) {
            $query->where(function ($q) {
                $q->whereJsonContains('parameter', ['324;Sinar UV'])
                    ->orWhere('parameter', 'like', '%Sinar UV%');
            });
        }
        if (!empty($cfg['medan_scope'])) {
            $this->applyMedanScope($query, $cfg['medan_scope']);
        }

        return $query;
    }

    public function validateByNoLhp(string $noLhp, string $menu, array $noSampelList = []): array
    {
        $query = $this->querySamples($menu)
            ->where('cfr', $noLhp)
            ->orderBy('id');

        if ($noSampelList !== []) {
            $query->whereIn('no_sampel', $noSampelList);
        }

        return $this->buildResult($noLhp, $menu, $query->get());
    }

    /**
     * @param  Collection|OrderDetail[]  $samples
     */
    private function buildResult(string $noLhq, string $menu, Collection $samples): array
    {
        $cfg = $this->menuConfig($menu);
        $parameters = [];
        $detailPelanggaran = [];
        $uncomparable = [];
        $regulasiMap = [];
        $sampleMeta = [];

        foreach ($samples as $sample) {
            $titik = $this->resolveTitik($sample, $cfg['resolver']);
            $regulasiList = $this->parseRegulasiList($sample->regulasi);
            foreach ($regulasiList as $reg) {
                $regulasiMap[$reg['id']] = $reg;
            }

            $sampleMeta[] = [
                'id' => $sample->id,
                'no_sampel' => $sample->no_sampel,
                'nama_perusahaan' => $sample->nama_perusahaan,
                'no_order' => $sample->no_order,
                'no_quotation' => $sample->no_quotation,
                'titik_sampling' => $titik,
                'lokasi' => $titik,
                'kategori_2' => $sample->kategori_2,
                'kategori_3' => $sample->kategori_3,
                'parameter' => $this->decodeJson($sample->parameter),
                'regulasi' => $regulasiList,
            ];

            $regsForHasil = $regulasiList !== [] ? $regulasiList : [['id' => null, 'nama' => '-']];
            $hasilRows = [];
            foreach ($regsForHasil as $regForHasil) {
                foreach ($this->resolveHasilRows($sample, $cfg, [$regForHasil]) as $hasilRow) {
                    $hasilRow['_reg'] = $regForHasil;
                    $hasilRows[] = $hasilRow;
                }
            }

            if ($hasilRows === []) {
                $row = $this->makeRow(
                    $sample,
                    $titik,
                    $this->parameterLabel($sample),
                    null,
                    null,
                    null,
                    $cfg['default_jenis'],
                    $regulasiList[0] ?? ['id' => null, 'nama' => '-'],
                    self::STATUS_TIDAK_DAPAT_DIBANDINGKAN,
                    'Hasil pengujian belum tersedia atau tidak dapat dibandingkan.',
                    []
                );
                $parameters[] = $row;
                $uncomparable[] = $row;
                continue;
            }

            foreach ($hasilRows as $hasilRow) {
                $reg = $hasilRow['_reg'] ?? ($regulasiList[0] ?? ['id' => null, 'nama' => '-']);
                unset($hasilRow['_reg']);
                $bakuInfo = $this->resolveBakuMutu($sample, $hasilRow, $reg, $cfg);
                $row = $this->compareHasilRow($sample, $titik, $hasilRow, $bakuInfo, $reg, $cfg);
                $parameters[] = $row;

                if ($row['status'] === self::STATUS_TIDAK_MEMENUHI) {
                    $detailPelanggaran[] = $this->snapshotPelanggaran($row);
                } elseif (in_array($row['status'], [self::STATUS_TIDAK_DAPAT_DIBANDINGKAN, self::STATUS_TANPA_BAKU_MUTU], true)) {
                    $uncomparable[] = $row;
                }
            }
        }

        $isTidakMemenuhi = count($detailPelanggaran) > 0;
        $first = $samples->first();
        $sampelTidakMemenuhi = collect($detailPelanggaran)->pluck('no_sampel')->unique()->values()->all();

        return [
            'no_lhp' => $noLhq,
            'nama_perusahaan' => $first->nama_perusahaan ?? null,
            'no_order' => $first->no_order ?? null,
            'no_quotation' => $first->no_quotation ?? null,
            'konsultan' => $first->konsultan ?? null,
            'kategori_1' => $first->kategori_1 ?? null,
            'kategori_2' => $first->kategori_2 ?? ($cfg['kategori_2'] ?? null),
            'kategori_3' => $first->kategori_3 ?? null,
            'menu' => $menu,
            'jumlah_sampel' => $samples->pluck('no_sampel')->unique()->count(),
            'jumlah_sampel_tidak_memenuhi' => count($sampelTidakMemenuhi),
            'samples' => $sampleMeta,
            'regulasi' => array_values($regulasiMap),
            'parameters' => $parameters,
            'detail_pelanggaran' => $detailPelanggaran,
            'uncomparable' => $uncomparable,
            'is_melebihi_baku_mutu' => $isTidakMemenuhi,
            'is_tidak_memenuhi' => $isTidakMemenuhi,
            'requires_keterangan' => $isTidakMemenuhi,
            'sample_ids' => $samples->pluck('id')->values()->all(),
            'no_sampel_list' => $samples->pluck('no_sampel')->unique()->values()->all(),
        ];
    }

    private function applyMedanScope(Builder $query, string $scope): void
    {
        $parameter = ParameterFdl::select('parameters')->where('nama_fdl', 'listrik_dan_magnet')->where('is_active', 1)->first();
        $parameterList = json_decode($parameter->parameters ?? '[]', true);
        $parameterList = is_array($parameterList) ? array_values(array_filter($parameterList)) : [];

        $regexPattern = implode('|', array_map(function ($val) {
            return preg_quote($val, '/');
        }, $parameterList));

        if ($regexPattern !== '') {
            $query->whereRaw('parameter REGEXP ?', [$regexPattern]);
        } else {
            $query->whereRaw('1 = 0');
            return;
        }

        $gelombangLike = function ($q) {
            $q->where('parameter', 'like', '%Power Density%')
                ->orWhere('parameter', 'like', '%Gelombang Elektro%')
                ->orWhere('parameter', 'like', '%Gelombang Mikro%');
        };

        if ($scope === 'gelombang') {
            $query->where($gelombangLike);
        } else {
            $query->where(function ($q) use ($gelombangLike) {
                $q->where('parameter', 'not like', '%Power Density%')
                    ->where('parameter', 'not like', '%Gelombang Elektro%')
                    ->where('parameter', 'not like', '%Gelombang Mikro%');
            });
        }
    }

    private function resolveHasilRows(OrderDetail $sample, array $cfg, array $regulasiList): array
    {
        $resolver = $cfg['resolver'];
        if ($resolver === 'emisi_kendaraan') {
            return $this->resolveEmisiKendaraan($sample, $regulasiList);
        }

        $ws = $this->latestWs($sample->no_sampel) ?: (object) [];
        if ($resolver === 'kebisingan') {
            return $this->resolveKebisingan($sample, $ws);
        }
        if ($resolver === 'kebisingan_personal') {
            $label = $this->parameterLabel($sample) ?: 'Kebisingan (P8J)';
            if ($this->looksLikeJson($ws->hasil1 ?? null)) {
                return [$this->jsonSkipRow($label, $ws->nab ?? null, 'dBA')];
            }

            return [[
                'parameter' => $label,
                'hasil_uji' => $this->scalarHasil($ws->hasil1 ?? null),
                'satuan' => 'dBA',
                'jenis_pengukuran' => 'P8J',
                'nab' => $ws->nab ?? null,
                'extra' => [],
            ]];
        }
        if ($resolver === 'pencahayaan') {
            return $this->resolvePencahayaan($sample, $ws);
        }
        if ($resolver === 'getaran') {
            return $this->resolveGetaran($sample, $ws, $regulasiList);
        }
        if ($resolver === 'getaran_personal') {
            return $this->resolveGetaranPersonal($sample, $ws);
        }
        if ($resolver === 'iklim') {
            return $this->resolveIklim($sample, $ws);
        }
        if ($resolver === 'medan_magnet' || $resolver === 'gelombang_mikro') {
            return $this->resolveMedan($sample, $ws, $regulasiList);
        }
        if ($resolver === 'sinar_uv') {
            return $this->resolveSinarUv($sample, $ws);
        }

        return [];
    }

    private function resolveKebisingan(OrderDetail $sample, $ws): array
    {
        $header = KebisinganHeader::where('no_sampel', $sample->no_sampel)->orderByDesc('id')->first();
        $label = $this->parameterLabel($sample) ?: 'Kebisingan';
        $rows = [];
        $hasil1 = $this->scalarHasil($ws->hasil1 ?? null);

        if ($this->looksLikeJson($header->leq_ls ?? null)) {
            $rows[] = $this->jsonSkipRow($label . ' — LS', $ws->nab ?? null, 'dBA');
        } else {
            $ls = $this->scalarHasil($header->leq_ls ?? null);
            if ($this->hasValue($ls)) {
                $rows[] = [
                    'parameter' => $label . ' — LS',
                    'hasil_uji' => $ls,
                    'satuan' => 'dBA',
                    'jenis_pengukuran' => 'LS',
                    'nab' => $ws->nab ?? null,
                    'extra' => [],
                ];
            }
        }
        if ($this->looksLikeJson($header->leq_lm ?? null)) {
            $rows[] = $this->jsonSkipRow($label . ' — LM', $ws->nab ?? null, 'dBA');
        } else {
            $lm = $this->scalarHasil($header->leq_lm ?? null);
            if ($this->hasValue($lm)) {
                $rows[] = [
                    'parameter' => $label . ' — LM',
                    'hasil_uji' => $lm,
                    'satuan' => 'dBA',
                    'jenis_pengukuran' => 'LM',
                    'nab' => $ws->nab ?? null,
                    'extra' => [],
                ];
            }
        }
        $hasHeaderLsLm = $rows !== [];

        if ($this->looksLikeJson($ws->hasil1 ?? null)) {
            $rows[] = $this->jsonSkipRow(
                $hasHeaderLsLm ? $label . ' — LS-M' : $label,
                $ws->nab ?? null,
                'dBA'
            );
        } else {
            $rows[] = [
                'parameter' => $hasHeaderLsLm ? $label . ' — LS-M' : $label,
                'hasil_uji' => $hasil1,
                'satuan' => 'dBA',
                'jenis_pengukuran' => $hasHeaderLsLm ? 'LS-M' : $label,
                'nab' => $ws->nab ?? null,
                'extra' => [],
            ];
        }

        return $rows;
    }

    private function resolvePencahayaan(OrderDetail $sample, $ws): array
    {
        $lapangan = DataLapanganCahaya::where('no_sampel', $sample->no_sampel)->first();
        $jenis = ($lapangan && ($lapangan->kategori ?? '') === 'Pencahayaan Umum') ? 'Umum' : 'Lokal';
        $raw = $ws->hasil1 ?? null;
        $label = $this->parameterLabel($sample) ?: 'Pencahayaan';
        if ($this->looksLikeJson($raw)) {
            return [$this->jsonSkipRow($label, $ws->nab ?? null, 'Lux', ['jenis_pengukuran' => $jenis])];
        }

        return [[
            'parameter' => $label,
            'hasil_uji' => $this->scalarHasil($raw),
            'satuan' => 'Lux',
            'jenis_pengukuran' => $jenis,
            'nab' => $ws->nab ?? null,
            'extra' => ['jenis_pengukuran' => $jenis],
        ]];
    }

    private function resolveGetaran(OrderDetail $sample, $ws, array $regulasiList): array
    {
        $label = $this->parameterLabel($sample) ?: 'Getaran';
        if ($this->looksLikeJson($ws->hasil1 ?? null)) {
            return [$this->jsonSkipRow($label, $ws->nab ?? null)];
        }

        return [[
            'parameter' => $label,
            'hasil_uji' => $this->scalarHasil($ws->hasil1 ?? null),
            'satuan' => null,
            'jenis_pengukuran' => $label,
            'nab' => $ws->nab ?? null,
            'extra' => [],
        ]];
    }

    private function resolveGetaranPersonal(OrderDetail $sample, $ws): array
    {
        $label = $this->parameterLabel($sample) ?: 'Getaran Personal';
        $nab = $this->looksLikeJson($ws->nab ?? null) ? null : ($ws->nab ?? null);
        if ($this->looksLikeJson($ws->hasil1 ?? null)) {
            return [$this->jsonSkipRow($label, $nab, 'm/s²')];
        }

        return [[
            'parameter' => $label,
            'hasil_uji' => $this->scalarHasil($ws->hasil1 ?? null),
            'satuan' => 'm/s²',
            'jenis_pengukuran' => $label,
            'nab' => $nab,
            'extra' => [],
        ]];
    }

    private function resolveIklim(OrderDetail $sample, $ws): array
    {
        $header = IklimHeader::where('no_sampel', $sample->no_sampel)->orderByDesc('id')->first();
        $param = $header->parameter ?? ($this->parameterLabel($sample) ?: 'Iklim Kerja');
        if ($this->looksLikeJson($ws->hasil1 ?? null)) {
            return [$this->jsonSkipRow($param, $ws->nab ?? null, '°C')];
        }
        $hasil = $ws->hasil1 ?? null;
        if (is_numeric($hasil)) {
            $hasil = (string) round((float) $hasil, 1);
        }

        return [[
            'parameter' => $param,
            'hasil_uji' => $this->scalarHasil($hasil),
            'satuan' => (stripos($param, 'IKD') !== false) ? '°C' : '°C',
            'jenis_pengukuran' => $param,
            'nab' => $ws->nab ?? null,
            'default_jenis' => (stripos($param, 'IKD') !== false) ? 'min' : 'max',
            'extra' => [],
        ]];
    }

    private function resolveMedan(OrderDetail $sample, $ws, array $regulasiList): array
    {
        $headers = MedanLmHeader::where('no_sampel', $sample->no_sampel)->orderByDesc('id')->get();
        if ($headers->isEmpty()) {
            $headers = collect([(object) [
                'id' => null,
                'parameter' => $this->parameterLabel($sample),
                'id_parameter' => 0,
            ]]);
        }

        $rows = [];
        foreach ($headers as $header) {
            $wsRow = $ws;
            if (!empty($header->id)) {
                $wsRow = WsValueUdara::where('no_sampel', $sample->no_sampel)
                    ->where('id_medan_lm_header', $header->id)
                    ->orderByDesc('id')
                    ->first() ?: $ws;
            }

            $paramName = $header->parameter ?? $this->parameterLabel($sample);
            $idParam = (int) ($header->id_parameter ?? 0);

            $satuanRegulasi = null;
            if (!empty($regulasiList[0]['id']) && $paramName) {
                $bakumutu = MasterBakumutu::where('id_regulasi', $regulasiList[0]['id'])
                    ->where('parameter', $paramName)
                    ->where('is_active', 1)
                    ->first();
                $satuanRegulasi = $bakumutu->satuan ?? null;
            }

            $isPower = in_array($idParam, [236, 316], true)
                || in_array($paramName, ['Power Density', 'Gelombang Elektro', 'Gelombang Elektromagnetik'], true);
            $isListrik = $idParam === 277 || in_array($paramName, ['Medan Listrik', 'Kekuatan Medan Listrik'], true);
            $isMagnet = in_array($idParam, [563, 2411], true)
                || in_array($paramName, ['Medan Magnet', 'Kekuatan Medan Magnet', 'Medan Magnet Statis', 'Medan Magnit Statis'], true);

            $nab = $this->firstFilledNab([
                $isPower ? ($wsRow->nab_power_density ?? null) : null,
                $isListrik ? ($wsRow->nab_medan_listrik ?? null) : null,
                $isMagnet ? ($wsRow->nab_medan_magnet ?? null) : null,
                $wsRow->nab ?? null,
            ]);

            $hasilFields = [$wsRow->hasil1 ?? null];
            if ($isMagnet) {
                $hasilFields[] = $wsRow->hasil24 ?? null;
                $hasilFields[] = $wsRow->hasil25 ?? null;
                $hasilFields[] = $wsRow->hasil26 ?? null;
            } else {
                $hasilFields[] = $wsRow->hasil24 ?? null;
            }
            $hasilIsJson = false;
            foreach ($hasilFields as $hasilField) {
                if ($this->looksLikeJson($hasilField)) {
                    $hasilIsJson = true;
                    break;
                }
            }
            if ($hasilIsJson) {
                $rows[] = $this->jsonSkipRow($paramName ?: 'Medan', $nab, $satuanRegulasi);
                continue;
            }

            $hasil = $this->scalarHasil($wsRow->hasil1 ?? null);
            if ($isMagnet) {
                $hasil = HelperSatuan::resolveWsHasilBySatuan($wsRow, $satuanRegulasi) ?? $hasil;
            }

            $rows[] = [
                'parameter' => $paramName ?: 'Medan',
                'hasil_uji' => $this->scalarHasil($hasil),
                'satuan' => $satuanRegulasi,
                'jenis_pengukuran' => $paramName,
                'nab' => $nab,
                'extra' => [],
            ];
        }

        return $rows;
    }

    private function resolveSinarUv(OrderDetail $sample, $ws): array
    {
        $header = SinarUVHeader::where('no_sampel', $sample->no_sampel)->orderByDesc('id')->first();
        $label = $this->parameterLabel($sample) ?: 'Sinar UV';
        $nab = $ws->nab ?? null;

        if ($this->looksLikeJson($ws->hasil1 ?? null) || $this->looksLikeJson($ws->hasil2 ?? null) || $this->looksLikeJson($ws->hasil3 ?? null)) {
            return [$this->jsonSkipRow($label, $nab, null, ['id_parameter' => $header->id_parameter ?? 324])];
        }

        $parts = [
            'Mata' => $ws->hasil1 ?? null,
            'Siku' => $ws->hasil2 ?? null,
            'Betis' => $ws->hasil3 ?? null,
        ];
        $rows = [];
        foreach ($parts as $bagian => $nilai) {
            if (!$this->hasValue($this->scalarHasil($nilai)) && $bagian !== 'Mata') {
                continue;
            }
            $rows[] = [
                'parameter' => $label . ' — ' . $bagian,
                'hasil_uji' => $this->scalarHasil($nilai),
                'satuan' => null,
                'jenis_pengukuran' => $bagian,
                'nab' => $nab,
                'extra' => ['bagian' => $bagian, 'id_parameter' => $header->id_parameter ?? 324],
            ];
        }

        return $rows;
    }

    private function resolveEmisiKendaraan(OrderDetail $sample, array $regulasiList): array
    {
        $lap = DataLapanganEmisiKendaraan::where('no_sampel', $sample->no_sampel)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first();
        if (!$lap) {
            return [];
        }

        $emisiOrder = DataLapanganEmisiOrder::where('no_sampel', $sample->no_sampel)->where('is_active', 1)->first();
        $idRegulasi = $emisiOrder->id_regulasi ?? ($regulasiList[0]['id'] ?? null);
        $bakuRows = $idRegulasi
            ? MasterBakumutu::where('id_regulasi', $idRegulasi)->where('is_active', true)->get()
            : collect();

        $baku = ['CO' => null, 'HC' => null, 'OP' => null];
        $satuan = ['CO' => '%', 'HC' => 'ppm', 'OP' => '%'];
        foreach ($bakuRows as $xx) {
            if (in_array($xx->parameter, ['HC', 'HC (Bensin)', 'HC (Gas)'], true)) {
                $baku['HC'] = $xx;
                $satuan['HC'] = $xx->satuan ?: $satuan['HC'];
            }
            if (in_array($xx->parameter, ['CO', 'CO (Bensin)', 'CO (Gas)'], true)) {
                $baku['CO'] = $xx;
                $satuan['CO'] = $xx->satuan ?: $satuan['CO'];
            }
            if (in_array($xx->parameter, ['Opasitas', 'Opasitas (Solar)'], true)) {
                $baku['OP'] = $xx;
                $satuan['OP'] = $xx->satuan ?: $satuan['OP'];
            }
        }

        $mdlCtx = MdlEmisiKendaraanService::context();
        $kategori = (string) $sample->kategori_3;
        $isSolar = stripos($kategori, 'Solar') !== false || stripos($kategori, 'Diesel') !== false;
        $rows = [];

        if ($isSolar || $this->hasValue($this->scalarHasil($lap->opasitas)) || $this->looksLikeJson($lap->opasitas ?? null)) {
            if ($this->looksLikeJson($lap->opasitas ?? null)) {
                $rows[] = $this->jsonSkipRow('Opasitas', $baku['OP']->baku_mutu ?? null, $satuan['OP'], ['karakteristik' => $kategori]);
            } else {
                $hasilOp = MdlEmisiKendaraanService::format($lap->opasitas, 'OP', $mdlCtx, $baku['OP']);
                $rows[] = [
                    'parameter' => 'Opasitas',
                    'hasil_uji' => $this->scalarHasil($hasilOp),
                    'satuan' => $satuan['OP'],
                    'jenis_pengukuran' => 'Opasitas',
                    'nab' => $baku['OP']->baku_mutu ?? null,
                    'baku_override' => $baku['OP']->baku_mutu ?? null,
                    'extra' => ['karakteristik' => $kategori],
                ];
            }
        }

        if (!$isSolar) {
            if ($this->looksLikeJson($lap->co ?? null)) {
                $rows[] = $this->jsonSkipRow('CO', $baku['CO']->baku_mutu ?? null, $satuan['CO'], ['karakteristik' => $kategori]);
            } else {
                $hasilCo = MdlEmisiKendaraanService::format($lap->co, 'CO', $mdlCtx, $baku['CO']);
                $rows[] = [
                    'parameter' => 'CO',
                    'hasil_uji' => $this->scalarHasil($hasilCo),
                    'satuan' => $satuan['CO'],
                    'jenis_pengukuran' => 'CO',
                    'nab' => $baku['CO']->baku_mutu ?? null,
                    'baku_override' => $baku['CO']->baku_mutu ?? null,
                    'extra' => ['karakteristik' => $kategori],
                ];
            }
            if ($this->looksLikeJson($lap->hc ?? null)) {
                $rows[] = $this->jsonSkipRow('HC', $baku['HC']->baku_mutu ?? null, $satuan['HC'], ['karakteristik' => $kategori]);
            } else {
                $hasilHc = MdlEmisiKendaraanService::format($lap->hc, 'HC', $mdlCtx, $baku['HC']);
                $rows[] = [
                    'parameter' => 'HC',
                    'hasil_uji' => $this->scalarHasil($hasilHc),
                    'satuan' => $satuan['HC'],
                    'jenis_pengukuran' => 'HC',
                    'nab' => $baku['HC']->baku_mutu ?? null,
                    'baku_override' => $baku['HC']->baku_mutu ?? null,
                    'extra' => ['karakteristik' => $kategori],
                ];
            }
        }

        return $rows;
    }

    private function resolveBakuMutu(OrderDetail $sample, array $hasilRow, array $reg, array $cfg): array
    {
        if (!$this->nabResolver::isPlaceholderBaku($hasilRow['baku_override'] ?? null)) {
            return [
                'baku_mutu' => $hasilRow['baku_override'],
                'satuan' => $hasilRow['satuan'] ?? null,
                'sumber' => 'master',
            ];
        }

        $paramCandidates = array_values(array_unique(array_filter([
            $hasilRow['parameter'] ?? null,
            $this->parameterLabel($sample),
            preg_replace('/\s+—\s+.+$/u', '', (string) ($hasilRow['parameter'] ?? '')),
        ])));

        $bakumutu = null;
        if (!empty($reg['id'])) {
            foreach ($paramCandidates as $name) {
                $bakumutu = MasterBakumutu::where('id_regulasi', $reg['id'])
                    ->where('parameter', $name)
                    ->where('is_active', true)
                    ->first();
                if ($bakumutu) {
                    break;
                }
            }
        }

        $baku = $bakumutu->baku_mutu ?? null;
        $satuan = $bakumutu->satuan ?? ($hasilRow['satuan'] ?? null);
        $sumber = $bakumutu ? 'master' : null;

        if ($this->nabResolver::isPlaceholderBaku($baku) && !$this->nabResolver::isPlaceholderBaku($hasilRow['nab'] ?? null) && !is_array($hasilRow['nab'])) {
            $baku = $hasilRow['nab'];
            $sumber = 'nab';
        }

        if ($this->nabResolver::isPlaceholderBaku($baku)) {
            $computed = $this->nabResolver->resolve($sample, $hasilRow, $cfg, $reg);
            if (!$this->nabResolver::isPlaceholderBaku($computed)) {
                $baku = $computed;
                $sumber = 'computed';
            }
        }

        return [
            'baku_mutu' => $this->nabResolver::isPlaceholderBaku($baku) ? null : $baku,
            'satuan' => $satuan,
            'sumber' => $sumber,
        ];
    }

    private function compareHasilRow(OrderDetail $sample, string $titik, array $hasilRow, array $bakuInfo, array $reg, array $cfg): array
    {
        $defaultJenis = $hasilRow['default_jenis'] ?? $cfg['default_jenis'];
        $hasil = $hasilRow['hasil_uji'] ?? null;
        $baku = $bakuInfo['baku_mutu'] ?? null;
        $satuanHasil = $hasilRow['satuan'] ?? null;
        $satuanBaku = $bakuInfo['satuan'] ?? $satuanHasil;
        if (!empty($hasilRow['extra']['skip_json']) || $hasil === '[JSON]' || $this->looksLikeJson($hasil)) {
            $jenisSkip = $this->comparator->detectJenisPersyaratan($baku ?? '', $defaultJenis);
            return $this->makeRow(
                $sample,
                $titik,
                $hasilRow['parameter'],
                '[JSON]',
                $baku,
                $satuanBaku,
                $jenisSkip,
                $reg,
                self::STATUS_TIDAK_DAPAT_DIBANDINGKAN,
                'Hasil pengujian berbentuk JSON. Perbandingan otomatis dilewati.',
                $hasilRow['extra'] ?? []
            );
        }

        $hasilNorm = $this->nabResolver::normalizeComparableNumber($hasil) ?? $hasil;
        $bakuNorm = $this->nabResolver::normalizeComparableNumber($baku) ?? $baku;
        $jenis = $this->comparator->detectJenisPersyaratan($bakuNorm ?? '', $defaultJenis);

        if (!$this->hasValue($hasil) || $hasil === '-' || $hasil === '##') {
            return $this->makeRow($sample, $titik, $hasilRow['parameter'], $hasil, $baku, $satuanBaku, $jenis, $reg, self::STATUS_TIDAK_DAPAT_DIBANDINGKAN, 'Hasil pengujian tidak dapat dibandingkan dengan nilai persyaratan.', $hasilRow['extra'] ?? []);
        }

        if ($this->nabResolver::isPlaceholderBaku($baku)) {
            return $this->makeRow($sample, $titik, $hasilRow['parameter'], $hasilNorm, '-', $satuanBaku, $jenis, $reg, self::STATUS_TANPA_BAKU_MUTU, 'Baku mutu atau nilai persyaratan tidak tersedia.', $hasilRow['extra'] ?? []);
        }

        $gagal = $this->comparator->compareWithDefaultJenis($hasilNorm, $bakuNorm, $defaultJenis);
        if ($gagal === null) {
            return $this->makeRow($sample, $titik, $hasilRow['parameter'], $hasil, $baku, $satuanBaku, $jenis, $reg, self::STATUS_TIDAK_DAPAT_DIBANDINGKAN, 'Hasil pengujian tidak dapat dibandingkan dengan nilai persyaratan.', $hasilRow['extra'] ?? []);
        }

        $status = $gagal ? self::STATUS_TIDAK_MEMENUHI : self::STATUS_MEMENUHI;
        $message = $gagal ? 'Hasil pengujian tidak memenuhi persyaratan.' : null;

        return $this->makeRow($sample, $titik, $hasilRow['parameter'], $hasilNorm, $bakuNorm, $satuanBaku, $jenis, $reg, $status, $message, $hasilRow['extra'] ?? []);
    }

    private function makeRow(OrderDetail $sample, string $titik, $parameter, $hasil, $baku, $satuan, $jenis, array $reg, string $status, $message, array $extra): array
    {
        return [
            'no_sampel' => $sample->no_sampel,
            'titik_sampling' => $titik,
            'lokasi' => $titik,
            'parameter' => $parameter,
            'jenis_pengukuran' => $extra['jenis_pengukuran'] ?? $parameter,
            'hasil_uji' => ($hasil === null || $hasil === '') ? '-' : (string) $hasil,
            'baku_mutu' => ($baku === null || $baku === '') ? '-' : (string) $baku,
            'satuan' => $satuan ?: '-',
            'jenis_persyaratan' => $jenis,
            'id_regulasi' => $reg['id'] ?? null,
            'nama_regulasi' => $reg['nama'] ?? '-',
            'status' => $status,
            'message' => $message,
            'kategori_3' => $sample->kategori_3,
            'extra' => $extra,
        ];
    }

    private function snapshotPelanggaran(array $row): array
    {
        return [
            'no_sampel' => $row['no_sampel'],
            'titik_sampling' => $row['titik_sampling'],
            'lokasi' => $row['lokasi'],
            'parameter' => $row['parameter'],
            'jenis_pengukuran' => $row['jenis_pengukuran'],
            'hasil_uji' => $row['hasil_uji'],
            'baku_mutu' => $row['baku_mutu'],
            'jenis_perbandingan' => $row['jenis_persyaratan'],
            'satuan' => $row['satuan'],
            'id_regulasi' => $row['id_regulasi'],
            'nama_regulasi' => $row['nama_regulasi'],
            'extra' => $row['extra'] ?? [],
        ];
    }

    private function resolveTitik(OrderDetail $sample, string $resolver): string
    {
        $titik = trim((string) ($sample->keterangan_1 ?? ''));
        if ($titik !== '') {
            return $titik;
        }
        if ($resolver === 'pencahayaan') {
            $lap = DataLapanganCahaya::where('no_sampel', $sample->no_sampel)->first();
            return trim((string) ($lap->keterangan ?? '')) ?: '-';
        }
        return '-';
    }

    private function latestWs(string $noSampel)
    {
        return WsValueUdara::where('no_sampel', $noSampel)
            ->where('is_active', '1')
            ->orderByDesc('id')
            ->first()
            ?: WsValueUdara::where('no_sampel', $noSampel)->orderByDesc('id')->first();
    }

    private function firstFilledNab(array $candidates)
    {
        foreach ($candidates as $candidate) {
            if (!$this->nabResolver::isPlaceholderBaku($candidate) && !is_array($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function parseRegulasiList($regulasiRaw): array
    {
        if (empty($regulasiRaw)) {
            return [];
        }

        $decoded = is_array($regulasiRaw) ? $regulasiRaw : json_decode(html_entity_decode((string) $regulasiRaw, ENT_QUOTES, 'UTF-8'), true);
        if (!is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $item) {
            if (!is_string($item) || trim($item) === '') {
                continue;
            }
            $parts = explode('-', $item, 2);
            $id = isset($parts[0]) && is_numeric($parts[0]) ? (int) $parts[0] : null;
            if (!$id) {
                continue;
            }
            $nama = isset($parts[1]) ? trim($parts[1]) : null;
            if ($nama === null || $nama === '') {
                $master = MasterRegulasi::find($id);
                $nama = $master->peraturan ?? ('Regulasi #' . $id);
            }
            $result[] = [
                'id' => $id,
                'nama' => $nama,
                'raw' => $item,
            ];
        }

        return $result;
    }

    private function parameterLabel(OrderDetail $sample): string
    {
        $decoded = $this->decodeJson($sample->parameter);
        if (is_array($decoded) && isset($decoded[0])) {
            $parts = explode(';', (string) $decoded[0]);
            return isset($parts[1]) ? trim($parts[1]) : trim($parts[0]);
        }
        return trim((string) $sample->parameter);
    }

    private function decodeJson($raw)
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function jsonSkipRow(string $parameter, $nab = null, $satuan = null, array $extra = []): array
    {
        return [
            'parameter' => $parameter,
            'hasil_uji' => '[JSON]',
            'satuan' => $satuan,
            'jenis_pengukuran' => $parameter,
            'nab' => is_array($nab) ? null : $nab,
            'extra' => array_merge($extra, ['skip_json' => true]),
        ];
    }

    private function scalarHasil($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value) || is_object($value)) {
            return json_encode($value);
        }
        $str = trim((string) $value);
        return $str === '' ? null : $str;
    }

    private function hasValue($value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_array($value)) {
            return $value !== [];
        }
        $str = trim((string) $value);
        return $str !== '' && $str !== '-';
    }

    private function looksLikeJson($value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        if (is_array($value) || is_object($value)) {
            return true;
        }
        $trim = ltrim((string) $value);
        return $trim !== '' && ($trim[0] === '{' || $trim[0] === '[');
    }
}
