<?php

namespace Tests\Unit;

use App\Http\Controllers\api\InformasiOperasionalController;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class InformasiOperasionalStatusTest extends TestCase
{
    /** @dataProvider statusCases */
    public function testStatusFollowsActualEquipmentForTheSchedule(
        string $batch,
        array $byBatch,
        array $mob,
        bool $expected
    ): void {
        $controller = new InformasiOperasionalController(new Request());
        $method = new ReflectionMethod($controller, 'peralatanAktualIndex');
        $method->setAccessible(true);
        $result = $method->invoke($controller, $batch, $byBatch, $mob);

        $this->assertSame($expected, $result['is_diset']);
        $this->assertSame($expected ? 'sudah_diset' : 'belum_diset', $result['status_pengaturan']);
        $this->assertSame($expected, !empty(array_filter($result['kode_aset_aktual'])));
    }

    public function statusCases(): array
    {
        $asset = [['nama_alat' => 'pH meter', 'kode_aset_list' => ['UNIT-1']]];
        $team = (object) ['batch_ids' => ['11,12'], 'peralatan' => $asset];
        $byBatch = [11 => $team, 12 => $team];
        $mob = ['id' => 1, 'batch_id' => '13', 'keterangan_operasional' => 'Catatan', 'peralatan_sampling' => $asset];
        $legacy = $mob + ['peralatan_aktual' => [['nama_alat' => 'pH meter', 'kode_aset' => 'UNIT-2']]];
        $empty = (object) ['batch_ids' => [13], 'peralatan' => [], 'driver' => 'Driver'];
        $quantityOnly = (object) ['batch_ids' => [13], 'peralatan' => [
            ['nama_alat' => 'pH meter', 'jumlah_alat' => 1, 'kode_aset_list' => [' ']],
        ]];

        return [
            'no mobilization or assignment' => ['13', [], [], false],
            'request and notes only' => ['13', [], $mob, false],
            'new batch for same team' => ['13', $byBatch, $mob, false],
            'assigned without mobilization' => ['12,11', $byBatch, [], true],
            'partial match' => ['11,13', $byBatch, $mob, false],
            'driver only overrides old equipment' => ['13', [13 => $empty], $legacy, false],
            'quantity without asset' => ['13', [13 => $quantityOnly], $mob, false],
            'legacy actual in same batch' => ['13', [], $legacy, true],
            'legacy actual in different batch' => ['14', [], $legacy, false],
        ];
    }
}
