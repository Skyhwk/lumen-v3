<?php

namespace App\Services;

use App\Models\HasilDirectUdara;
use App\Models\OrderDetail;
use App\Models\Parameter;
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;

class HasilDirectUdaraWriter
{
    // Harus sama dengan CASE pada kolom generated. Dipakai untuk locking read sebelum insert.
    private const GROUPS = [
        'LINGKUNGAN_HIDUP' => 'LINGKUNGAN',
        'LINGKUNGAN_KERJA' => 'LINGKUNGAN',
        'DIRECT_LAIN' => 'DIRECT_LAIN',
        'PARTIKULAT_METER' => 'PARTIKULAT',
        'KEBISINGAN' => 'KEBISINGAN',
        'KEBISINGAN_PERSONAL' => 'KEBISINGAN',
        'KEBISINGAN_SOUND_METER' => 'KEBISINGAN',
        'PENCAHAYAAN' => 'PENCAHAYAAN',
        'GETARAN' => 'GETARAN',
        'GETARAN_PERSONAL' => 'GETARAN',
        'IKLIM_PANAS' => 'IKLIM',
        'IKLIM_DINGIN' => 'IKLIM',
        'SINAR_UV' => 'SINAR_UV',
        'MEDAN_LM' => 'MEDAN_LM',
    ];
    private const PER_ORDER = ['GETARAN', 'PENCAHAYAAN', 'SINAR_UV'];
    private const LINKS = [
        'legacy_header_type', 'legacy_header_id',
        'legacy_ws_value_udara_id', 'legacy_ws_value_lingkungan_id',
    ];

    public function enabled(string $menu): bool
    {
        if (!isset(self::GROUPS[$menu])) {
            throw new InvalidArgumentException('Kode menu Direct Udara tidak dikenal.');
        }
        $mode = config('direct_udara.menus.' . $menu, 'legacy');
        if (!in_array($mode, ['legacy', 'dual'], true)) {
            throw new RuntimeException("Mode Direct Udara untuk {$menu} tidak valid.");
        }

        return $mode === 'dual';
    }

    // Panggil juga sebelum mengunci anggota FDL dan menghitung jumlah approval.
    public function lockOrder(string $menu, OrderDetail $order): void
    {
        if (!$this->enabled($menu)) {
            return;
        }

        $db = (new HasilDirectUdara())->getConnection();
        if (!$db->transactionLevel() || $db !== $order->getConnection()) {
            throw new RuntimeException('Direct Udara memerlukan transaksi pada koneksi order yang sama.');
        }

        $sample = $db->table($order->getTable())->where('id', $order->getKey())
            ->where('is_active', 1)->lockForUpdate()->value('no_sampel');
        if ((int) $order->getKey() <= 0 || !$sample || $sample !== $order->no_sampel) {
            throw new RuntimeException('Order Direct Udara tidak aktif atau nomor sampel berubah.');
        }
    }

    private function target(string $menu, OrderDetail $order, Parameter $parameter): ?HasilDirectUdara
    {
        $this->lockOrder($menu, $order);
        $id = (int) $parameter->getKey();
        if ($id <= 0 || trim((string) $parameter->nama_lab) === '' ||
            $parameter->getConnection() !== $order->getConnection()) {
            throw new InvalidArgumentException('Parameter Direct Udara tidak valid.');
        }

        $group = self::GROUPS[$menu];
        $query = HasilDirectUdara::where('id_order_detail', $order->getKey())
            ->where('kelompok_hasil', $group)->where('is_active', 1);

        // Panas hanya boleh satu per order. Dingin boleh per parameter selama tidak ada Panas.
        if ($group !== 'IKLIM') {
            $query->where('parameter_kunci', in_array($group, self::PER_ORDER, true) ? 0 : $id);
        }

        $target = null;
        foreach ($query->orderBy('id')->lockForUpdate()->get() as $row) {
            if ($menu === 'IKLIM_DINGIN' && $row->kode_menu === $menu && (int) $row->id_parameter !== $id) {
                continue;
            }
            if ($target || $row->kode_menu !== $menu || (int) $row->id_parameter !== $id) {
                throw new RuntimeException('Konflik sumber atau parameter hasil Direct Udara.');
            }
            $target = $row;
        }

        return $target;
    }

