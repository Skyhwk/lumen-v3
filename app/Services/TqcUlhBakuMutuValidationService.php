<?php

namespace App\Services;

use App\Helpers\WsNilaiUjiResolver;
use App\Models\DetailLingkunganHidup;
use App\Models\DirectLainHeader;
use App\Models\LingkunganHeader;
use App\Models\MasterBakumutu;
use App\Models\MasterRegulasi;
use App\Models\MdlUdara;
use App\Models\OrderDetail;
use App\Models\PartikulatHeader;
use App\Models\Subkontrak;
use App\Models\TqcApproval;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use Illuminate\Support\Collection;

class TqcUlhBakuMutuValidationService
{
    private TqcBakuMutuValidationService $comparator;

    public function __construct(?TqcBakuMutuValidationService $comparator = null)
    {
        $this->comparator = $comparator ?: new TqcBakuMutuValidationService();
    }

    public function validateByNoLhp(string $noLhp): array
    {
        $samples = $this->queryUlhSamples()
            ->where('cfr', $noLhp)
            ->orderBy('id')
            ->get();

        return $this->buildResult($noLhp, $samples);
    }

    public function queryUlhSamples()
    {
        return OrderDetail::query()
            ->where('is_active', true)
            ->where('status', 1)
            ->where('kategori_2', TqcApproval::KATEGORI_2_UDARA)
            ->where('kategori_3', TqcApproval::KATEGORI_3_ULH);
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
        $satuanMap = WsNilaiUjiResolver::satuanIndexMap();

        foreach ($samples as $sample) {
            $titik = $sample->keterangan_1
                ?: optional(DetailLingkunganHidup::where('no_sampel', $sample->no_sampel)->first())->keterangan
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

            $headers = $this->fetchApprovedHeaders($sample->no_sampel);
            $this->attachWsValues($headers);

            $parameterIds = collect(json_decode($sample->parameter ?? '[]', true) ?: [])
                ->map(function ($item) {
                    $parts = explode(';', (string) $item);
                    return $parts[0] ?? null;
                })
                ->filter()
                ->values();

            $mdlLimitMap = WsNilaiUjiResolver::buildMdlLimitMap(
                MdlUdara::whereIn('parameter_id', $parameterIds)->get()
            );

            $durasiLapangan = DetailLingkunganHidup::where('no_sampel', $sample->no_sampel)
                ->pluck('durasi_pengambilan', 'parameter');

            $parameterNames = $headers->pluck('parameter')->filter()->unique()->values();
            $bakuMutuByRegulasi = [];
            foreach ($regulasiList as $reg) {
                $bakuMutuByRegulasi[$reg['id']] = $this->loadBakuMutuByParameter(
                    $reg['id'], $parameterNames, $durasiLapangan
                );
            }

            foreach ($headers as $header) {
                $parameterName = $header->parameter;
                if (!$parameterName) {
                    continue;
                }

                $lapanganDurasi = $durasiLapangan->get($parameterName);

                foreach ($regulasiList as $reg) {
                    $bakumutu = $bakuMutuByRegulasi[$reg['id']]->get($parameterName);
                    $satuan = $bakumutu->satuan ?? null;
                    $bakuMutuValue = $bakumutu->baku_mutu ?? null;
                    $durasi = $bakumutu->durasi_pengukuran
                        ?? $lapanganDurasi
                        ?? null;
                    $method = $bakumutu->method ?? null;
                    $namaHeader = $bakumutu->nama_header ?? null;

                    $header->satuan = $satuan;
                    $hasilUji = WsNilaiUjiResolver::resolve($header, $satuanMap, $mdlLimitMap);

                    // Fallback satuan-specific seperti Draft Ambient/ULH
                    if (($hasilUji === null || $hasilUji === '-' || $hasilUji === 'noWs') && $satuan) {
                        $hasilUji = $this->fallbackHasilBySatuan($header, $satuan) ?? $hasilUji;
                    }
                    if ($hasilUji === 'noWs') {
                        $hasilUji = '-';
                    }

                    // JSON multi-nilai (Gelombang/Medan/Sinar UV) → jangan dibanding otomatis
                    if ($this->looksLikeJsonHasil($hasilUji) || $this->headerHasJsonHasil($header)) {
                        $row = [
                            'no_sampel' => $sample->no_sampel,
                            'titik_sampling' => $titik,
                            'parameter' => $parameterName,
                            'hasil_uji' => '[JSON]',
                            'baku_mutu' => ($bakuMutuValue === null || $bakuMutuValue === '') ? '-' : (string) $bakuMutuValue,
                            'satuan' => $satuan ?: '-',
                            'durasi' => $durasi ?: '-',
                            'method' => $method,
                            'jenis_persyaratan' => $namaHeader,
                            'id_regulasi' => $reg['id'],
                            'nama_regulasi' => $reg['nama'],
                            'status' => TqcBakuMutuValidationService::STATUS_TIDAK_DAPAT_DIBANDINGKAN,
                            'message' => 'Hasil pengujian berbentuk JSON multi-nilai dan tidak dapat dibandingkan otomatis.',
                            'approved_by' => $header->approved_by ?? null,
                            'created_by' => $header->created_by ?? null,
                            'source' => $header->source ?? null,
                        ];
                        $parameters[] = $row;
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
            'kategori_2' => $first->kategori_2 ?? TqcApproval::KATEGORI_2_UDARA,
            'kategori_3' => $first->kategori_3 ?? TqcApproval::KATEGORI_3_ULH,
            'jumlah_sampel' => $samples->pluck('no_sampel')->unique()->count(),
            'samples' => $sampleMeta,
            'regulasi' => array_values($regulasiMap),
            'parameters' => $parameters,
            'detail_pelanggaran' => $detailPelanggaran,
            'is_melebihi_baku_mutu' => $isMelebihi,
            'requires_keterangan' => $isMelebihi,
            'sample_ids' => $samples->pluck('id')->values()->all(),
            'no_sampel_list' => $samples->pluck('no_sampel')->unique()->values()->all(),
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
        } elseif ($hasilUji === null || $hasilUji === '' || $hasilUji === '-' || $hasilUji === '##') {
            $status = TqcBakuMutuValidationService::STATUS_TIDAK_DAPAT_DIBANDINGKAN;
            $message = 'Hasil pengujian tidak dapat dibandingkan dengan baku mutu.';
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

    public function loadBakuMutuByParameter($idRegulasi, Collection $parameterNames, Collection $durasiLapangan): Collection
    {
        if ($parameterNames->isEmpty()) {
            return collect();
        }

        // Parameter "CO (8 Jam)" bisa tersimpan sebagai "CO" dengan kolom durasi terpisah.
        $baseNames = [];
        $suffixes = [];
        foreach ($parameterNames as $name) {
            if (preg_match('/^(.+?)\s*\(([^)]+)\)\s*$/u', $name, $matches)) {
                $baseNames[$name] = trim($matches[1]);
                if (preg_match('/\d\s*(?:jam|menit|detik|hari)\b/iu', $matches[2])) {
                    $suffixes[$name] = $matches[2];
                }
            }
        }

        $rows = MasterBakumutu::where('id_regulasi', $idRegulasi)
            ->where('is_active', true)
            ->whereIn('parameter', $parameterNames->concat($baseNames)->unique()->values())
            ->get(['parameter', 'durasi_pengukuran', 'baku_mutu', 'satuan', 'method', 'nama_header'])
            ->groupBy(fn ($row) => mb_strtolower(trim($row->parameter)));

        $result = collect();
        foreach ($parameterNames as $name) {
            $candidates = $rows->get(mb_strtolower(trim($name)));
            if (!$candidates && isset($baseNames[$name])) {
                $candidates = $rows->get(mb_strtolower($baseNames[$name]));
            }
            if (!$candidates) {
                continue;
            }

            $byDuration = $candidates->groupBy(fn ($row) => $this->normalizeDuration($row->durasi_pengukuran));
            $field = $this->normalizeDuration($durasiLapangan->get($name));
            $suffix = $this->normalizeDuration($suffixes[$name] ?? null);
            $matched = ($field !== '' ? $byDuration->get($field) : null)
                ?? ($suffix !== '' ? $byDuration->get($suffix) : null)
                ?? $byDuration->get('');

            // Tanpa informasi durasi, gunakan satu-satunya pilihan jika tidak ambigu.
            if (!$matched && $field === '' && $suffix === '' && $byDuration->count() === 1) {
                $matched = $byDuration->first();
            }
            if ($matched) {
                $result->put($name, $matched->first());
            }
        }

        return $result;
    }

    private function normalizeDuration($duration): string
    {
        // FDL dapat menyimpan "8 Jam, " saat menit kosong. Hindari LIKE "8 Jam" yang cocok dengan "18 Jam".
        $value = strtolower(preg_replace('/\s+/u', '', (string) $duration));
        return $value === '-' ? '' : rtrim($value, ',');
    }

    private function looksLikeJsonHasil($value): bool
    {
        if ($value === null || $value === '' || $value === '-' || $value === '[JSON]') {
            return false;
        }
        $trim = ltrim((string) $value);
        return $trim !== '' && ($trim[0] === '{' || $trim[0] === '[');
    }

    private function headerHasJsonHasil($header): bool
    {
        foreach (['ws_udara', 'ws_value_linkungan'] as $rel) {
            $ws = $header->$rel ?? null;
            if (!$ws) {
                continue;
            }
            $arr = is_array($ws) ? $ws : $ws->toArray();
            foreach ($arr as $val) {
                if (!is_string($val) || $val === '') {
                    continue;
                }
                $trim = ltrim($val);
                if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                    return true;
                }
            }
        }
        return false;
    }

    private function fallbackHasilBySatuan($header, string $satuan)
    {
        $ws = $header->ws_udara ?? $header->ws_value_linkungan ?? null;
        if (!$ws) {
            return null;
        }

        $has = function ($key) use ($ws) {
            return isset($ws->$key) && $ws->$key !== null && $ws->$key !== '';
        };

        $satuanNorm = mb_strtolower(str_replace(['³', ' '], ['3', ''], $satuan));

        if (in_array($satuanNorm, ['mg/m3', 'mg/m³'], true) || str_contains($satuan, 'mg/m')) {
            if ($has('f_koreksi_2')) return (string) $ws->f_koreksi_2;
            if ($has('hasil2')) return (string) $ws->hasil2;
        }
        if (in_array($satuanNorm, ['bds'], true)) {
            if ($has('f_koreksi_3')) return (string) $ws->f_koreksi_3;
            if ($has('hasil3')) return (string) $ws->hasil3;
        }
        if (str_contains($satuanNorm, 'µg/m') || str_contains($satuanNorm, 'ug/m')) {
            if ($has('f_koreksi_1')) return (string) $ws->f_koreksi_1;
            if ($has('hasil1')) return (string) $ws->hasil1;
        }

        return null;
    }

    private function fetchApprovedHeaders(string $noSampel): Collection
    {
        $direct = DirectLainHeader::query()
            ->where('no_sampel', $noSampel)
            ->where('is_approve', 1)
            ->where('is_active', 1)
            ->where('status', 0)
            ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
            ->addSelect(\DB::raw("'direct' as data_type"))
            ->get();

        $lingkungan = LingkunganHeader::query()
            ->where('no_sampel', $noSampel)
            ->where('is_approved', 1)
            ->where('is_active', 1)
            ->where('status', 0)
            ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
            ->addSelect(\DB::raw("'lingkungan' as data_type"))
            ->get();

        $subkontrak = Subkontrak::query()
            ->where('no_sampel', $noSampel)
            ->where('is_approve', 1)
            ->where('is_active', 1)
            ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'is_active')
            ->addSelect(\DB::raw('lhps as status'))
            ->addSelect(\DB::raw("'subKontrak' as data_type"))
            ->get();

        $partikulat = PartikulatHeader::query()
            ->where('no_sampel', $noSampel)
            ->where('is_approve', 1)
            ->where('is_active', 1)
            ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
            ->addSelect(\DB::raw("'partikulat' as data_type"))
            ->get();

        // ID header hanya unik di tabel asal. Eloquent merge() menimpa ID yang sama.
        return $lingkungan->toBase()
            ->merge($subkontrak)
            ->merge($direct)
            ->merge($partikulat)
            ->each(function ($item) {
                $labels = [
                    'lingkungan' => 'Lingkungan',
                    'subKontrak' => 'Subkontrak',
                    'direct' => 'Direct Lain',
                    'partikulat' => 'Partikulat',
                ];
                $item->source = $labels[$item->data_type] ?? null;
            });
    }

    private function attachWsValues(Collection $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $fkMap = [
            'lingkungan' => 'id_lingkungan_header',
            'direct' => 'id_direct_lain_header',
            'subKontrak' => 'id_subkontrak',
            'partikulat' => 'id_partikulat_header',
        ];

        $idsByFk = [];
        foreach ($fkMap as $dataType => $fk) {
            $ids = $items->where('data_type', $dataType)->pluck('id')->filter()->values();
            if ($ids->isNotEmpty()) {
                $idsByFk[$fk] = $ids;
            }
        }

        $wsMaps = [];
        if ($idsByFk !== []) {
            $rows = WsValueUdara::query()
                ->where('is_active', true)
                ->where(function ($q) use ($idsByFk) {
                    foreach ($idsByFk as $fk => $ids) {
                        $q->orWhereIn($fk, $ids);
                    }
                })
                ->get();

            foreach ($idsByFk as $fk => $ids) {
                $wsMaps[$fk] = [];
                $idSet = array_flip($ids->all());
                foreach ($rows as $row) {
                    $hid = $row->$fk;
                    if ($hid !== null && isset($idSet[$hid])) {
                        $wsMaps[$fk][$hid] = $row;
                    }
                }
            }
        }

        $lingkunganIds = $items->where('data_type', 'lingkungan')->pluck('id');
        $wsLingkungan = $lingkunganIds->isEmpty()
            ? collect()
            : WsValueLingkungan::whereIn('lingkungan_header_id', $lingkunganIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('lingkungan_header_id');

        foreach ($items as $item) {
            $fk = $fkMap[$item->data_type] ?? null;
            if ($fk) {
                $item->setRelation('ws_udara', $wsMaps[$fk][$item->id] ?? null);
            }
            if ($item->data_type === 'lingkungan') {
                $item->setRelation('ws_value_linkungan', $wsLingkungan->get($item->id));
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
