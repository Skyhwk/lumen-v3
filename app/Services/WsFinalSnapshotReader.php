<?php

namespace App\Services;

use App\Models\OrderDetail;
use App\Models\WsFinalApprovalDetail;
use InvalidArgumentException;

/** Read-only. Buat satu indeks per LHP untuk seluruh sampel dan parameter. */
final class WsFinalSnapshotReader
{
    private $lhp;
    private $rows = [];

    public function forLhp(string $noLhp): self
    {
        if (trim($noLhp) === '') {
            throw new InvalidArgumentException('Nomor LHP wajib diisi.');
        }

        $index = new self();
        $index->lhp = $noLhp;
        $rows = WsFinalApprovalDetail::query()
            ->from('ws_final_approval_detail as d')
            ->join('ws_final_approval_header as h', 'h.id', '=', 'd.ws_final_approval_header_id')
            ->where('h.no_lhp', $noLhp)
            ->where('h.is_approved', 1)
            ->where('d.is_active', 1)
            ->get(['d.*', 'h.no_order', 'h.no_lhp']);

        foreach ($rows as $row) {
            $index->rows[$row->no_sampel][trim($row->parameter_lab)][] = $row;
        }

        return $index;
    }

    /**
     * @param string[] $menus Kode FDL yang diizinkan untuk parameter ini.
     * @return array Status snapshot, legacy, missing, invalid atau ambiguous.
     */
    public function read(OrderDetail $order, int $idParameter, string $namaLab, array $menus): array
    {
        $namaLab = trim($namaLab);
        if (!$this->lhp || $this->lhp !== $order->cfr || !$order->id || !$order->no_order
            || !$order->no_sampel || $idParameter < 1 || $namaLab === '' || !$menus) {
            throw new InvalidArgumentException('Periksa LHP, order, sampel, parameter dan kode menu.');
        }

        $rows = $this->rows[$order->no_sampel][mb_substr($namaLab, 0, 70)] ?? [];
        $matches = [];
        foreach ($rows as $row) {
            if ($row->no_order !== $order->no_order || $row->no_lhp !== $order->cfr) {
                continue;
            }
            $meta = [
                'id_detail' => $row->id,
                'id_header' => $row->ws_final_approval_header_id,
                'approved_by' => $row->approved_by,
                'approved_at' => $row->approved_at,
                'parameter_regulasi' => $row->parameter_regulasi,
            ];
            if ($row->snapshot === null) {
                // Hasil detail dibatasi 50 karakter. Jangan gunakan sebagai hasil terstruktur.
                if (trim((string) $row->hasil) === '' || mb_strlen($namaLab) > 70) {
                    return ['status' => 'invalid'] + $meta;
                }
                $matches[] = ['status' => 'legacy', 'hasil_detail' => $row->hasil] + $meta;
                continue;
            }

            $s = json_decode($row->snapshot, true);
            if (!is_array($s) || ($s['no_sampel'] ?? null) !== $order->no_sampel
                || ($s['no_lhp'] ?? $order->cfr) !== $order->cfr
                || !in_array($s['id_order_detail'] ?? null, [(int) $order->id, (string) $order->id], true)
                || !in_array($s['id_parameter'] ?? null, [$idParameter, (string) $idParameter], true)
                || !is_string($s['parameter'] ?? $namaLab)
                || trim($s['parameter'] ?? $namaLab) !== $namaLab
                || !in_array($s['kode_menu'] ?? null, $menus, true)
                || !is_array($s['hasil_analisa'] ?? null)
                || !is_array($s['hasil_analisa_koreksi'] ?? [])
                || !is_array($s['evaluasi_tc'] ?? [])) {
                return ['status' => 'invalid'] + $meta;
            }
            $direct = isset($s['tipe_sumber'])
                ? in_array($s['tipe_sumber'], ['direct', 'legacy'], true)
                : ($s['source'] ?? null) === 'hasil_direct_udara';
            $values = $this->values($s);
            if (!$direct || ($values['hasil'] === null && !array_filter($values['hasil_efektif'], [$this, 'filled']))) {
                return ['status' => 'invalid'] + $meta;
            }
            $matches[] = ['status' => 'snapshot', 'snapshot' => $s] + $meta + $values;
        }

        if (count($matches) > 1) {
            return ['status' => 'ambiguous'];
        }
        return $matches[0] ?? ['status' => 'missing'];
    }

    private function values(array $s): array
    {
        $raw = $s['hasil_analisa'];
        $corrected = $s['hasil_analisa_koreksi'] ?? [];
        $tc = $s['evaluasi_tc'] ?? [];
        $effective = $raw;
        foreach ($corrected as $key => $value) {
            if (preg_match('/^hasil\d*$/', $key) && $this->filled($value)) {
                $effective[$key] = $value;
            }
        }
        foreach ($corrected as $key => $value) {
            if (preg_match('/^f_koreksi_(\d+)$/', $key, $m) && $this->filled($value)) {
                $effective['hasil' . $m[1]] = $value;
            }
        }

        // Ikuti prioritas kedua writer. Ringkasan tidak menggantikan hasil per komponen.
        $hasil = null;
        foreach ([$s['hasil'] ?? null, $corrected['f_koreksi_1'] ?? null, $corrected['hasil1'] ?? null,
            $corrected['hasil2'] ?? null, $corrected['hasil3'] ?? null, $raw['hasil1'] ?? null,
            $raw['leq'] ?? null, $raw['hasil_asli'] ?? null, $raw['hasil2'] ?? null,
            $raw['hasil3'] ?? null, $raw['hasil'] ?? null] as $value) {
            if ($this->filled($value)) {
                $hasil = $value;
                break;
            }
        }

        return [
            'kode_menu' => $s['kode_menu'],
            'id_hasil' => $s['id_hasil_direct_udara'] ?? $s['id_hasil'] ?? null,
            'hasil' => $hasil,
            'hasil_efektif' => $effective,
            'hasil_analisa' => $raw,
            'hasil_analisa_koreksi' => $corrected,
            'evaluasi_tc' => $tc,
            'nab' => $tc['nab'] ?? $s['nab'] ?? $raw['nab'] ?? null,
            'tindakan' => $tc['tindakan'] ?? $s['tindakan'] ?? null,
            'satuan' => $corrected['satuan'] ?? $s['satuan'] ?? $raw['satuan'] ?? null,
            'input_fdl' => $s['input_fdl'] ?? null,
        ];
    }

    private function filled($value): bool
    {
        return $value !== null && $value !== [] && !is_bool($value)
            && (!is_string($value) || trim($value) !== '');
    }
}
