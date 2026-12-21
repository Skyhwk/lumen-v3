<?php

namespace App\Http\Controllers\api;

use Illuminate\Http\Request;
use \App\Models\{Absensi, RekapMasukKerja, RekapLiburKalender, ShiftKaryawan, MasterKaryawan, MasterShiftKaryawan, PengaturanHariKerjaAbsensi};
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use App\Services\Hr\MonthlyAbsensiGenerateOrchestrator;
use App\Services\Payroll\PayrollWorkingDaysService;


class UpdateAbsensiController extends Controller
{
    public function hari($tanggal)
    {
        return MonthlyAbsensiDataBuilder::hariIndonesia($tanggal);
    }

    // Need test from front-end
    public function updateJadwal(Request $request)
    {
        $orchestrator = new MonthlyAbsensiGenerateOrchestrator();
        DB::beginTransaction();
        try {
            $masukJam = $orchestrator->normalizeJamForDb($request->masuk);
            $keluarJam = $orchestrator->normalizeJamForDb($request->keluar);

            if ($masukJam !== '') {
                if ($request->id_masuk != '') {
                    Absensi::where('id', '!=', $request->id_masuk)
                        ->where('karyawan_id', $request->id)
                        ->where('tanggal', $request->tgl_masuk)
                        ->where('status', 'Masuk')->delete();

                    Absensi::where('id', $request->id_masuk)->update([
                        'kode_kartu' => NULL,
                        'jam' => $masukJam,
                    ]);
                } else {
                    Absensi::insert([
                        'karyawan_id' => $request->id,
                        'tanggal' => $request->tgl,
                        'hari' => self::hari($request->tgl),
                        'jam' => $masukJam,
                        'status' => 'Masuk',
                    ]);
                }
            }
            if ($keluarJam !== '') {
                if ($request->id_keluar != '') {
                    Absensi::where('id', '!=', $request->id_keluar)
                        ->where('karyawan_id', $request->id)
                        ->where('tanggal', $request->tgl_keluar)
                        ->where('status', 'Keluar')->delete();

                    Absensi::where('id', $request->id_keluar)->update([
                        'kode_kartu' => NULL,
                        'jam' => $keluarJam,
                    ]);
                } else {
                    $tanggal = $request->tgl;
                    if (MasterShiftKaryawan::isOvernight($request->shift)) {
                        $tanggal = DATE('Y-m-d', strtotime($request->tgl . '+1day'));
                    }
                    Absensi::insert([
                        'karyawan_id' => $request->id,
                        'tanggal' => $tanggal,
                        'hari' => self::hari($tanggal),
                        'jam' => $keluarJam,
                        'status' => 'Keluar',
                    ]);
                }
            }
            DB::commit();
            return response()->json([
                'message' => 'Berhasil Update Absensi.!'
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function deleteJadwal(Request $request)
    {
        DB::beginTransaction();
        try {
            $karyawanId = (int) $request->id;
            if ($karyawanId < 1) {
                return response()->json(['message' => 'Karyawan tidak valid.'], 422);
            }

            $tanggal = (string) ($request->tgl ?? '');
            if ($tanggal === '') {
                return response()->json(['message' => 'Tanggal wajib diisi.'], 422);
            }

            $masukDate = (string) ($request->tgl_masuk ?: $tanggal);
            Absensi::where('karyawan_id', $karyawanId)
                ->where('tanggal', $masukDate)
                ->where('status', 'Masuk')
                ->delete();

            $keluarDate = (string) ($request->tgl_keluar ?: $tanggal);
            if ($request->tgl_keluar === '' && MasterShiftKaryawan::isOvernight($request->shift)) {
                $keluarDate = date('Y-m-d', strtotime($tanggal . ' +1 day'));
            }
            Absensi::where('karyawan_id', $karyawanId)
                ->where('tanggal', $keluarDate)
                ->where('status', 'Keluar')
                ->delete();

            DB::commit();

            return response()->json([
                'message' => 'Berhasil Menghapus Absensi.!',
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // Tested - Clear
    public function generateJadwal(Request $request)
    {
        $orchestrator = new MonthlyAbsensiGenerateOrchestrator();
        DB::beginTransaction();
        try {
            // Generate manual = rekap saja (selaras absensi:generate-monthly), tanpa menulis ulang tabel absensi.
            $orchestrator->persistGenerate(
                (int) $request->id_karyawan,
                (string) $request->bulan,
                null,
                (array) $request->data,
                $this->karyawan ? (int) $this->karyawan : null
            );
            DB::commit();
            return response()->json([
                'message' => 'Berhasil Generate Absensi.!'
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function SelectUserbyDivisi(Request $request)
    {
        $reqBulan = $request->bulan;
        $data = MasterKaryawan::with([
            'jabatan',
            'divisi',
            'rekap' => function ($query) use ($reqBulan) {
                $query->where('bulan', $reqBulan)
                    ->where('is_active', true)
                    ->select('id', 'karyawan_id', 'bulan');
            },
        ])
            ->whereIn('id_cabang', $this->privilageCabang)
            ->whereRaw('CASE WHEN is_active = 0 THEN CAST(NOW() as DATE) <= DATE_ADD(effective_date, INTERVAL 1 month) ELSE is_active = 1 END');

        if ($request->id_jabatan) {
            $data->where('id_jabatan', $request->id_jabatan);
        } elseif ($request->departement && $request->departement !== 'all') {
            $data->where('id_department', $request->departement);
        }

        return datatables()->of($data)->make(true);
    }

    public function generateJadwalBackup(Request $request)
    {
        DB::beginTransaction();
        try {
            $bulan = explode("-", $request->bulan);
            $cek = RekapMasukKerja::where('karyawan_id', $request->id_karyawan)
                ->where('tahun', $bulan[0])
                ->where('bulan', $request->bulan)
                ->where('is_active', true)
                ->first();
            if ($cek) {
                RekapMasukKerja::where('karyawan_id', $request->id_karyawan)
                    ->where('tahun', $bulan[0])
                    ->where('bulan', $request->bulan)
                    ->where('is_active', true)
                    ->update([
                        'rejected_by' => $this->karyawan,
                        'rejected_at' => date('Y-m-d H:i:s'),
                        'is_active' => false
                    ]);
            }

            $karyawanMeta = MasterKaryawan::select('id_jabatan', 'grade')->find($request->id_karyawan);
            $idJabatan = $karyawanMeta && $karyawanMeta->id_jabatan !== null ? (int) $karyawanMeta->id_jabatan : null;
            $grade = $karyawanMeta ? (string) ($karyawanMeta->grade ?? '') : null;

            if (!PayrollWorkingDaysService::usesAssignedShifts($idJabatan, (string) $request->bulan)
                && !RekapLiburKalender::where('tahun', $bulan[0])->where('is_active', true)->exists()) {
                throw new \RuntimeException('Kalender hari kerja belum di set untuk tahun ' . $bulan[0] . '.');
            }

            $rekapRows = [];
            foreach ($request->tanggal as $key => $value) {
                $rekapRows[] = [
                    'tanggal' => $value,
                    'shift' => $request->shift[$key] ?? '',
                    'masuk' => $request->masuk[$key] ?? '',
                    'keluar' => $request->keluar[$key] ?? '',
                ];
            }
            $masuk_kerja = PayrollWorkingDaysService::collectMasukKerjaDates(
                $rekapRows,
                $idJabatan,
                $request->bulan,
                (int) $request->id_karyawan,
                $grade
            );

            $hariKerjaExpected = PayrollWorkingDaysService::expectedHariKerjaForKaryawan(
                (int) $request->id_karyawan,
                $idJabatan,
                $request->bulan,
                $grade
            );

            RekapMasukKerja::insert([
                'karyawan_id' => $request->id_karyawan,
                'tahun' => $bulan[0],
                'bulan' => $request->bulan,
                'tanggal' => json_encode($masuk_kerja),
                'hari_kerja' => $hariKerjaExpected,
                'added_by' => $this->karyawan,
                'added_at' => date('Y-m-d H:i:s')
            ]);
            DB::commit();
            return response()->json([
                'message' => 'Berhasil Generate Absensi.!'
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function indexAbsen(Request $request)
    {
        try {
            date_default_timezone_set('Asia/Jakarta');

            $karyawanId = (int) $request->id_karyawan;
            $karyawan = MasterKaryawan::select('id', 'nik_karyawan', 'nama_lengkap', 'id_jabatan', 'grade')->find($karyawanId);
            if (!$karyawan) {
                return response()->json(['message' => 'Karyawan tidak ditemukan'], 404);
            }

            $builder = new MonthlyAbsensiDataBuilder();
            $bulanYm = (string) $request->tgl;
            $data = $builder->buildForKaryawan($karyawanId, $bulanYm);
            $grade = (string) ($karyawan->grade ?? '');
            $hasValidBulan = $bulanYm !== '' && preg_match('/^\d{4}-\d{2}$/', $bulanYm);
            $periodLabel = $hasValidBulan
                ? \App\Services\Hr\AbsensiPeriodeService::periodLabel($bulanYm, $grade)
                : null;
            $idJabatan = $karyawan->id_jabatan !== null ? (int) $karyawan->id_jabatan : null;
            $pola = $hasValidBulan
                ? PayrollWorkingDaysService::resolvePolaHariKerja($idJabatan, $bulanYm)
                : null;

            return response()->json([
                'data' => $data,
                'period_label' => $periodLabel,
                'grade' => $grade,
                'pola_hari_kerja' => $pola,
                'pola_hari_kerja_label' => $pola ? (PengaturanHariKerjaAbsensi::POLA_LABELS[$pola] ?? $pola) : null,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
