<?php

namespace App\Support;

use App\Models\OrderDetail;

class FdlOrderDetailNoSampelSync
{
    /**
     * Setelah FDL rename no_sampel: pindahkan tanggal_terima dari order_detail lama ke yang baru.
     * Jika tidak ada baris terpisah untuk no_sampel_baru, no_sampel pada order_detail lama diubah.
     */
    public static function afterRename(string $noSampelLama, string $noSampelBaru): void
    {
        $noSampelLama = trim($noSampelLama);
        $noSampelBaru = trim($noSampelBaru);

        if ($noSampelLama === '' || $noSampelBaru === '' || $noSampelLama === $noSampelBaru) {
            return;
        }

        $orderDetailLama = OrderDetail::where('no_sampel', $noSampelLama)
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (!$orderDetailLama) {
            return;
        }

        $tanggalTerima = $orderDetailLama->tanggal_terima;

        $orderDetailBaru = OrderDetail::where('no_sampel', $noSampelBaru)
            ->where('id', '!=', $orderDetailLama->id)
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if ($orderDetailBaru) {
            OrderDetail::where('id', $orderDetailBaru->id)->update([
                'tanggal_terima' => $tanggalTerima,
            ]);
            OrderDetail::where('id', $orderDetailLama->id)->update([
                'tanggal_terima' => null,
            ]);

            return;
        }

        OrderDetail::where('id', $orderDetailLama->id)->update([
            'no_sampel' => $noSampelBaru,
        ]);
    }
}