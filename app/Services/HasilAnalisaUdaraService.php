<?php

namespace App\Services;

use App\Models\HasilAnalisaUdara;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\TemplateStp;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Penyimpanan hasil pengujian udara ke tabel hasil_analisa_udara.
 *
 * Dipakai oleh seluruh menu Data Lapangan Udara saat approval.
 * Panggil simpan() di dalam transaksi approval yang sudah dibuka controller.
 * Jika simpan gagal, lempar exception agar controller melakukan rollback.
 *
 * Kunci unik tabel:
 * id_order_detail + id_parameter + sumber_analisa + referensi_analisa
 */
class HasilAnalisaUdaraService
{
    public const SUMBER_FDL = 'FDL';
    public const JENIS_DIRECT = 'DIRECT READING';

    /**
     * Simpan satu hasil pengujian udara.
     *
     * Field wajib:
     * - id_order_detail atau no_sampel
     * - id_parameter atau nama_parameter
     * - referensi_analisa
     * - input_analis
     * - hasil_analisa
     * - created_by atau approved_atasan_by
     *
     * @param  array  $payload
     * @return HasilAnalisaUdara
     */
    public function simpan(array $payload)
    {
        $data = $this->siapkanData($payload);
        $this->pastikanBelumAda($data);

        try {
            return HasilAnalisaUdara::create($data);
        } catch (QueryException $e) {
            if ($this->adalahDuplikat($e)) {
                throw new RuntimeException($this->pesanDuplikat($data));
            }

            throw $e;
        }
    }

    /**
     * Simpan beberapa hasil sekaligus, misalnya sampel dengan lebih dari satu parameter.
     * Jika satu baris gagal, exception dilempar agar transaksi pemanggil dibatalkan.
     *
     * @param  array  $daftarPayload
     * @return array
     */
    public function simpanBanyak(array $daftarPayload)
    {
        $hasil = [];
        foreach ($daftarPayload as $payload) {
            $hasil[] = $this->simpan($payload);
        }

        return $hasil;
    }

    /**
     * Jalankan proses approval lapangan dan simpan hasil analisa dalam satu transaksi.
     * Jika salah satu gagal, seluruh perubahan dibatalkan.
     *
     * @param  callable  $prosesApproval
     * @param  array  $payload
     * @return HasilAnalisaUdara
     */
    public function simpanSaatApproval(callable $prosesApproval, array $payload)
    {
        return DB::transaction(function () use ($prosesApproval, $payload) {
            $prosesApproval();

            return $this->simpan($payload);
        });
    }

    /**
     * Bentuk referensi data lapangan: nama_tabel:id
     *
     * @param  string  $namaTabel
     * @param  int|string  $id
     * @return string
     */
    public function referensiLapangan($namaTabel, $id)
    {
        $referensi = trim((string) $namaTabel) . ':' . $id;
        if (strlen($referensi) > 100) {
            throw new InvalidArgumentException('referensi_analisa maksimal 100 karakter');
        }

        return $referensi;
    }

