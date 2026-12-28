<?php

namespace App\Services;

use App\Models\DataLapanganAir;
use App\Models\MasterBakumutu;
use App\Models\MasterRegulasi;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\SampelDiantar;
use Illuminate\Support\Collection;

class TqcBakuMutuValidationService
{
    public const STATUS_MELEBIHI = 'melebihi';
    public const STATUS_MEMENUHI = 'memenuhi';
    public const STATUS_TIDAK_DAPAT_DIBANDINGKAN = 'tidak_dapat_dibandingkan';
    public const STATUS_TANPA_BAKU_MUTU = 'tanpa_baku_mutu';

    /**
     * Validasi seluruh sampel aktif status TQC (1) untuk satu No. LHP.
     */
    public function validateByNoLhp(string $noLhp, string $kategori2 = '1-Air'): array
    {
        $samples = OrderDetail::with(['wsValueAir', 'dataLapanganAir'])
            ->where('is_active', true)
            ->where('status', 1)
            ->where('kategori_2', $kategori2)
            ->where('cfr', $noLhp)
            ->orderBy('id')
            ->get();

        return $this->buildResult($noLhp, $samples);
    }

    /**
     * Validasi satu order detail (untuk modal detail per sampel).
     */
    public function validateOrderDetail(OrderDetail $orderDetail): array
    {
        $orderDetail->loadMissing(['wsValueAir', 'dataLapanganAir']);

        return $this->buildResult($orderDetail->cfr ?: $orderDetail->no_sampel, collect([$orderDetail]));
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
            $sampleMeta[] = [
                'id' => $sample->id,
                'no_sampel' => $sample->no_sampel,
                'nama_perusahaan' => $sample->nama_perusahaan,
                'no_order' => $sample->no_order,
                'no_quotation' => $sample->no_quotation,
                'kategori_2' => $sample->kategori_2,
                'kategori_3' => $sample->kategori_3,
                'regulasi' => $this->parseRegulasiList($sample->regulasi),
            ];

            $regulasiList = $this->parseRegulasiList($sample->regulasi);
            foreach ($regulasiList as $reg) {
                $regulasiMap[$reg['id']] = $reg;
            }

            $hasilMap = $this->resolveHasilByParameter($sample);

            foreach ($hasilMap as $parameterName => $hasilInfo) {
                foreach ($regulasiList as $reg) {
                    $row = $this->compareParameter(
                        $sample->no_sampel,
                        $parameterName,
                        $hasilInfo,
                        $reg
                    );
                    $parameters[] = $row;

                    if ($row['status'] === self::STATUS_MELEBIHI) {
                        $detailPelanggaran[] = [
                            'no_sampel' => $sample->no_sampel,
                            'parameter' => $parameterName,
                            'hasil_uji' => (string) $row['hasil_uji'],
                            'baku_mutu' => (string) $row['baku_mutu'],
                            'satuan' => $row['satuan'],
                            'id_regulasi' => $reg['id'],
                            'nama_regulasi' => $reg['nama'],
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
            'kategori_2' => $first->kategori_2 ?? null,
            'kategori_3' => $first->kategori_3 ?? null,
            'samples' => $sampleMeta,
            'regulasi' => array_values($regulasiMap),
            'parameters' => $parameters,
            'detail_pelanggaran' => $detailPelanggaran,
            'is_melebihi_baku_mutu' => $isMelebihi,
            'requires_keterangan' => $isMelebihi,
            'sample_ids' => $samples->pluck('id')->values()->all(),
            'no_sampel_list' => $samples->pluck('no_sampel')->values()->all(),
        ];
    }

    /**
     * @return array<int, array{id:int,nama:string,raw:string}>
     */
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

    /**
     * Ambil hasil yang akan dilaporkan per parameter (koreksi > hasil_3 > hasil_2 > hasil_1 + lapangan).
     *
     * @return array<string, array{hasil_uji:mixed,satuan:?string,sumber:string,hasil_json:?array}>
     */
    private function resolveHasilByParameter(OrderDetail $sample): array
    {
        $map = [];
        $parameterList = json_decode($sample->parameter ?? '[]', true);
        if (!is_array($parameterList)) {
            $parameterList = [];
        }

        $orderedNames = [];
        foreach ($parameterList as $paramItem) {
            $parts = explode(';', (string) $paramItem);
            $name = isset($parts[1]) ? trim($parts[1]) : trim($parts[0]);
            if ($name !== '') {
                $orderedNames[] = $name;
            }
        }

        if ($sample->wsValueAir) {
            foreach ($sample->wsValueAir as $ws) {
                $child = null;
                $lhps = null;

                if ($ws->id_colorimetri && $ws->colorimetri) {
                    $child = $ws->colorimetri;
                    $lhps = (int) ($child->lhps ?? 0);
                } elseif ($ws->id_gravimetri && $ws->gravimetri) {
                    $child = $ws->gravimetri;
                    $lhps = (int) ($child->lhps ?? 0);
                } elseif ($ws->id_titrimetri && $ws->titrimetri) {
                    $child = $ws->titrimetri;
                    $lhps = (int) ($child->lhps ?? 0);
                } elseif ($ws->id_subkontrak && $ws->subkontrak) {
                    $child = $ws->subkontrak;
                    $lhps = (int) ($child->lhps ?? 0);
                }

                if (!$child || $lhps !== 1) {
                    continue;
                }

                $parameterName = $child->parameter ?: $ws->parameter;
                if (!$parameterName) {
                    continue;
                }

                $resolved = $this->resolveReportedHasil($ws);

                $map[$parameterName] = [
                    'hasil_uji' => $resolved['hasil_uji'],
                    'satuan' => null,
                    'sumber' => 'lab',
                    'hasil_json' => $resolved['hasil_json'],
                    'is_complex_json' => $resolved['is_complex_json'],
                ];
            }
        }

        // Data lapangan / SD untuk pH & Suhu
        $lapanganHasil = $this->resolveLapanganHasil($sample);
        foreach ($lapanganHasil as $name => $info) {
            if (!isset($map[$name]) || $map[$name]['hasil_uji'] === null || $map[$name]['hasil_uji'] === '') {
                $map[$name] = $info;
            }
        }

        // Pastikan parameter order ikut daftar order_detail (meski belum ada hasil)
        $ordered = [];
        foreach ($orderedNames as $name) {
            if (isset($map[$name])) {
                $ordered[$name] = $map[$name];
            } else {
                $ordered[$name] = [
                    'hasil_uji' => null,
                    'satuan' => null,
                    'sumber' => 'empty',
                    'hasil_json' => null,
                    'is_complex_json' => false,
                ];
            }
        }

        // Parameter lab ekstra yang tidak ada di daftar parameter (aman di-append)
        foreach ($map as $name => $info) {
            if (!isset($ordered[$name])) {
                $ordered[$name] = $info;
            }
        }

        return $ordered;
    }

    /**
     * @return array{hasil_uji:?string,hasil_json:?array,is_complex_json:bool}
     */
    private function resolveReportedHasil($ws): array
    {
        $hasilJson = null;
        if (!empty($ws->hasil_json)) {
            $decodedJson = is_array($ws->hasil_json) ? $ws->hasil_json : json_decode($ws->hasil_json, true);
            if (!is_array($decodedJson)) {
                $decodedJson = json_decode(stripslashes((string) $ws->hasil_json), true);
            }
            $hasilJson = is_array($decodedJson) ? $decodedJson : null;
        }

        $raw = null;
        if ($ws->faktor_koreksi !== null && $ws->faktor_koreksi !== '') {
            $raw = $ws->faktor_koreksi;
        } elseif ($ws->hasil_3 !== null && $ws->hasil_3 !== '') {
            $raw = $ws->hasil_3;
        } elseif ($ws->hasil_2 !== null && $ws->hasil_2 !== '') {
            $raw = $ws->hasil_2;
        } elseif ($ws->hasil !== null && $ws->hasil !== '') {
            $raw = $ws->hasil;
        }

        // Biota (Plankton/Benthos/Necton): hasil di kolom hasil_json, banding otomatis di-skip
        if ($hasilJson !== null && ($raw === null || trim((string) $raw) === '')) {
            return [
                'hasil_uji' => null,
                'hasil_json' => $hasilJson,
                'is_complex_json' => true,
            ];
        }

        if ($raw === null) {
            return [
                'hasil_uji' => null,
                'hasil_json' => $hasilJson,
                'is_complex_json' => $hasilJson !== null,
            ];
        }

        $extracted = $this->extractComparableHasil($raw);
        if (is_array($extracted) && ($extracted['complex'] ?? false)) {
            return [
                'hasil_uji' => null,
                'hasil_json' => $extracted['json'] ?? $hasilJson,
                'is_complex_json' => true,
            ];
        }

        return [
            'hasil_uji' => $this->normalizeHasilDisplay(is_array($extracted) ? ($extracted['value'] ?? null) : $extracted),
            'hasil_json' => $hasilJson,
            'is_complex_json' => false,
        ];
    }

    /**
     * Ambil nilai yang dibandingkan dari hasil uji.
     * - Endotoksin JSON → hasil_pengujian
     * - Biota nested JSON → complex (skip banding)
     *
     * @return string|array|null string nilai, atau ['complex'=>true,'json'=>array]
     */
    public function extractComparableHasil($raw)
    {
        if ($raw === null) {
            return null;
        }

        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }

        $decoded = null;
        if ($this->looksLikeJsonObject($value)) {
            $decoded = json_decode($value, true);
            if (!is_array($decoded)) {
                $decoded = json_decode(stripslashes($value), true);
            }
        }

        if (is_array($decoded)) {
            // Array list / struktur biota nested → tidak dibandingkan otomatis
            if ($this->isComplexBiotaStructure($decoded)) {
                return ['complex' => true, 'json' => $decoded];
            }

            $candidates = [
                'hasil_pengujian',
                'hasil pengujian',
                'hasil_uji',
                'hasil uji',
            ];

            foreach ($candidates as $key) {
                if (array_key_exists($key, $decoded) && $decoded[$key] !== null && $decoded[$key] !== '' && !is_array($decoded[$key])) {
                    return trim((string) $decoded[$key]);
                }
            }

            // fallback: key mengandung hasil + uji/pengujian (bukan control)
            foreach ($decoded as $key => $val) {
                if (is_array($val) || $val === null || $val === '') {
                    continue;
                }
                $normalizedKey = strtolower(str_replace('_', ' ', (string) $key));
                if (
                    (strpos($normalizedKey, 'hasil') !== false)
                    && (strpos($normalizedKey, 'uji') !== false || strpos($normalizedKey, 'pengujian') !== false)
                    && strpos($normalizedKey, 'control') === false
                    && strpos($normalizedKey, 'kontrol') === false
                ) {
                    return trim((string) $val);
                }
            }

            // Object JSON tanpa field hasil yang jelas → skip
            return ['complex' => true, 'json' => $decoded];
        }

        return $value;
    }

    private function isComplexBiotaStructure(array $decoded): bool
    {
        // list JSON (Plankton/Benthos/Necton)
        if (array_keys($decoded) === range(0, count($decoded) - 1)) {
            return true;
        }

        // nested biota markers
        foreach (['data', 'result', 'name'] as $marker) {
            if (array_key_exists($marker, $decoded) && is_array($decoded[$marker])) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeJsonObject(string $value): bool
    {
        $trim = ltrim($value);
        return $trim !== '' && ($trim[0] === '{' || $trim[0] === '[');
    }

    private function normalizeHasilDisplay($value)
    {
        if ($value === null) {
            return null;
        }

        return trim((string) $value);
    }

    private function resolveLapanganHasil(OrderDetail $sample): array
    {
        $result = [];
        $parameterList = json_decode($sample->parameter ?? '[]', true) ?: [];
        $hasPh = false;
        $hasSuhu = false;

        foreach ($parameterList as $paramItem) {
            $name = explode(';', (string) $paramItem);
            $name = isset($name[1]) ? trim($name[1]) : trim($name[0]);
            if ($name === 'pH') {
                $hasPh = true;
            }
            if ($name === 'Suhu' || $name === 'Suhu (NA)') {
                $hasSuhu = true;
            }
        }

        $ph = null;
        $suhu = null;

        if ($sample->kategori_1 === 'SD') {
            $sd = SampelDiantar::with('detail')
                ->where('no_order', $sample->no_order)
                ->when(!empty($sample->periode), function ($q) use ($sample) {
                    $q->where('periode_kontrak', $sample->periode);
                })
                ->first();

            if ($sd && $sd->detail) {
                foreach ($sd->detail as $detail) {
                    $internal = json_decode($detail->internal_data ?? '[]', true);
                    if (!is_array($internal)) {
                        continue;
                    }
                    foreach ($internal as $row) {
                        if (($row['no_sampel'] ?? null) === $sample->no_sampel) {
                            $ph = $row['ph'] ?? null;
                            $suhu = $row['suhu'] ?? null;
                            break 2;
                        }
                    }
                }
            }
        } else {
            $lapangan = $sample->dataLapanganAir ?: DataLapanganAir::where('no_sampel', $sample->no_sampel)->first();
            if ($lapangan) {
                $ph = $lapangan->ph;
                $suhu = $lapangan->suhu_air;
            }
        }

        if ($hasPh && $ph !== null && $ph !== '') {
            $result['pH'] = [
                'hasil_uji' => $this->normalizeHasilDisplay($ph),
                'satuan' => null,
                'sumber' => 'lapangan',
                'hasil_json' => null,
            ];
        }

        if ($hasSuhu && $suhu !== null && $suhu !== '') {
            $key = in_array('Suhu (NA)', array_map(function ($p) {
                $parts = explode(';', (string) $p);
                return isset($parts[1]) ? trim($parts[1]) : trim($parts[0]);
            }, $parameterList), true) ? 'Suhu (NA)' : 'Suhu';

            $result[$key] = [
                'hasil_uji' => $this->normalizeHasilDisplay($suhu),
                'satuan' => '°C',
                'sumber' => 'lapangan',
                'hasil_json' => null,
            ];
        }

        return $result;
    }

    private function compareParameter(string $noSampel, string $parameterName, array $hasilInfo, array $regulasi): array
    {
        $bakumutu = MasterBakumutu::where('id_regulasi', $regulasi['id'])
            ->where('parameter', $parameterName)
            ->where('is_active', true)
            ->first();

        $satuan = $hasilInfo['satuan'] ?? null;
        $bakuMutuValue = null;
        $method = null;

        if ($bakumutu) {
            $bakuMutuValue = $bakumutu->baku_mutu;
            $satuan = $bakumutu->satuan ?: $satuan;
            $method = $bakumutu->method;
        }

        if (!$satuan) {
            $masterParam = Parameter::where('nama_lab', $parameterName)
                ->where('id_kategori', 1)
                ->where('is_active', true)
                ->first();
            $satuan = $masterParam->satuan ?? '-';
        }

        $hasilUji = $hasilInfo['hasil_uji'];
        $status = self::STATUS_TANPA_BAKU_MUTU;
        $message = null;

        // Biota / JSON kompleks → skip banding; Endotoksin JSON sudah di-extract ke hasil_uji
        if (!empty($hasilInfo['is_complex_json'])) {
            $status = self::STATUS_TIDAK_DAPAT_DIBANDINGKAN;
            $message = 'Hasil pengujian berbentuk data kompleks (JSON) dan tidak dapat dibandingkan otomatis.';
            $hasilUji = ($hasilUji !== null && $hasilUji !== '') ? $hasilUji : '[JSON]';
        } elseif ($bakuMutuValue === null || trim((string) $bakuMutuValue) === '' || trim((string) $bakuMutuValue) === '-') {
            $status = self::STATUS_TANPA_BAKU_MUTU;
            $message = 'Baku mutu tidak tersedia untuk parameter dan regulasi ini.';
            $bakuMutuValue = '-';
        } elseif ($this->isHasilNonComparable($hasilUji)) {
            $status = self::STATUS_TIDAK_DAPAT_DIBANDINGKAN;
            $message = 'Hasil pengujian tidak dapat dibandingkan dengan baku mutu.';
        } else {
            $comparison = $this->compareValues($hasilUji, $bakuMutuValue);
            if ($comparison === null) {
                $status = self::STATUS_TIDAK_DAPAT_DIBANDINGKAN;
                $message = 'Format hasil pengujian atau baku mutu tidak dapat dibandingkan.';
            } elseif ($comparison === true) {
                $status = self::STATUS_MELEBIHI;
                $message = 'Hasil pengujian melampaui baku mutu.';
            } else {
                $status = self::STATUS_MEMENUHI;
                $message = 'Hasil pengujian memenuhi baku mutu.';
            }
        }

        return [
            'no_sampel' => $noSampel,
            'parameter' => $parameterName,
            'hasil_uji' => $hasilUji === null || $hasilUji === '' ? '-' : (string) $hasilUji,
            'baku_mutu' => $bakuMutuValue === null || $bakuMutuValue === '' ? '-' : (string) $bakuMutuValue,
            'satuan' => $satuan ?: '-',
            'method' => $method,
            'id_regulasi' => $regulasi['id'],
            'nama_regulasi' => $regulasi['nama'],
            'status' => $status,
            'message' => $message,
            'sumber_hasil' => $hasilInfo['sumber'] ?? null,
        ];
    }

    private function isHasilNonComparable($hasil): bool
    {
        if ($hasil === null) {
            return true;
        }

        $value = trim((string) $hasil);
        if ($value === '' || $value === '-' || $value === '##' || strtoupper($value) === 'N/A') {
            return true;
        }

        // Teks non-numerik tanpa operator pembanding
        if (!preg_match('/[0-9]/', $value)) {
            return true;
        }

        return false;
    }

    /**
     * @return bool|null true = melebihi, false = memenuhi, null = tidak bisa dibanding
     */
    /**
     * Direct: angka tunggal baku mutu mengikuti jenis default kategori
     * (max = batas atas, min = batas bawah). Operator/range tetap dari parser.
     *
     * @return bool|null true = tidak memenuhi, false = memenuhi, null = tidak bisa dibanding
     */
    public function compareWithDefaultJenis($hasilUji, $bakuMutu, string $defaultJenis = 'max'): ?bool
    {
        $baku = $this->parseBakuMutuExpression((string) $bakuMutu);
        if ($baku !== null && ($baku['type'] ?? '') === 'eq' && $defaultJenis === 'min') {
            $hasil = $this->parseNumericExpression((string) $hasilUji);
            if ($hasil === null) {
                return null;
            }

            return !$this->satisfiesLowerBound($hasil['value'], $hasil['op'], $baku['value'], true);
        }

        return $this->compareValues($hasilUji, $bakuMutu);
    }

    public function detectJenisPersyaratan($bakuMutu, string $defaultJenis = 'max'): string
    {
        $baku = $this->parseBakuMutuExpression((string) $bakuMutu);
        if ($baku === null) {
            return $defaultJenis;
        }

        $type = $baku['type'] ?? '';
        if ($type === 'range') {
            return 'range';
        }
        if ($type === 'gt' || $type === 'gte') {
            return 'min';
        }
        if ($type === 'lt' || $type === 'lte') {
            return 'max';
        }

        return $defaultJenis === 'min' ? 'min' : 'max';
    }

    public function compareValues($hasilUji, $bakuMutu): ?bool
    {
        $hasil = $this->parseNumericExpression((string) $hasilUji);
        $baku = $this->parseBakuMutuExpression((string) $bakuMutu);

        if ($hasil === null || $baku === null) {
            return null;
        }

        $hasilValue = $hasil['value'];
        $hasilOp = $hasil['op']; // '=', '<', '<=', '>', '>='

        switch ($baku['type']) {
            case 'range':
                $min = $baku['min'];
                $max = $baku['max'];
                // Hasil dengan operator: gunakan nilai numerik sebagai titik banding
                if ($hasilValue < $min || $hasilValue > $max) {
                    // Kasus khusus: hasil "< X" dan X masih di dalam / di bawah max bisa memenuhi
                    if ($hasilOp === '<' || $hasilOp === '<=') {
                        // nilai aktual pasti < hasilValue; jika hasilValue <= max dan bisa >= min?
                        // Ambil pendekatan konservatif: jika upper-bound hasil masih bisa di luar range bawah
                        if ($hasilValue < $min) {
                            return true; // pasti di bawah min
                        }
                        return false;
                    }
                    if ($hasilOp === '>' || $hasilOp === '>=') {
                        if ($hasilValue > $max) {
                            return true;
                        }
                        return false;
                    }
                    return true;
                }
                return false;

            case 'lt': // baku < X  → hasil harus < X
                return !$this->satisfiesUpperBound($hasilValue, $hasilOp, $baku['value'], false);

            case 'lte': // baku <= X
                return !$this->satisfiesUpperBound($hasilValue, $hasilOp, $baku['value'], true);

            case 'gt': // baku > X → hasil harus > X
                return !$this->satisfiesLowerBound($hasilValue, $hasilOp, $baku['value'], false);

            case 'gte': // baku >= X
                return !$this->satisfiesLowerBound($hasilValue, $hasilOp, $baku['value'], true);

            case 'eq':
                // Angka tunggal pada baku mutu air = batas maksimum
                return !$this->satisfiesUpperBound($hasilValue, $hasilOp, $baku['value'], true);

            default:
                return null;
        }
    }

    private function satisfiesUpperBound(float $hasilValue, string $hasilOp, float $limit, bool $inclusive): bool
    {
        if ($hasilOp === '<' || $hasilOp === '<=') {
            // hasil aktual < hasilValue; jika hasilValue <= limit maka aman
            if ($inclusive) {
                return $hasilValue <= $limit;
            }
            return $hasilValue <= $limit;
        }

        if ($hasilOp === '>' || $hasilOp === '>=') {
            // hanya tahu hasil > hasilValue; tidak bisa pastikan ≤ limit kecuali hasilValue sudah > limit
            if ($hasilValue > $limit || (!$inclusive && $hasilValue >= $limit)) {
                return false;
            }
            // ambigu — anggap tidak bisa dipastikan memenuhi; treat sebagai memenuhi hanya jika jelas
            return $hasilValue <= $limit;
        }

        if ($inclusive) {
            return $hasilValue <= $limit;
        }

        return $hasilValue < $limit;
    }

    private function satisfiesLowerBound(float $hasilValue, string $hasilOp, float $limit, bool $inclusive): bool
    {
        if ($hasilOp === '>' || $hasilOp === '>=') {
            if ($inclusive) {
                return $hasilValue >= $limit;
            }
            return $hasilValue >= $limit;
        }

        if ($hasilOp === '<' || $hasilOp === '<=') {
            if ($hasilValue < $limit || (!$inclusive && $hasilValue <= $limit)) {
                return false;
            }
            return $hasilValue >= $limit;
        }

        if ($inclusive) {
            return $hasilValue >= $limit;
        }

        return $hasilValue > $limit;
    }

    /**
     * @return array{op:string,value:float}|null
     */
    private function parseNumericExpression(string $raw): ?array
    {
        $value = trim(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'));
        $value = str_replace(['≤', '≥'], ['<=', '>='], $value);

        // ">0.25 EU/ml" / "< 0,25 mg/L" — ambil operator + angka, abaikan satuan
        if (preg_match('/^(<=|>=|<|>|=)?\s*(-?\d+(?:[.,]\d+)?)/u', $value, $m)) {
            return [
                'op' => ($m[1] ?? '') !== '' ? $m[1] : '=',
                'value' => (float) str_replace(',', '.', $m[2]),
            ];
        }

        // fallback: angka pertama dalam teks
        if (preg_match('/(-?\d+(?:[.,]\d+)?)/', $raw, $m)) {
            return [
                'op' => '=',
                'value' => (float) str_replace(',', '.', $m[1]),
            ];
        }

        return null;
    }

    /**
     * @return array{type:string,value?:float,min?:float,max?:float}|null
     */
    private function parseBakuMutuExpression(string $raw): ?array
    {
        $value = trim(html_entity_decode($raw, ENT_QUOTES, 'UTF-8'));
        if ($value === '' || $value === '-') {
            return null;
        }

        $normalized = str_replace(['≤', '≥'], ['<=', '>='], $value);
        $normalized = preg_replace('/\s+/u', ' ', $normalized);
        $normalized = trim($normalized);

        // Range numerik: 6-9 / 6.5 - 9.0 / 0,15 – 0,25 / -0.520 s.d -0.560 / 1 s/d 3
        $rangePattern = '/^(-?\d+(?:[.,]\d+)?)\s*(?:[-–—]|s\.?\s*\/?\s*d\.?|s\/d)\s*(-?\d+(?:[.,]\d+)?)$/iu';
        if (preg_match($rangePattern, $normalized, $m)) {
            return $this->makeRange((float) str_replace(',', '.', $m[1]), (float) str_replace(',', '.', $m[2]));
        }

        $compact = str_replace(' ', '', $normalized);

        // maks. 20 / maks.<3 / max 10 → batas atas
        if (preg_match('/^(?:maks\.?|max\.?)(?::|(?=<)|(?=<=)|(?=\d))(<=|<)?(-?\d+(?:[.,]\d+)?)$/iu', $compact, $m)) {
            $op = $m[1] ?? '';
            return [
                'type' => $op === '<' ? 'lt' : 'lte',
                'value' => (float) str_replace(',', '.', $m[2]),
            ];
        }

        // min. 90 / minimum 7 → batas bawah
        if (preg_match('/^(?:min(?:imum)?\.?)(?::)?(-?\d+(?:[.,]\d+)?)$/iu', $compact, $m)) {
            return [
                'type' => 'gte',
                'value' => (float) str_replace(',', '.', $m[1]),
            ];
        }

        if (preg_match('/^(<=|<)(-?\d+(?:[.,]\d+)?)$/u', $compact, $m)) {
            return [
                'type' => $m[1] === '<=' ? 'lte' : 'lt',
                'value' => (float) str_replace(',', '.', $m[2]),
            ];
        }

        if (preg_match('/^(>=|>)(-?\d+(?:[.,]\d+)?)$/u', $compact, $m)) {
            return [
                'type' => $m[1] === '>=' ? 'gte' : 'gt',
                'value' => (float) str_replace(',', '.', $m[2]),
            ];
        }

        if (preg_match('/^(-?\d+(?:[.,]\d+)?)$/u', $compact, $m)) {
            return [
                'type' => 'eq',
                'value' => (float) str_replace(',', '.', $m[1]),
            ];
        }

        return null;
    }

    private function makeRange(float $min, float $max): array
    {
        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }

        return ['type' => 'range', 'min' => $min, 'max' => $max];
    }
}