    // Pemanggil menentukan kelayakan approval, hasil formula, dan batas transaksi.
    public function write(
        string $menu,
        OrderDetail $order,
        Parameter $parameter,
        array $input,
        array $hasil,
        string $actor,
        array $options = []
    ): ?HasilDirectUdara {
        if (!$this->enabled($menu)) {
            return null;
        }
        $ids = $input['id_fdl'] ?? null;
        if (!is_array($ids) || !$ids || !$hasil || trim($actor) === '') {
            throw new InvalidArgumentException('ID FDL, hasil dan petugas approval wajib tersedia.');
        }
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) || (int) $id < 1) {
                throw new InvalidArgumentException('ID sumber FDL tidak valid.');
            }
        }
        $allowed = array_merge(self::LINKS, ['id_stp', 'lhps', 'approved_at']);
        if (array_diff(array_keys($options), $allowed) ||
            (array_key_exists('lhps', $options) && !in_array($options['lhps'], [true, false, 0, 1], true)) ||
            isset($options['legacy_header_type']) !== isset($options['legacy_header_id'])) {
            throw new InvalidArgumentException('Opsi atau pasangan header Direct Udara tidak valid.');
        }

        $row = $this->target($menu, $order, $parameter);
        $time = $options['approved_at'] ?? Carbon::now();
        if ($row) {
            foreach (self::LINKS as $link) {
                if (isset($options[$link]) && $row->$link !== null && (string) $row->$link !== (string) $options[$link]) {
                    throw new RuntimeException('Referensi lama berbeda dari hasil Direct yang tersimpan.');
                }
            }
            if ($row->is_approved) {
                if ($this->sameData($row->input_fdl, $input) && $this->sameData($row->hasil_analisa, $hasil)) {
                    return $row;
                }
                throw new RuntimeException('Hasil Direct masih disetujui. Periksa proses perbaikan FDL.');
            }
            $row->updated_by = $actor;
            $row->updated_at = $time;
        } else {
            $row = new HasilDirectUdara();
            $row->id_order_detail = $order->getKey();
            $row->id_parameter = $parameter->getKey();
            $row->kode_menu = $menu;
            $row->created_by = $actor;
            $row->created_at = $time;
            $row->lhps = $options['lhps'] ?? ($menu === 'PENCAHAYAAN');
        }

        foreach (array_merge(self::LINKS, ['id_stp']) as $field) {
            if (isset($options[$field])) {
                $row->$field = $options[$field];
            }
        }
        $row->no_sampel = $order->no_sampel;
        $row->nama_parameter = $parameter->nama_lab;
        $row->input_fdl = $input;
        $row->hasil_analisa = $hasil;
        $row->is_approved = true;
        $row->approved_atasan_by = $actor;
        $row->approved_atasan_at = $time;

        return $this->persist($row);
    }

    // MySQL dapat mengurutkan ulang key objek JSON. Nilai nol dan string MDL harus tetap dibedakan.
    private function sameData($a, $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $key => $value) {
                if (!array_key_exists($key, $b) || !$this->sameData($value, $b[$key])) {
                    return false;
                }
            }
            return true;
        }

        if ((is_int($a) && is_float($b)) || (is_float($a) && is_int($b))) {
            return $a == $b;
        }

        return $a === $b;
    }

    // Reject untuk perbaikan mempertahankan kunci aktif dan status TC milik proses lama.
    public function reject(
        string $menu,
        OrderDetail $order,
        Parameter $parameter,
        int $fdlId,
        string $actor,
        ?string $reason = null
    ): ?HasilDirectUdara {
        if (!$this->enabled($menu)) {
            return null;
        }
        $row = $this->target($menu, $order, $parameter);
        if (!$row) {
            return null;
        }
        if (trim($actor) === '' || !in_array($fdlId, array_map('intval', $row->input_fdl['id_fdl'] ?? []), true)) {
            throw new RuntimeException('Petugas atau sumber reject Direct Udara tidak sesuai.');
        }
        if (!$row->is_approved) {
            return $row;
        }

        $row->is_approved = false;
        $row->notes_reject = $reason;
        $row->updated_by = $row->rejected_by = $actor;
        $row->updated_at = $row->rejected_at = Carbon::now();

        return $this->persist($row);
    }

    private function persist(HasilDirectUdara $row): HasilDirectUdara
    {
        if (!$row->save()) {
            throw new RuntimeException('Gagal menyimpan hasil Direct Udara.');
        }

        return $row->refresh();
    }
}
