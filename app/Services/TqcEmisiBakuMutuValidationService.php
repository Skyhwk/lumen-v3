<?php

namespace App\Services;

use App\Helpers\HelperSatuan;
use App\Models\DataLapanganEmisiCerobong;
use App\Models\EmisiCerobongHeader;
use App\Models\IsokinetikHeader;
use App\Models\MasterBakumutu;
use App\Models\MasterRegulasi;
use App\Models\MdlEmisi;
use App\Models\OrderDetail;
use App\Models\TqcApproval;
use App\Models\WsValueEmisiCerobong;
use Illuminate\Support\Collection;

/**
 * Validasi baku mutu TQC Emisi (STB / Isokinetik) per No. LHP.
 *
 * Mode:
 * - stb  → kategori 34, parameter tanpa Iso-
 * - iso  → kategori 34+Iso- atau 119, header cerobong + isokinetik
 */
class TqcEmisiBakuMutuValidationService
{
    public const MODE_STB = 'stb';
    public const MODE_ISO = 'iso';

    private TqcBakuMutuValidationService $comparator;
    private string $mode;

    public function __construct(string $mode = self::MODE_STB, ?TqcBakuMutuValidationService $comparator = null)
    {
        $this->mode = $mode === self::MODE_ISO ? self::MODE_ISO : self::MODE_STB;
        $this->comparator = $comparator ?: new TqcBakuMutuValidationService();
    }

    public function validateByNoLhp(string $noLhp): array
    {
        $samples = $this->querySamples()
            ->where('cfr', $noLhp)
            ->orderBy('id')
            ->get();

        return $this->buildResult($noLhp, $samples);
    }

    public function querySamples()
    {
        $q = OrderDetail::query()
            ->where('is_active', true)
            ->where('status', 1)
            ->where('kategori_2', TqcApproval::KATEGORI_2_EMISI);

        if ($this->mode === self::MODE_ISO) {
            return $q->where(function ($inner) {
                $inner->where('kategori_3', TqcApproval::KATEGORI_3_EMISI_ISO)
                    ->orWhere(function ($q2) {
                        $q2->where('kategori_3', TqcApproval::KATEGORI_3_EMISI_STB)
                            ->where('parameter', 'like', '%Iso-%');
                    });
            });
        }

        return $q->where('kategori_3', TqcApproval::KATEGORI_3_EMISI_STB)
            ->where('parameter', 'not like', '%Iso-%');
    }

