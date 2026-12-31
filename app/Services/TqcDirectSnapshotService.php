<?php

namespace App\Services;

use App\Models\OrderDetail;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use DomainException;

/** Satu pembacaan per LHP. Setiap baris mewakili satu parameter pada satu order detail. */
final class TqcDirectSnapshotService
{
    private const SOURCES = [
        TqcApproval::MENU_KEBISINGAN => [['KEBISINGAN', 'KEBISINGAN_SOUND_METER'], 'kebisingan'],
        TqcApproval::MENU_KEBISINGAN_PERSONAL => [['KEBISINGAN_PERSONAL'], 'kebisingan'],
        TqcApproval::MENU_PENCAHAYAAN => [['PENCAHAYAAN'], 'pencahayaan'],
        TqcApproval::MENU_IKLIM_KERJA => [['IKLIM_PANAS', 'IKLIM_DINGIN'], 'iklim'],
        TqcApproval::MENU_GETARAN => [['GETARAN', 'GETARAN_PERSONAL'], 'getaran'],
        TqcApproval::MENU_GETARAN_PERSONAL => [['GETARAN_PERSONAL', 'GETARAN'], 'getaran'],
        TqcApproval::MENU_SINAR_UV => [['SINAR_UV'], 'sinaruv'],
        TqcApproval::MENU_MEDAN_MAGNET => [['MEDAN_LM'], 'medanLm'],
        TqcApproval::MENU_GELOMBANG_MIKRO => [['MEDAN_LM'], 'medanLm'],
    ];

    private WsFinalSnapshotReader $reader;
    private string $menu;

    public function __construct(string $noLhp, string $menu)
    {
        if (!isset(self::SOURCES[$menu])) {
            throw new \InvalidArgumentException('Menu TQC Direct Udara tidak dikenali.');
        }
        $this->menu = $menu;
        $this->reader = (new WsFinalSnapshotReader())->forLhp($noLhp);
    }

    /** @return object[] Hasil efektif, diindeks dengan ID parameter. */
    public function rows(OrderDetail $order): array
    {
        [$codes, $relation] = self::SOURCES[$this->menu];
        $parameters = is_array($order->parameter) ? $order->parameter
            : json_decode(html_entity_decode((string) $order->parameter, ENT_QUOTES, 'UTF-8'), true);
        $rows = [];
        foreach ((array) $parameters as $entry) {
            if (!is_string($entry) || !preg_match('/^(\d+);(.+)$/u', trim($entry), $parts) || (int) $parts[1] < 1 || trim($parts[2]) === '') {
                throw new DomainException("Parameter WS Final tidak valid untuk {$order->no_sampel}.");
            }
            $id = (int) $parts[1];
            $name = trim($parts[2]);
            if (!$this->includes($id, $name, count((array) $parameters))) {
                continue;
            }
            if (isset($rows[$id])) {
                if ($rows[$id]->parameter !== $name) {
                    throw new DomainException("Parameter WS Final ganda untuk {$order->no_sampel}.");
                }
                continue;
            }

            $result = $this->reader->read($order, $id, $name, $codes);
            if ($result['status'] === 'legacy') {
                $data = $this->legacy($order, $relation, $id, $name);
            } elseif ($result['status'] === 'snapshot') {
                $data = $result['hasil_efektif'];
                // Koreksi tunggal writer Iklim/Pencahayaan hanya tersimpan di hasil.
                // Ringkasan writer multi-komponen dapat berasal dari hasil2 atau hasil3.
                if (isset($result['snapshot']['tipe_sumber']) && $result['hasil'] !== null
                    && in_array($relation, ['iklim', 'pencahayaan'], true)) {
                    $data['hasil1'] = $result['hasil'];
                } elseif ($relation === 'kebisingan') {
                    $data['hasil1'] = $data['hasil1'] ?? $data['leq'] ?? $result['hasil'];
                }
                $data['nab'] = $result['nab'];
                $data['satuan'] = $result['satuan'];
                $data['tindakan'] = $result['tindakan'];
                $data['input_fdl'] = $result['input_fdl'];
                $data['kode_menu'] = $result['kode_menu'];
            } else {
                throw new DomainException("WS Final {$order->no_sampel} / {$name} ({$result['status']}).");
            }
            $fields = $relation === 'sinaruv' ? ['hasil1', 'hasil2', 'hasil3'] : ['hasil1'];
            if ($relation === 'medanLm') {
                $fields = ['hasil1', 'hasil24', 'hasil25', 'hasil26'];
            }
            $values = array_intersect_key($data, array_flip($fields));
            if (!array_filter($values, static function ($value) {
                return is_array($value) ? $value !== [] : is_numeric($value) || (is_string($value) && trim($value) !== '');
            })) {
                throw new DomainException("Hasil WS Final {$order->no_sampel} / {$name} kosong.");
            }
            $rows[$id] = (object) ([
                'id_parameter' => $id,
                'parameter' => $name,
                'approval' => $result,
            ] + $data);
        }

        if (!$rows) {
            throw new DomainException("Parameter WS Final tidak ditemukan untuk {$order->no_sampel}.");
        }
        return $rows;
    }

    private function includes(int $id, string $name, int $count): bool
    {
        // Menu khusus ULK dapat berada dalam satu sampel dengan parameter lain.
        switch ($this->menu) {
            case TqcApproval::MENU_SINAR_UV:
                return $id === 324 || stripos($name, 'Sinar UV') !== false;
            case TqcApproval::MENU_GELOMBANG_MIKRO:
                return (bool) preg_match('/Power Density|Gelombang Elektro|Gelombang Mikro/i', $name);
            case TqcApproval::MENU_MEDAN_MAGNET:
                return in_array($id, [277, 563, 2411], true)
                    || preg_match('/Medan (Magnet|Magnit|Listrik)/i', $name);
            case TqcApproval::MENU_KEBISINGAN_PERSONAL:
                return stripos($name, 'Kebisingan (P8J)') !== false;
            case TqcApproval::MENU_KEBISINGAN:
                return $count === 1 || stripos($name, 'Kebisingan') !== false;
            default:
                return true;
        }
    }

    private function legacy(OrderDetail $order, string $relation, int $id, string $name): array
    {
        $candidates = WsValueUdara::where('no_sampel', $order->no_sampel)
            ->where('is_active', 1)->whereNotNull((new WsValueUdara())->$relation()->getForeignKeyName())
            ->with($relation)->get();
        $matches = [];
        foreach ($candidates as $ws) {
            $header = $ws->getRelation($relation);
            if (!$header || $header->no_sampel !== $order->no_sampel
                || (int) ($header->is_active ?? 1) !== 1
                || (int) ($header->id_order_detail ?? $order->id) !== (int) $order->id
                || ($header->no_order ?? $order->no_order) !== $order->no_order
                || ($header->id_parameter && (int) $header->id_parameter !== $id)
                || ($header->parameter && trim($header->parameter) !== $name)
                || (!$header->id_parameter && !$header->parameter)) {
                continue;
            }
            if (!$header->id_order_detail && !$header->no_order
                && OrderDetail::where('no_sampel', $order->no_sampel)->where('id', '<>', $order->id)->exists()) {
                continue;
            }
            $matches[] = $ws->getAttributes() + $header->getAttributes();
        }
        if (count($matches) !== 1) {
            throw new DomainException("Pasangan historis WS Final {$order->no_sampel} / {$name} tidak unik atau tidak ditemukan.");
        }
        return $matches[0];
    }
}
