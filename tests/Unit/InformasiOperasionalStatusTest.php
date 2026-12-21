<?php

namespace Tests\Unit;

use App\Http\Controllers\api\InformasiOperasionalController;
use App\Services\IoPeralatanTimService;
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
        bool $expected,
        string $sampler = '',
        array $byPetugas = []
    ): void {
        $controller = new InformasiOperasionalController(new Request());
        $method = new ReflectionMethod($controller, 'peralatanAktualIndex');
        $method->setAccessible(true);
        $row = (object) ['batch_id' => $batch, 'sampler' => $sampler];
        $result = $method->invoke($controller, $row, compact('byBatch', 'byPetugas'), $mob);

        $this->assertSame($expected, $result['is_diset']);
        $this->assertSame($expected ? 'sudah_diset' : 'belum_diset', $result['status_pengaturan']);
        $this->assertSame($expected, !empty(array_filter($result['kode_aset_aktual'])));
    }

    public function statusCases(): array
    {
        $asset = [['nama_alat' => 'pH meter', 'kode_aset_list' => ['UNIT-1']]];
        $team = (object) ['batch_ids' => ['11,12'], 'peralatan' => $asset];
        $byBatch = [11 => $team, 12 => $team];
        $sampler = 'Petugas A, Petugas B';
        $key = IoPeralatanTimService::normalizePetugasKey($sampler);
        $byPetugas = [$key => $team];
        $mob = ['id' => 1, 'batch_id' => '13', 'keterangan_operasional' => 'Catatan', 'peralatan_sampling' => $asset];
        $legacy = $mob + ['peralatan_aktual' => [['nama_alat' => 'pH meter', 'kode_aset' => 'UNIT-2']]];
        $empty = (object) ['batch_ids' => [13], 'peralatan' => [], 'driver' => 'Driver'];
        $quantityOnly = (object) ['batch_ids' => [13], 'peralatan' => [
            ['nama_alat' => 'pH meter', 'jumlah_alat' => 1, 'kode_aset_list' => [' ']],
        ]];

        return [
            'no mobilization or assignment' => ['13', [], [], false],
            'request and notes only' => ['13', [], $mob, false],
            'different batch for same team' => ['13', $byBatch, $mob, true, $sampler, $byPetugas],
            'same team in reverse order without mobilization' => ['14,15', $byBatch, [], true, 'petugas b, PETUGAS A', $byPetugas],
            'different team on same date' => ['13', $byBatch, $mob, false, 'Petugas A, Petugas C', $byPetugas],
            'team without assignment on selected date' => ['13', [], $mob, false, $sampler],
            'assigned without mobilization' => ['12,11', $byBatch, [], true],
            'one matching sampler batch is sufficient' => ['13,11', $byBatch, $mob, true],
            'driver only overrides old equipment' => ['13', [13 => $empty], $legacy, false, $sampler, [$key => $empty]],
            'quantity without asset' => ['13', [13 => $quantityOnly], $mob, false],
            'legacy actual in same batch' => ['13', [], $legacy, true],
            'legacy actual in different batch' => ['14', [], $legacy, false],
        ];
    }
}