    /**
     * @param  Collection|OrderDetail[]  $samples
     */
    private function buildResult(string $noLhp, Collection $samples): array
    {
        $parameters = [];
        $detailPelanggaran = [];
        $regulasiMap = [];
        $sampleMeta = [];

        foreach ($samples as $sample) {
            $titik = $sample->keterangan_1
                ?: optional(DataLapanganEmisiCerobong::where('no_sampel', $sample->no_sampel)->first())->titik_koordinat
                ?: optional(DataLapanganEmisiCerobong::where('no_sampel', $sample->no_sampel)->first())->keterangan
                ?: '-';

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
                'kategori_2' => $sample->kategori_2,
                'kategori_3' => $sample->kategori_3,
                'regulasi' => $regulasiList,
            ];

            $parameterEntries = collect(json_decode($sample->parameter ?? '[]', true) ?: [])
                ->map(function ($item) {
                    $parts = explode(';', (string) $item);
                    return [
                        'id' => $parts[0] ?? null,
                        'name' => isset($parts[1]) ? trim($parts[1]) : trim(end($parts)),
                    ];
                })
                ->filter(fn ($p) => !empty($p['name']))
                ->values();

            $parameterNames = $parameterEntries->pluck('name')->all();
            $parameterIds = $parameterEntries->pluck('id')->filter()->values();

            $headers = $this->fetchApprovedHeaders($sample->no_sampel, $parameterNames);
            $this->attachWsValues($headers);

            $mdlMap = MdlEmisi::whereIn('parameter_id', $parameterIds)->get();
            $durasi = optional(DataLapanganEmisiCerobong::where('no_sampel', $sample->no_sampel)->first())->waktu_pengambilan;

            foreach ($headers as $header) {
                $parameterName = $header->parameter;
                if (!$parameterName) {
                    continue;
                }

                foreach ($regulasiList as $reg) {
                    $bakumutu = $this->resolveBakumutu($header->id_parameter, $parameterName, $reg['id']);
                    $satuan = $bakumutu->satuan ?? null;
                    $bakuMutuValue = $bakumutu->baku_mutu ?? null;
                    $method = $bakumutu->method ?? null;
                    $namaHeader = $bakumutu->nama_header ?? null;

                    $hasilUji = $this->resolveHasilUji($header, $satuan, $mdlMap);

                    // Multi-nilai JSON (Iso-Debu/Traverse/Velo/DMW/Moisture/ResTime, dll) → skip banding
                    if ($this->looksLikeJsonHasil($hasilUji) || $this->isMultiNilaiIsoParameter($parameterName)) {
                        continue;
                    }

                    $row = $this->compareRow(
                        $sample->no_sampel,
                        $titik,
                        $parameterName,
                        $hasilUji,
                        $bakuMutuValue,
                        $satuan,
                        $durasi,
                        $method,
                        $namaHeader,
                        $reg,
                        $header->approved_by ?? null,
                        $header->created_by ?? null,
                        $header->source ?? null
                    );

                    $parameters[] = $row;

                    if ($row['status'] === TqcBakuMutuValidationService::STATUS_MELEBIHI) {
                        $detailPelanggaran[] = [
                            'no_sampel' => $sample->no_sampel,
                            'titik_sampling' => $titik,
                            'parameter' => $parameterName,
                            'hasil_uji' => (string) $row['hasil_uji'],
                            'baku_mutu' => (string) $row['baku_mutu'],
                            'satuan' => $row['satuan'],
                            'id_regulasi' => $reg['id'],
                            'nama_regulasi' => $reg['nama'],
                            'durasi' => $durasi,
                        ];
                    }
                }
            }
        }

        $isMelebihi = count($detailPelanggaran) > 0;
        $first = $samples->first();