    /**
     * Contoh penggunaan untuk programmer menu Data Lapangan Udara.
     *
     * Controller approval Getaran yang sudah memakai DB::beginTransaction():
     *
     * use App\Services\HasilAnalisaUdaraService;
     *
     * $data->is_approve = 1;
     * $data->approved_by = $this->karyawan;
     * $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
     * $data->save();
     *
     * $service = app(HasilAnalisaUdaraService::class);
     * $service->simpan([
     *     'id_order_detail' => $po->id,
     *     'no_sampel' => $data->no_sampel,
     *     'id_parameter' => $param->id,
     *     'nama_parameter' => $param->nama_lab,
     *     'jenis_analisa' => HasilAnalisaUdaraService::JENIS_DIRECT,
     *     'is_personal' => false,
     *     'jenis_pengujian' => 'Getaran',
     *     'sumber_analisa' => HasilAnalisaUdaraService::SUMBER_FDL,
     *     'referensi_analisa' => $service->referensiLapangan('data_lapangan_getaran', $data->id),
     *     'percobaan_ke' => 1,
     *     'input_analis' => json_decode($data->nilai_pengukuran, true),
     *     'hasil_analisa' => json_decode($hasil, true),
     *     'is_approved' => 1,
     *     'approved_atasan_by' => $this->karyawan,
     *     'approved_atasan_at' => $data->approved_at,
     *     'created_by' => $this->karyawan,
     * ]);
     *
     * Menu Cahaya yang hasilnya skalar:
     *
     * $service->simpan([
     *     'no_sampel' => $data->no_sampel,
     *     'id_parameter' => $parameter->id,
     *     'is_personal' => false,
     *     'jenis_pengujian' => 'Pencahayaan',
     *     'sumber_analisa' => HasilAnalisaUdaraService::SUMBER_FDL,
     *     'referensi_analisa' => $service->referensiLapangan('data_lapangan_cahaya', $data->id),
     *     'percobaan_ke' => 1,
     *     'input_analis' => json_decode($data->pengukuran, true),
     *     'hasil_analisa' => [
     *         'hasil' => $data_kalkulasi['hasil'],
     *         'satuan' => $data_kalkulasi['satuan'],
     *     ],
     *     'is_approved' => 1,
     *     'approved_atasan_by' => $this->karyawan,
     *     'approved_atasan_at' => Carbon::now()->format('Y-m-d H:i:s'),
     *     'created_by' => $this->karyawan,
     * ]);
     *
     * Jika controller belum membuka transaksi:
     *
     * $service->simpanSaatApproval(function () use ($data) {
     *     $data->is_approve = 1;
     *     $data->save();
     * }, $payload);
     *
     * Referensi per menu:
     * - Cahaya: data_lapangan_cahaya:{id}
     * - Debu Personal: data_lapangan_debu_personal:{id}
     * - Direct Lain: data_lapangan_direct_lain:{id}
     * - Emisi Cerobong: data_lapangan_emisi_cerobong:{id}
     * - Emisi Kendaraan: data_lapangan_emisi_kendaraan:{id}
     * - Ergonomi: data_lapangan_ergonomi:{id}
     * - Getaran: data_lapangan_getaran:{id}
     * - Getaran Perseorangan: data_lapangan_getaran_personal:{id}
     * - Iklim Dingin: data_lapangan_iklim_dingin:{id}
     * - Iklim Panas: data_lapangan_iklim_panas:{id}
     * - Kebisingan: data_lapangan_kebisingan:{id}
     * - Kebisingan Personal: data_lapangan_kebisingan_personal:{id}
     * - Kebisingan Sound Meter: data_lapangan_kebisingan_by_sound_meter:{id}
     * - Lingkungan Hidup: data_lapangan_lingkungan_hidup:{id}
     * - Lingkungan Kerja: data_lapangan_lingkungan_kerja:{id}
     * - Listrik Magnet: data_lapangan_medan_lm:{id}
     * - Microbiologi Udara: data_lapangan_microbiologi:{id}
     * - Partikulat Meter: data_lapangan_partikulat_meter:{id}
     * - Psikologi: data_lapangan_psikologi:{id}
     * - Senyawa Volatile: data_lapangan_senyawa_volatile:{id}
     * - Sinar UV: data_lapangan_sinaruv:{id}
     * - Swab Tes: data_lapangan_swab:{id}
     *
     * Menu personal memakai is_personal = true.
     * Kolom percobaan_ke sudah tidak dipakai.
     *
     * @return array
     */
    public function contohPenggunaan()
    {
        return [
            'sumber_analisa' => self::SUMBER_FDL,
            'jenis_analisa' => self::JENIS_DIRECT,
            // 'percobaan_ke' => 1,
            'is_approved' => 1,
            'referensi_analisa' => $this->referensiLapangan('data_lapangan_getaran', 123),
        ];
    }

