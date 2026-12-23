<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterDivisi;
use App\Models\MasterJabatan;
use App\Models\PengaturanHariKerjaAbsensi;
use App\Services\Payroll\PayrollWorkingDaysService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class PengaturanHariKerjaAbsensiController extends Controller
{
    public function index(Request $request)
    {
        $data = PengaturanHariKerjaAbsensi::query()
            ->active()
            ->leftJoin('master_jabatan', 'master_jabatan.id', '=', 'pengaturan_hari_kerja_absensi.id_jabatan')
            ->leftJoin('master_divisi', 'master_divisi.id', '=', DB::raw('COALESCE(pengaturan_hari_kerja_absensi.id_divisi, master_jabatan.id_divisi)'))
            ->select(
                'pengaturan_hari_kerja_absensi.*',
                'master_jabatan.nama_jabatan',
                'master_divisi.nama_divisi'
            )
            ->when($request->id_divisi, function ($q, $idDivisi) {
                $q->where(DB::raw('COALESCE(pengaturan_hari_kerja_absensi.id_divisi, master_jabatan.id_divisi)'), $idDivisi);
            })
            ->when($request->id_jabatan, function ($q, $idJabatan) {
                $q->where('pengaturan_hari_kerja_absensi.id_jabatan', $idJabatan);
            })
            ->orderBy('master_divisi.nama_divisi')
            ->orderBy('master_jabatan.nama_jabatan')
            ->orderByDesc('pengaturan_hari_kerja_absensi.berlaku_mulai')
            ->get();

        if ($request->status) {
            $data = $data->where('status', $request->status)->values();
        }

        $data = $this->filterPeriodeColumns($request, $data);

        return Datatables::of($data)->make(true);
    }

    /**
     * Filter kolom periode (YYYY-MM, atau YYYY-MM-DD yang diambil bulannya) dicocokkan per bulan,
     * lalu keyword-nya dikosongkan agar tidak dicari ulang oleh Yajra sebagai teks.
     */
    private function filterPeriodeColumns(Request $request, $data)
    {
        $columns = $request->input('columns');
        if (!is_array($columns)) {
            return $data;
        }

        foreach ($columns as $i => $column) {
            $name = $column['name'] ?? '';
            if (!in_array($name, ['berlaku_mulai', 'berlaku_sampai'], true)) {
                continue;
            }

            $keyword = trim((string) ($column['search']['value'] ?? ''));
            if ($keyword === '') {
                continue;
            }

            $bulan = preg_match('/^(\d{4}-\d{2})(-\d{2})?$/', $keyword, $match) ? $match[1] : null;
            $data = $data->filter(function ($row) use ($name, $bulan) {
                return $bulan !== null && $row->{$name} && $row->{$name}->format('Y-m') === $bulan;
            })->values();

            $columns[$i]['search']['value'] = '';
        }

        $request->merge(['columns' => $columns]);

        return $data;
    }

    /**
     * Add (tanpa id): satu baris per jabatan, semua jabatan gagal bila salah satu bentrok.
     * Edit (dengan id): hanya untuk pengaturan berstatus Mendatang; divisi & jabatan tidak dapat diubah.
     */
    public function store(Request $request)
    {
        $isEdit = $request->id != '';

        $pola = $request->pola_hari_kerja;
        if (!is_string($pola) || !array_key_exists($pola, PengaturanHariKerjaAbsensi::POLA_LABELS)) {
            return response()->json(['message' => 'Pola hari kerja tidak valid'], 422);
        }

        $periode = $this->parsePeriode($request->berlaku_mulai, $request->berlaku_sampai);
        if (is_string($periode)) {
            return response()->json(['message' => $periode], 422);
        }
        [$mulai, $sampai] = $periode;

        $keterangan = trim((string) $request->keterangan) ?: null;
        $now = date('Y-m-d H:i:s');

        if ($isEdit) {
            return $this->withLockedRule($request, function ($data) use ($mulai, $sampai, $pola, $keterangan, $now) {
                if ($data->status !== PengaturanHariKerjaAbsensi::STATUS_MENDATANG) {
                    return response()->json(['message' => "Pengaturan berstatus {$data->status} tidak dapat diubah. Gunakan Change Rule."], 422);
                }

                $previous = null;
                $exclude = [$data->id];
                $start = $mulai;
                if ($data->id_pengaturan_sebelumnya && $mulai !== $data->berlaku_mulai->toDateString()) {
                    $previous = $data->pengaturanSebelumnya()->active()->lockForUpdate()->first();
                    if (!$previous || !$previous->berlaku_sampai
                        || $previous->id_jabatan != $data->id_jabatan
                        || !$previous->berlaku_sampai->copy()->addMonth()->eq($data->berlaku_mulai)
                        || $mulai <= Carbon::now()->startOfMonth()->toDateString()) {
                        return response()->json(['message' => 'Periode pengganti tidak valid. Periksa riwayat.'], 422);
                    }
                    $exclude[] = $previous->id;
                    $start = $previous->berlaku_mulai;
                }

                $bentrok = PengaturanHariKerjaAbsensi::tumpangTindih($data->id_jabatan, $start, $sampai, $exclude)
                    ->lockForUpdate()->get();
                if ($bentrok->isNotEmpty()) {
                    return response()->json(['message' => $this->pesanBentrok($bentrok)], 422);
                }
                if ($previous) {
                    $previous->berlaku_sampai = Carbon::parse($mulai)->subMonth()->toDateString();
                    $previous->updated_by = $this->karyawan;
                    $previous->updated_at = $now;
                    $previous->save();
                }
                $data->pola_hari_kerja = $pola;
                $data->berlaku_mulai = $mulai;
                $data->berlaku_sampai = $sampai;
                $data->keterangan = $keterangan;
                $data->updated_by = $this->karyawan;
                $data->updated_at = $now;
                $data->save();

                return response()->json(['message' => 'Pengaturan hari kerja berhasil diubah'], 200);
            });
        }

        $idDivisi = filter_var($request->id_divisi, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$idDivisi || !MasterDivisi::active()->where('id', $idDivisi)->exists()) {
            return response()->json(['message' => 'Divisi tidak valid atau tidak aktif'], 422);
        }

        $idJabatan = $this->parseIdList($request->id_jabatan);
        if (empty($idJabatan)) {
            return response()->json(['message' => 'Pilih minimal satu jabatan dengan ID yang valid.'], 422);
        }

        return DB::transaction(function () use ($idJabatan, $idDivisi, $pola, $mulai, $sampai, $keterangan, $now) {
            $locked = MasterJabatan::active()->where('id_divisi', $idDivisi)
                ->whereIn('id', $idJabatan)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($locked->count() !== count($idJabatan)) {
                return response()->json(['message' => 'Terdapat jabatan yang tidak aktif atau tidak sesuai dengan divisi yang dipilih'], 422);
            }

            $bentrok = PengaturanHariKerjaAbsensi::tumpangTindih($idJabatan, $mulai, $sampai)->lockForUpdate()->get();
            if ($bentrok->isNotEmpty()) {
                return response()->json(['message' => $this->pesanBentrok($bentrok)], 422);
            }

            foreach ($idJabatan as $id) {
                PengaturanHariKerjaAbsensi::create([
                    'id_divisi' => $idDivisi,
                    'id_jabatan' => $id,
                    'pola_hari_kerja' => $pola,
                    'berlaku_mulai' => $mulai,
                    'berlaku_sampai' => $sampai,
                    'keterangan' => $keterangan,
                    'is_active' => 1,
                    'created_by' => $this->karyawan,
                    'created_at' => $now,
                ]);
            }
            PayrollWorkingDaysService::clearPolaCache();
            return response()->json(['message' => 'Pengaturan hari kerja berhasil disimpan untuk ' . count($idJabatan) . ' jabatan'], 201);
        });
    }

    /**
     * Change Rule: hanya untuk pengaturan berstatus Berlaku. Pengaturan lama diakhiri sebulan sebelum
     * Mulai Berlaku yang baru, lalu dibuat pengaturan baru yang menunjuk ke pengaturan lama.
     */
    public function changeRule(Request $request)
    {
        return $this->withLockedRule($request, function ($lama) use ($request) {
            if ($lama->status !== PengaturanHariKerjaAbsensi::STATUS_BERLAKU) {
                $saran = $lama->status === PengaturanHariKerjaAbsensi::STATUS_MENDATANG ? ' Gunakan Edit.' : '';
                return response()->json(['message' => "Change Rule hanya untuk pengaturan yang sedang Berlaku.{$saran}"], 422);
            }

            if ($lama->pengaturanPengganti()->lockForUpdate()->first()) {
                return response()->json(['message' => 'Sudah ada pengaturan pengganti. Edit atau batalkan terlebih dahulu.'], 422);
            }

            $pola = $request->pola_hari_kerja;
            if (!is_string($pola) || !array_key_exists($pola, PengaturanHariKerjaAbsensi::POLA_LABELS)) {
                return response()->json(['message' => 'Pola hari kerja tidak valid'], 422);
            }

            $periode = $this->parsePeriode($request->berlaku_mulai, $request->berlaku_sampai);
            if (is_string($periode)) {
                return response()->json(['message' => $periode], 422);
            }
            [$mulai, $sampai] = $periode;

            $bulanIni = Carbon::now()->startOfMonth()->toDateString();
            if ($mulai <= $lama->berlaku_mulai->toDateString() || $mulai < $bulanIni) {
                return response()->json(['message' => 'Mulai Berlaku pengaturan baru harus setelah Mulai Berlaku pengaturan lama dan tidak boleh sebelum bulan berjalan'], 422);
            }
            if ($lama->berlaku_sampai && $mulai > $lama->berlaku_sampai->copy()->addMonth()->toDateString()) {
                return response()->json(['message' => 'Mulai Berlaku pengaturan baru melewati periode pengaturan lama. Gunakan Add.'], 422);
            }

            $sampaiLama = PengaturanHariKerjaAbsensi::awalBulan($mulai)->subMonth()->toDateString();

            $bentrok = PengaturanHariKerjaAbsensi::tumpangTindih($lama->id_jabatan, $mulai, $sampai, $lama->id)->lockForUpdate()->get();
            if ($bentrok->isNotEmpty()) {
                return response()->json(['message' => $this->pesanBentrok($bentrok)], 422);
            }

            $now = date('Y-m-d H:i:s');
            $originalEnd = $lama->berlaku_sampai ? $lama->berlaku_sampai->toDateString() : null;
            $lama->berlaku_sampai = $sampaiLama;
            $lama->updated_by = $this->karyawan;
            $lama->updated_at = $now;
            $lama->save();

            PengaturanHariKerjaAbsensi::create([
                'id_divisi' => $lama->id_divisi,
                'id_jabatan' => $lama->id_jabatan,
                'pola_hari_kerja' => $pola,
                'berlaku_mulai' => $mulai,
                'berlaku_sampai' => $sampai,
                'keterangan' => trim((string) $request->keterangan) ?: null,
                'id_pengaturan_sebelumnya' => $lama->id,
                'periode_sebelumnya' => ['berlaku_sampai' => $originalEnd],
                'is_active' => 1,
                'created_by' => $this->karyawan,
                'created_at' => $now,
            ]);

            return response()->json(['message' => 'Pola hari kerja berhasil diganti. Pengaturan sebelumnya berakhir ' . Carbon::parse($sampaiLama)->locale('id')->translatedFormat('F Y')], 201);
        });
    }

    /**
     * Riwayat seluruh pengaturan satu jabatan, termasuk yang dibatalkan.
     */
    public function history(Request $request)
    {
        $idJabatan = (int) $request->id_jabatan;
        if (!$idJabatan) {
            return response()->json(['message' => 'Jabatan wajib diisi'], 422);
        }

        $data = PengaturanHariKerjaAbsensi::query()
            ->leftJoin('master_jabatan', 'master_jabatan.id', '=', 'pengaturan_hari_kerja_absensi.id_jabatan')
            ->leftJoin('master_divisi', 'master_divisi.id', '=', DB::raw('COALESCE(pengaturan_hari_kerja_absensi.id_divisi, master_jabatan.id_divisi)'))
            ->select('pengaturan_hari_kerja_absensi.*', 'master_jabatan.nama_jabatan', 'master_divisi.nama_divisi')
            ->where('pengaturan_hari_kerja_absensi.id_jabatan', $idJabatan)
            ->orderBy('pengaturan_hari_kerja_absensi.berlaku_mulai')
            ->orderBy('pengaturan_hari_kerja_absensi.id')
            ->get();

        return response()->json(['data' => $data], 200);
    }

    /**
     * Delete: membatalkan pengaturan berstatus Mendatang. Bila pengaturan hasil Change Rule dibatalkan,
     * periode pengaturan sebelumnya disambungkan kembali.
     */
    public function delete(Request $request)
    {
        return $this->withLockedRule($request, function ($data) {
            if ($data->status !== PengaturanHariKerjaAbsensi::STATUS_MENDATANG) {
                return response()->json(['message' => "Pengaturan berstatus {$data->status} tidak dapat dibatalkan"], 422);
            }

            $now = date('Y-m-d H:i:s');
            if ($data->id_pengaturan_sebelumnya) {
                $old = $data->periode_sebelumnya;
                $previous = $data->pengaturanSebelumnya()->active()->lockForUpdate()->first();
                // Legacy replacements did not retain the original end (including an open end).
                if (!$previous || !is_array($old) || !array_key_exists('berlaku_sampai', $old)
                    || $previous->id_jabatan != $data->id_jabatan
                    || !$previous->berlaku_sampai
                    || !$previous->berlaku_sampai->copy()->addMonth()->eq($data->berlaku_mulai)) {
                    return response()->json(['message' => 'Periode asli tidak dapat dipastikan. Periksa riwayat sebelum membatalkan.'], 422);
                }
                $conflicts = PengaturanHariKerjaAbsensi::tumpangTindih(
                    $data->id_jabatan, $previous->berlaku_mulai, $old['berlaku_sampai'], [$previous->id, $data->id]
                )->lockForUpdate()->get();
                if ($conflicts->isNotEmpty()) {
                    return response()->json(['message' => $this->pesanBentrok($conflicts)], 422);
                }
                $previous->berlaku_sampai = $old['berlaku_sampai'];
                $previous->updated_by = $this->karyawan;
                $previous->updated_at = $now;
                $previous->save();
            }

            $data->is_active = 0;
            $data->deleted_by = $this->karyawan;
            $data->deleted_at = $now;
            $data->save();

            return response()->json(['message' => 'Pengaturan hari kerja berhasil dibatalkan'], 200);
        });
    }

    private function withLockedRule(Request $request, callable $action)
    {
        $id = filter_var($request->input('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $jobId = $id ? PengaturanHariKerjaAbsensi::active()->whereKey($id)->value('id_jabatan') : null;
        if (!$jobId) {
            return response()->json(['message' => 'Data tidak ditemukan'], 404);
        }

        return DB::transaction(function () use ($id, $jobId, $action) {
            // Serialize all writes for this job, including additions to an empty period.
            $job = MasterJabatan::whereKey($jobId)->lockForUpdate()->first();
            $rule = PengaturanHariKerjaAbsensi::active()->whereKey($id)
                ->where('id_jabatan', $jobId)->lockForUpdate()->first();
            if (!$job || !$rule) {
                return response()->json(['message' => 'Data tidak ditemukan'], 404);
            }
            $response = $action($rule);
            PayrollWorkingDaysService::clearPolaCache();
            return $response;
        });
    }

    public function getDivisi(Request $request)
    {
        $data = MasterDivisi::active()
            ->select('id', 'nama_divisi')
            ->orderBy('nama_divisi')
            ->get();

        return response()->json(['data' => $data], 200);
    }

    public function getJabatan(Request $request)
    {
        $data = MasterJabatan::active()
            ->where('id_divisi', $request->id_divisi)
            ->select('id', 'nama_jabatan')
            ->orderBy('nama_jabatan')
            ->get();

        return response()->json(['data' => $data], 200);
    }

    /**
     * @return array|string [mulai, sampai] (tanggal 1 tiap bulan, sampai null = seterusnya) atau pesan error.
     */
    private function parsePeriode($berlakuMulai, $berlakuSampai)
    {
        $valid = static function ($value) {
            return is_string($value) && preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/D', trim($value), $match)
                && (int) $match[1] >= 1000 && checkdate((int) $match[2], (int) ($match[3] ?? 1), (int) $match[1]);
        };

        if (!$valid($berlakuMulai)) {
            return 'Mulai Berlaku wajib diisi dengan format bulan yang valid';
        }
        $mulai = PengaturanHariKerjaAbsensi::awalBulan($berlakuMulai);

        if ($berlakuSampai === null || $berlakuSampai === '') {
            return [$mulai->toDateString(), null];
        }
        if (!$valid($berlakuSampai)) {
            return 'Format Sampai Berlaku tidak valid';
        }

        $sampai = PengaturanHariKerjaAbsensi::awalBulan($berlakuSampai);
        if ($sampai->lt($mulai)) {
            return 'Sampai Berlaku tidak boleh lebih kecil dari Mulai Berlaku';
        }

        return [$mulai->toDateString(), $sampai->toDateString()];
    }

    private function parseIdList($value)
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }

        $ids = [];
        foreach ((array) $value as $raw) {
            if ((!is_int($raw) && !is_string($raw)) || !filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                return [];
            }
            $ids[(int) $raw] = (int) $raw;
        }
        return array_values($ids);
    }

    private function pesanBentrok($bentrok)
    {
        $namaJabatan = MasterJabatan::whereIn('id', $bentrok->pluck('id_jabatan')->unique())->pluck('nama_jabatan', 'id');

        $detail = $bentrok->map(function ($item) use ($namaJabatan) {
            $mulai = $item->berlaku_mulai->locale('id')->translatedFormat('F Y');
            $sampai = $item->berlaku_sampai ? $item->berlaku_sampai->locale('id')->translatedFormat('F Y') : 'Seterusnya';
            $nama = $namaJabatan[$item->id_jabatan] ?? "Jabatan #{$item->id_jabatan}";
            return "{$nama} ({$item->pola_hari_kerja_label}, {$mulai} – {$sampai})";
        })->unique()->implode('; ');

        return "Periode sudah tercakup di pengaturan lain: {$detail}";
    }
}