        return [
            'no_lhp' => $noLhp,
            'nama_perusahaan' => $first->nama_perusahaan ?? null,
            'kategori_2' => $first->kategori_2 ?? TqcApproval::KATEGORI_2_EMISI,
            'kategori_3' => $first->kategori_3 ?? ($this->mode === self::MODE_ISO
                ? TqcApproval::KATEGORI_3_EMISI_ISO
                : TqcApproval::KATEGORI_3_EMISI_STB),
            'jumlah_sampel' => $samples->pluck('no_sampel')->unique()->count(),
            'samples' => $sampleMeta,
            'regulasi' => array_values($regulasiMap),
            'parameters' => $parameters,
            'detail_pelanggaran' => $detailPelanggaran,
            'is_melebihi_baku_mutu' => $isMelebihi,
            'requires_keterangan' => $isMelebihi,
            'sample_ids' => $samples->pluck('id')->values()->all(),
            'no_sampel_list' => $samples->pluck('no_sampel')->unique()->values()->all(),
            'mode' => $this->mode,
        ];
    }

    private function compareRow(
        string $noSampel,
        string $titik,
        string $parameterName,
        $hasilUji,
        $bakuMutuValue,
        $satuan,
        $durasi,
        $method,
        $namaHeader,
        array $regulasi,
        $approvedBy,
        $createdBy,
        $source
    ): array {
        $status = TqcBakuMutuValidationService::STATUS_TANPA_BAKU_MUTU;
        $message = null;

        if ($bakuMutuValue === null || trim((string) $bakuMutuValue) === '' || trim((string) $bakuMutuValue) === '-') {
            $status = TqcBakuMutuValidationService::STATUS_TANPA_BAKU_MUTU;
            $message = 'Baku mutu tidak tersedia untuk parameter dan regulasi ini.';
            $bakuMutuValue = '-';
        } elseif ($hasilUji === null || $hasilUji === '' || $hasilUji === '-' || $hasilUji === '##' || $hasilUji === 'noWs') {
            $status = TqcBakuMutuValidationService::STATUS_TIDAK_DAPAT_DIBANDINGKAN;
            $message = 'Hasil pengujian tidak dapat dibandingkan dengan baku mutu.';
            $hasilUji = ($hasilUji === 'noWs' || $hasilUji === null || $hasilUji === '') ? '-' : $hasilUji;
        } else {
            $comparison = $this->comparator->compareValues($hasilUji, $bakuMutuValue);
            if ($comparison === null) {
                $status = TqcBakuMutuValidationService::STATUS_TIDAK_DAPAT_DIBANDINGKAN;
                $message = 'Format hasil pengujian atau baku mutu tidak dapat dibandingkan.';
            } elseif ($comparison === true) {
                $status = TqcBakuMutuValidationService::STATUS_MELEBIHI;
                $message = 'Hasil pengujian melampaui baku mutu.';
            } else {
                $status = TqcBakuMutuValidationService::STATUS_MEMENUHI;
                $message = 'Hasil pengujian memenuhi baku mutu.';
            }
        }

        return [
            'no_sampel' => $noSampel,
            'titik_sampling' => $titik,
            'parameter' => $parameterName,
            'hasil_uji' => ($hasilUji === null || $hasilUji === '') ? '-' : (string) $hasilUji,
            'baku_mutu' => ($bakuMutuValue === null || $bakuMutuValue === '') ? '-' : (string) $bakuMutuValue,
            'satuan' => $satuan ?: '-',
            'durasi' => $durasi ?: '-',
            'method' => $method,
            'jenis_persyaratan' => $namaHeader,
            'id_regulasi' => $regulasi['id'],
            'nama_regulasi' => $regulasi['nama'],
            'status' => $status,
            'message' => $message,
            'approved_by' => $approvedBy,
            'created_by' => $createdBy,
            'source' => $source,
        ];
    }

    private function resolveBakumutu($idParameter, string $parameterName, int $idRegulasi): ?MasterBakumutu
    {
        if ($idParameter) {
            $byId = MasterBakumutu::where('id_regulasi', $idRegulasi)
                ->where('id_parameter', $idParameter)
                ->where('is_active', true)
                ->first();
            if ($byId) {
                return $byId;
            }
        }

        return MasterBakumutu::where('id_regulasi', $idRegulasi)
            ->where('parameter', $parameterName)
            ->where('is_active', true)
            ->first();
    }

    private function resolveHasilUji($header, $satuan, Collection $mdlMap)
    {
        $ws = $header->ws_value_cerobong ?? $header->ws_value ?? null;
        if (!$ws) {
            return 'noWs';
        }

        $wsArr = is_array($ws) ? $ws : $ws->toArray();
        $index = HelperSatuan::emisi($satuan);
        $nilai = null;

        if ($index === null || $index === '') {
            $min = config('column_ws.ws_value_emisi.min', 0);
            $max = config('column_ws.ws_value_emisi.max', 10);

            for ($i = $min; $i <= $max; $i++) {
                $key = $i === 0 ? 'f_koreksi_c' : "f_koreksi_c$i";
                if (!empty($wsArr[$key])) {
                    $nilai = $wsArr[$key];
                    break;
                }
            }

            if ($nilai === null || $nilai === '') {
                for ($i = $min; $i <= $max; $i++) {
                    $key = $i === 0 ? 'C' : "C$i";
                    if ($i === 3) {
                        $nilai = !empty($wsArr[$key]) ? $wsArr[$key] : ($wsArr['C3_persen'] ?? null);
                    } elseif (!empty($wsArr[$key])) {
                        $nilai = $wsArr[$key];
                    }
                    if (!empty($nilai)) {
                        break;
                    }
                }
            }

            // Fallback isokinetik multi-nilai JSON
            if (($nilai === null || $nilai === '') && !empty($wsArr['hasil_isokinetik'])) {
                $nilai = $wsArr['hasil_isokinetik'];
            }

            $nilai = $nilai ?? '-';
        } else {
            $fKoreksiKey = "f_koreksi_c$index";
            $hasilKey = "C$index";
            $nilai = $wsArr[$fKoreksiKey] ?? $wsArr[$hasilKey] ?? '-';
        }

        // MDL threshold
        if ($nilai && $nilai !== '-' && !str_contains((string) $nilai, '<') && $header->id_parameter) {
            $colToSearch = 'C' . ($index ?: 1);
            if ($index === '' || $index === null) {
                $colToSearch = 'C1';
            }
            $mdlRow = $mdlMap->where('parameter_id', $header->id_parameter)->whereNotNull($colToSearch)->first();
            if ($mdlRow && is_numeric($nilai) && (float) $mdlRow->$colToSearch > (float) $nilai) {
                $nilai = '<' . $mdlRow->$colToSearch;
            }
        }

        return $nilai;
    }

    private function looksLikeJsonHasil($value): bool
    {
        if ($value === null || $value === '' || $value === '-' || $value === '[JSON]' || $value === 'noWs') {
            return false;
        }
        $trim = ltrim((string) $value);
        return $trim !== '' && ($trim[0] === '{' || $trim[0] === '[');
    }

    /**
     * Parameter Iso method yang hasilnya selalu multi-field (bukan baku mutu tunggal).
     */
    private function isMultiNilaiIsoParameter(string $parameterName): bool
    {
        $name = mb_strtolower(trim($parameterName));
        foreach ([
            'iso-debu',
            'iso-traverse',
            'iso-velo',
            'iso-dmw',
            'iso-moisture',
            'iso-restime',
            'iso-res time',
            'iso-res_time',
        ] as $needle) {
            if (str_contains($name, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function fetchApprovedHeaders(string $noSampel, array $parameterNames): Collection
    {
        $cerobong = EmisiCerobongHeader::query()
            ->where('no_sampel', $noSampel)
            ->where('is_approved', 1)
            ->where('status', 0)
            ->where('is_active', 1)
            ->when(!empty($parameterNames), fn ($q) => $q->whereIn('parameter', $parameterNames))
            ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
            ->addSelect(\DB::raw("'cerobong' as data_type"))
            ->get();

        if ($this->mode !== self::MODE_ISO) {
            return $cerobong->each(function ($item) {
                $item->source = 'Emisi Cerobong';
            });
        }

        $isokinetik = IsokinetikHeader::query()
            ->where('no_sampel', $noSampel)
            ->where('is_approved', 1)
            ->where('status', 0)
            ->where('is_active', 1)
            ->when(!empty($parameterNames), fn ($q) => $q->whereIn('parameter', $parameterNames))
            ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
            ->addSelect(\DB::raw("'isokinetik' as data_type"))
            ->get();

        return $cerobong->merge($isokinetik)->each(function ($item) {
            $item->source = $item->data_type === 'isokinetik' ? 'Isokinetik' : 'Emisi Cerobong';
        });
    }

    private function attachWsValues(Collection $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $cerobongIds = $items->where('data_type', 'cerobong')->pluck('id')->filter();
        $isoIds = $items->where('data_type', 'isokinetik')->pluck('id')->filter();

        $wsCerobong = $cerobongIds->isEmpty()
            ? collect()
            : WsValueEmisiCerobong::whereIn('id_emisi_cerobong_header', $cerobongIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id_emisi_cerobong_header');

        $wsIso = $isoIds->isEmpty()
            ? collect()
            : WsValueEmisiCerobong::whereIn('id_isokinetik', $isoIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('id_isokinetik');

        foreach ($items as $item) {
            if ($item->data_type === 'cerobong') {
                $item->setRelation('ws_value_cerobong', $wsCerobong->get($item->id));
            } elseif ($item->data_type === 'isokinetik') {
                $ws = $wsIso->get($item->id);
                $item->setRelation('ws_value', $ws);
                $item->setRelation('ws_value_cerobong', $ws);
            }
        }
    }

    public function parseRegulasiList($regulasiRaw): array
    {
        if (empty($regulasiRaw)) {
            return [];
        }

        $decoded = is_array($regulasiRaw) ? $regulasiRaw : json_decode($regulasiRaw, true);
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
}
