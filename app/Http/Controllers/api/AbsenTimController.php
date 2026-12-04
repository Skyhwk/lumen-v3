<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterKaryawan;
use App\Models\MasterShiftKaryawan;
use App\Models\ShiftKaryawan;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use App\Services\Hr\RekapLiburKalenderService;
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
            'today' => $ringkasan['today'],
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
     * @return array{today: string, counts: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    private function summarize(
        array $rows,
        MasterKaryawan $karyawan,
        string $periode,
        ?RekapLiburKalenderService $rekapLibur = null,
        ?Carbon $now = null
    ): array
    {
        $start = $periode . '-01';
        $end = Carbon::parse($start, 'Asia/Jakarta')->endOfMonth()->toDateString();
        $now = $now ? $now->copy()->timezone('Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $rekapLibur = $rekapLibur ?? new RekapLiburKalenderService();

        $shifts = ShiftKaryawan::query()
            ->select('tanggal', 'shift', 'time_in', 'time_out')
            ->where('karyawan_id', $karyawan->id)
            ->whereBetween('tanggal', [$start, Carbon::parse($end)->addDay()->toDateString()])
            ->get()
            ->keyBy(fn($row) => (string) $row->tanggal);

        $terlambat = 0;
        $cuti = 0;
        $izin = 0;
        $tidakMasuk = 0;
        $tidakPulang = 0;

        foreach ($rows as &$row) {
            $tanggal = (string) ($row['tanggal'] ?? '');
            $shiftRow = $shifts->get($tanggal);
            $isRest = !empty($row['is_rest_day'])
                || MonthlyAbsensiDataBuilder::isRestDayShift($shiftRow->shift ?? null);
            $isDefaultRegularDay = $shiftRow === null
                && !$isRest
                && $tanggal !== ''
                && $rekapLibur->isWorkingDay($tanggal);
            $hasSchedule = ($shiftRow !== null && !$isRest) || $isDefaultRegularDay;

            if (!$hasSchedule && !$isRest) {
                $row['shift'] = '';
                $row['selisih'] = '';
            } elseif ($isDefaultRegularDay && trim((string) ($row['shift'] ?? '')) === '') {
                $row['shift'] = 'SHREGULAR';
            }

            $keterangan = (string) ($row['keterangan'] ?? '');
            $excuseKind = $this->resolveApprovedExcuseKind($keterangan);
            $isCuti = $excuseKind === 'cuti';
            $isIzin = $excuseKind === 'izin';
            $row['excuse_kind'] = $excuseKind;

            $masuk = trim((string) ($row['masuk'] ?? ''));
            $keluar = trim((string) ($row['keluar'] ?? ''));
            $statuses = [];

            if ($isCuti) {
                $cuti++;
                $statuses[] = $keterangan;
            } elseif ($isIzin) {
                $izin++;
                $statuses[] = $keterangan;
            }

            if ($hasSchedule && !$isCuti && !$isIzin) {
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
                : $keterangan;
        }
        unset($row);

        return [
            'today' => $now->toDateString(),
            'counts' => [
                'terlambat' => $terlambat,
                'cuti' => $cuti,
                'izin' => $izin,
                'tidak_absen_masuk' => $tidakMasuk,
                'tidak_absen_pulang' => $tidakPulang,
            ],
            'rows' => $rows,
        ];
    }

    private function resolveApprovedExcuseKind(string $label): ?string
    {
        $label = trim($label);
        if ($label === '') {
            return null;
        }

        $hasIzin = false;

        foreach (preg_split('/\s*\/\s*/', $label) ?: [] as $part) {
            $part = trim($part);
            if ($part === '' || stripos($part, 'Menunggu HRD') !== false) {
                continue;
            }

            if (stripos($part, 'Cuti') === 0 || stripos($part, 'Pengganti Hari Libur') === 0) {
                return 'cuti';
            }

            if (stripos($part, 'Masuk pengganti hari libur') === 0) {
                continue;
            }

            $hasIzin = true;
        }

        return $hasIzin ? 'izin' : null;
    }

    private function checkInDeadline(string $tanggal, ?object $shiftRow): Carbon
    {
        $shiftCode = ($shiftRow && !empty($shiftRow->shift)) ? (string) $shiftRow->shift : 'SHREGULAR';
        $times = MasterShiftKaryawan::getShiftTimes($shiftCode);
        $jam = $this->toHms($shiftRow->time_in ?? null, $times['in_hms']);

        return Carbon::parse($tanggal . ' ' . $jam, 'Asia/Jakarta');
    }

    private function checkOutDeadline(string $tanggal, ?object $shiftRow): Carbon
    {
        $shiftCode = ($shiftRow && !empty($shiftRow->shift)) ? (string) $shiftRow->shift : 'SHREGULAR';
        $times = MasterShiftKaryawan::getShiftTimes($shiftCode);
        $jam = $this->toHms($shiftRow->time_out ?? null, $times['out_hms']);
        $date = $tanggal;

        if ($shiftRow && MasterShiftKaryawan::isOvernight(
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