    private function siapkanData(array $payload)
    {
        $order = $this->cariOrderDetail($payload);
        $parameter = $this->cariParameter($payload);
        $sekarang = Carbon::now()->format('Y-m-d H:i:s');
        $petugas = $this->teks($payload['created_by'] ?? $payload['approved_atasan_by'] ?? null);
        $waktuApproval = $payload['approved_atasan_at'] ?? $payload['approved_tc_at'] ?? $sekarang;
        $isApproved = array_key_exists('is_approved', $payload)
            ? (int) (bool) $payload['is_approved']
            : 1;
        $sumberAnalisa = $this->teks($payload['sumber_analisa'] ?? null) ?: self::SUMBER_FDL;

        if (strlen($sumberAnalisa) > 30) {
            throw new InvalidArgumentException('sumber_analisa maksimal 30 karakter');
        }

        $jenisAnalisaDiminta = $this->teks($payload['jenis_analisa'] ?? null);
        $stp = $this->cariStp($parameter->nama_lab, $jenisAnalisaDiminta, $payload['id_stp'] ?? null);
        $jenisAnalisa = $jenisAnalisaDiminta
            ?: ($stp ? $stp->name : ($sumberAnalisa === self::SUMBER_FDL ? self::JENIS_DIRECT : null));

        if ($jenisAnalisa === null) {
            throw new InvalidArgumentException('jenis_analisa wajib diisi');
        }

        $referensiAnalisa = $this->teksWajib($payload['referensi_analisa'] ?? null, 'referensi_analisa');
        if (strlen($referensiAnalisa) > 100) {
            throw new InvalidArgumentException('referensi_analisa maksimal 100 karakter');
        }

        // $percobaanKe = (int) ($payload['percobaan_ke'] ?? 1);
        // if ($percobaanKe < 1) {
        //     throw new InvalidArgumentException('percobaan_ke minimal 1');
        // }

        if ($petugas === null) {
            throw new InvalidArgumentException('created_by atau approved_atasan_by wajib diisi');
        }

        return [
            'id_data_kode_analisa' => $payload['id_data_kode_analisa'] ?? null,
            'kode_analisa' => $payload['kode_analisa'] ?? null,
            'id_order_detail' => $order->id,
            'no_sampel' => $order->no_sampel,
            'no_sampel_lama' => $payload['no_sampel_lama'] ?? null,
            'tanggal_terima' => $payload['tanggal_terima'] ?? ($order->tanggal_terima ?? null),
            'id_parameter' => $parameter->id,
            'nama_parameter' => $parameter->nama_lab,
            'id_stp' => $payload['id_stp'] ?? ($stp ? $stp->id : null),
            'jenis_analisa' => $jenisAnalisa,
            'is_personal' => array_key_exists('is_personal', $payload) ? (int) (bool) $payload['is_personal'] : null,
            'jenis_pengujian' => $payload['jenis_pengujian'] ?? null,
            'sumber_analisa' => $sumberAnalisa,
            'referensi_analisa' => $referensiAnalisa,
            // 'percobaan_ke' => $percobaanKe,
            // 'tipe_percobaan' => $payload['tipe_percobaan'] ?? null,
            'input_analis' => $this->jsonPengukuran($payload['input_analis'] ?? null, 'input_analis'),
            'hasil_analisa' => $this->jsonHasil($payload['hasil_analisa'] ?? null, $payload['satuan'] ?? null),
            'hasil_analisa_koreksi' => $payload['hasil_analisa_koreksi'] ?? null,
            'is_approved' => $isApproved,
            'approved_atasan_by' => $payload['approved_atasan_by'] ?? ($isApproved ? $petugas : null),
            'approved_atasan_at' => $isApproved ? $waktuApproval : ($payload['approved_atasan_at'] ?? null),
            'approved_tc_by' => $payload['approved_tc_by'] ?? null,
            'approved_tc_at' => $payload['approved_tc_at'] ?? null,
            'is_active' => array_key_exists('is_active', $payload) ? (int) (bool) $payload['is_active'] : 1,
            'created_by' => $petugas,
            'created_at' => $payload['created_at'] ?? $sekarang,
            'updated_by' => $payload['updated_by'] ?? null,
            'updated_at' => $payload['updated_at'] ?? null,
        ];
    }

    private function pastikanBelumAda(array $data)
    {
        $ada = HasilAnalisaUdara::where('id_order_detail', $data['id_order_detail'])
            ->where('id_parameter', $data['id_parameter'])
            ->where('sumber_analisa', $data['sumber_analisa'])
            ->where('referensi_analisa', $data['referensi_analisa'])
            // ->where('percobaan_ke', $data['percobaan_ke'])
            ->exists();

        if ($ada) {
            throw new RuntimeException($this->pesanDuplikat($data));
        }
    }

    private function cariOrderDetail(array $payload)
    {
        if (!empty($payload['id_order_detail'])) {
            $order = OrderDetail::where('id', $payload['id_order_detail'])->first();
        } elseif (!empty($payload['no_sampel'])) {
            $order = OrderDetail::where('no_sampel', $payload['no_sampel'])
                ->where('is_active', true)
                ->first();
        } else {
            throw new InvalidArgumentException('id_order_detail atau no_sampel wajib diisi');
        }

        if (!$order) {
            throw new RuntimeException('Order detail tidak ditemukan');
        }

        if (!empty($payload['no_sampel']) && $payload['no_sampel'] !== $order->no_sampel) {
            throw new InvalidArgumentException('no_sampel tidak sesuai dengan order detail');
        }

        return $order;
    }

