<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterKaryawan;
use App\Models\MasterShiftKaryawan;
use App\Models\ShiftKaryawan;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class AbsenTimController extends Controller
{
    public function SelectUserbyDivisi(Request $request)
    {
        $denied = $this->denyUnlessSupervisor();
        if ($denied) {
            return $denied;
        }

        $karyawan = MasterKaryawan::query()
            ->where('is_active', true)
            ->where('id', '!=', (int) $this->user_id)
            ->whereJsonContains('atasan_langsung', (string) $this->user_id)
            ->select('id', 'nik_karyawan', 'nama_lengkap')
            ->orderBy('nama_lengkap')
            ->get();

        return DataTables::of($karyawan)->make(true);
    }

    public function generateAbsen(Request $request)
    {
        $denied = $this->denyUnlessSupervisor();
        if ($denied) {
            return $denied;
        }

        $periode = $this->periodeFromRequest($request);
        if ($periode === null) {
            return response()->json([
                'message' => 'Format bulan tidak valid. Gunakan format YYYY-MM.',
            ], 422);
        }

        $karyawan = MasterKaryawan::query()
            ->where('id', (int) $request->id)
            ->where('is_active', true)
            ->first();

        if (!$karyawan || !$this->isDirectSubordinate($karyawan)) {
            return response()->json([
                'message' => 'Anda tidak memiliki akses ke karyawan ini',
            ], 403);
        }

        $rows = (new MonthlyAbsensiDataBuilder())->buildForKaryawan(
            (int) $karyawan->id,
            $periode,
            false
        );

        $ringkasan = $this->summarize($rows, $karyawan, $periode);

        return response()->json([
            'nama' => $karyawan->nama_lengkap,
            'nik_karyawan' => $karyawan->nik_karyawan,
            'periode' => $periode,
            'ringkasan' => $ringkasan['counts'],
            'data' => $ringkasan['rows'],
        ]);
    }

    private function denyUnlessSupervisor()
    {
        $grade = strtoupper(trim((string) $this->grade));

        if ($grade === 'SPV') {
            $grade = 'SUPERVISOR';
        }

        if ($grade !== 'SUPERVISOR') {
            return response()->json([
                'message' => 'Anda tidak memiliki akses ke halaman ini',
            ], 403);
        }

        return null;
    }

    private function isDirectSubordinate(MasterKaryawan $karyawan): bool
    {
        if ((int) $karyawan->id === (int) $this->user_id) {
            return false;
        }

        return MasterKaryawan::query()
            ->where('id', $karyawan->id)
            ->where('is_active', true)
            ->whereJsonContains('atasan_langsung', (string) $this->user_id)
            ->exists();
    }

    private function periodeFromRequest(Request $request): ?string
    {
        $periode = trim((string) ($request->periode ?: $request->bulan ?: $request->tanggal));
        if (!preg_match('/^\d{4}-\d{2}$/', $periode)) {
            return null;
        }

        return $periode;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{counts: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    private function summarize(array $rows, MasterKaryawan $karyawan, string $periode): array
    {
        $start = $periode . '-01';
        $end = Carbon::parse($start, 'Asia/Jakarta')->endOfMonth()->toDateString();
        $now = Carbon::now('Asia/Jakarta');

        $shifts = ShiftKaryawan::query()
            ->select('tanggal', 'shift', 'time_in', 'time_out')
            ->where('karyawan_id', $karyawan->id)
            ->whereBetween('tanggal', [$start, Carbon::parse($end)->addDay()->toDateString()])
            ->get()
            ->keyBy(fn($row) => (string) $row->tanggal);

        $terlambat = 0;
        $cuti = 0;
        $tidakMasuk = 0;
        $tidakPulang = 0;

        foreach ($rows as &$row) {
            $tanggal = (string) ($row['tanggal'] ?? '');
            $shiftRow = $shifts->get($tanggal);
            $isRest = !empty($row['is_rest_day'])
                || MonthlyAbsensiDataBuilder::isRestDayShift($shiftRow->shift ?? null);
            $hasSchedule = $shiftRow !== null && !$isRest;

            if (!$hasSchedule && !$isRest) {
                $row['shift'] = '';
                $row['selisih'] = '';
            }

            $isCuti = $this->isApprovedLeaveLabel((string) ($row['keterangan'] ?? ''));
            $masuk = trim((string) ($row['masuk'] ?? ''));
            $keluar = trim((string) ($row['keluar'] ?? ''));
            $statuses = [];

            if ($isCuti) {
                $cuti++;
                $statuses[] = (string) $row['keterangan'];
            }

            if ($hasSchedule && !$isCuti) {
                $masukLewat = $now->gt($this->checkInDeadline($tanggal, $shiftRow));
                $pulangLewat = $now->gt($this->checkOutDeadline($tanggal, $shiftRow));

                if ($masuk !== '' && str_starts_with((string) ($row['selisih'] ?? ''), '-')) {
                    $terlambat++;
                    $statuses[] = 'Terlambat';
                }

                if ($masuk === '' && $masukLewat) {
                    $tidakMasuk++;
                    $statuses[] = 'Tidak Absen Masuk';
                }

                if ($keluar === '' && $pulangLewat) {
                    $tidakPulang++;
                    $statuses[] = 'Tidak Absen Pulang';
                }
            }

            $row['status'] = $statuses !== []
                ? implode(' / ', $statuses)
                : (string) ($row['keterangan'] ?? '');
        }
        unset($row);

        return [
            'counts' => [
                'terlambat' => $terlambat,
                'cuti' => $cuti,
                'tidak_absen_masuk' => $tidakMasuk,
                'tidak_absen_pulang' => $tidakPulang,
            ],
            'rows' => $rows,
        ];
    }

    private function isApprovedLeaveLabel(string $label): bool
    {
        $label = trim($label);
        if ($label === '' || stripos($label, 'Menunggu HRD') !== false) {
            return false;
        }

        foreach (preg_split('/\s*\/\s*/', $label) ?: [] as $part) {
            if (stripos(trim($part), 'Cuti') === 0) {
                return true;
            }
        }

        return false;
    }

    private function checkInDeadline(string $tanggal, $shiftRow): Carbon
    {
        $times = MasterShiftKaryawan::getShiftTimes((string) $shiftRow->shift);
        $jam = $this->toHms($shiftRow->time_in ?? null, $times['in_hms']);

        return Carbon::parse($tanggal . ' ' . $jam, 'Asia/Jakarta');
    }

    private function checkOutDeadline(string $tanggal, $shiftRow): Carbon
    {
        $times = MasterShiftKaryawan::getShiftTimes((string) $shiftRow->shift);
        $jam = $this->toHms($shiftRow->time_out ?? null, $times['out_hms']);
        $date = $tanggal;

        if (MasterShiftKaryawan::isOvernight(
            $shiftRow->shift ?? null,
            $shiftRow->time_in ?? null,
            $shiftRow->time_out ?? null
        )) {
            $date = Carbon::parse($tanggal, 'Asia/Jakarta')->addDay()->toDateString();
        }

        return Carbon::parse($date . ' ' . $jam, 'Asia/Jakarta');
    }

    private function toHms(?string $value, string $fallback): string
    {
        $value = trim((string) $value);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', $value, $match)) {
            return sprintf('%02d:%02d:%02d', (int) $match[1], (int) $match[2], (int) ($match[3] ?? 0));
        }

        return $fallback;
    }
}