    private function cariParameter(array $payload)
    {
        if (!empty($payload['id_parameter'])) {
            $parameter = Parameter::where('id', $payload['id_parameter'])->first();
        } elseif (!empty($payload['nama_parameter'])) {
            $parameter = Parameter::where('nama_lab', $payload['nama_parameter'])->first();
        } else {
            throw new InvalidArgumentException('id_parameter atau nama_parameter wajib diisi');
        }

        if (!$parameter) {
            throw new RuntimeException('Parameter pengujian tidak ditemukan');
        }

        return $parameter;
    }

    private function cariStp($namaParameter, $jenisAnalisa, $idStp)
    {
        if (!empty($idStp)) {
            return TemplateStp::where('id', $idStp)->first();
        }

        $daftar = TemplateStp::where('is_active', 1)
            ->whereRaw('JSON_CONTAINS(`param`, ?)', [json_encode($namaParameter)])
            ->get();

        if ($daftar->isEmpty()) {
            return null;
        }

        if ($jenisAnalisa) {
            $cocok = $daftar->first(function ($stp) use ($jenisAnalisa) {
                return strcasecmp($stp->name, $jenisAnalisa) === 0
                    || ($this->jenisDirect($jenisAnalisa) && $this->jenisDirect($stp->name));
            });
            if ($cocok) {
                return $cocok;
            }
        }

        $direct = $daftar->first(function ($stp) {
            return $this->jenisDirect($stp->name);
        });

        return $direct ?: $daftar->first();
    }

    private function jenisDirect($nilai)
    {
        $teks = strtoupper(trim((string) $nilai));

        return in_array($teks, ['DIRECT', 'DIRECT READING'], true);
    }

    private function jsonPengukuran($value, $field)
    {
        $value = $this->normalisasiJson($value, $field);

        if (!is_array($value) || $value === []) {
            throw new InvalidArgumentException($field . ' wajib diisi');
        }

        return $value;
    }

    private function jsonHasil($value, $satuan)
    {
        if (is_string($value)) {
            $trim = trim($value);
            $decoded = json_decode($trim, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $value = $decoded;
            } elseif ($trim !== '') {
                $value = $trim;
            }
        }

        if (is_object($value)) {
            $value = json_decode(json_encode($value), true);
        }

        if (is_array($value) && $value !== []) {
            if ($satuan !== null && !array_key_exists('satuan', $value)) {
                $value['satuan'] = $satuan;
            }

            return $value;
        }

        if ($value === null || $value === '') {
            throw new InvalidArgumentException('hasil_analisa wajib diisi');
        }

        $hasil = ['hasil' => $value];
        if ($satuan !== null && $satuan !== '') {
            $hasil['satuan'] = $satuan;
        }

        return $hasil;
    }

    private function normalisasiJson($value, $field)
    {
        if (is_object($value)) {
            $value = json_decode(json_encode($value), true);
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new InvalidArgumentException($field . ' harus berupa JSON yang valid');
            }
            $value = $decoded;
        }

        return $value;
    }

    private function teksWajib($value, $field)
    {
        $teks = $this->teks($value);
        if ($teks === null) {
            throw new InvalidArgumentException($field . ' wajib diisi');
        }

        return $teks;
    }

    private function teks($value)
    {
        if ($value === null) {
            return null;
        }

        $teks = trim((string) $value);

        return $teks === '' ? null : $teks;
    }

    private function adalahDuplikat(QueryException $e)
    {
        $kode = (string) $e->getCode();
        $pesan = $e->getMessage();

        return $kode === '23000'
            || strpos($pesan, 'hasil_udara_sumber_unique') !== false;
            // || strpos($pesan, 'hasil_udara_sumber_percobaan_unique') !== false;
    }

    private function pesanDuplikat(array $data)
    {
        return 'Hasil pengujian sudah tersimpan untuk sampel ' . $data['no_sampel']
            . ', parameter ' . $data['nama_parameter'];
            // . ', percobaan ke-' . $data['percobaan_ke'];
    }
}
