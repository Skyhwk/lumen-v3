<?php

namespace App\Http\Controllers\api;

use App\Support\FdlOrderDetailNoSampelSync;

use App\Models\DataLapanganKebisingan;
use App\Models\OrderDetail;
use App\Models\MasterSubKategori;
use App\Models\MasterKaryawan;
use App\Models\Parameter;

use App\Models\KebisinganHeader;
use App\Models\WsValueUdara;

use App\Services\NotificationFdlService;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;
use App\Models\AnalystFormula as Formula;
use App\Services\AnalystFormula;
use Exception;
// use App\Services\HasilAnalisaUdaraService;
use App\Services\HasilDirectUdaraWriter;

class FdlKebisinganController extends Controller
{
    public function tabCounts()
    {
        $base = DataLapanganKebisingan::query();

        return response()->json([
            'success' => true,
            'data' => [
                'pending' => (clone $base)->where(function ($query) {
                    $query->where('is_approve', 0)->orWhereNull('is_approve');
                })->count(),
                'approved' => (clone $base)->where('is_approve', 1)->count(),
            ],
        ]);
    }

    public function indexAll(Request $request)
    {
        $this->autoBlock();
        $data = DataLapanganKebisingan::with('detail')->orderBy('id', 'desc');
        $this->applyApprovalFilter($data, $request);

        return Datatables::of($data)
            ->filterColumn('created_by', function ($query, $keyword) {
                $query->where('created_by', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('detail.tanggal_sampling', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('tanggal_sampling', 'like', '%' . $keyword . '%');
                });
            })
            ->filterColumn('created_at', function ($query, $keyword) {
                $query->where('created_at', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('no_sampel', function ($query, $keyword) {
                $query->where('no_sampel', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('no_sampel_lama', function ($query, $keyword) {
                $query->where('no_sampel_lama', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('detail.nama_perusahaan', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('nama_perusahaan', 'like', '%' . $keyword . '%');
                });
            })
            ->filterColumn('detail.kategori_2', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('kategori_2', 'like', '%' . $keyword . '%');
                });
            })
            ->filterColumn('detail.kategori_3', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('kategori_3', 'like', '%' . $keyword . '%');
                });
            })
            ->make(true);
    }

    public function index(Request $request)
    {
        $data = DataLapanganKebisingan::with('detail')
            ->where('is_blocked', false)
            ->where('created_by', $this->karyawan)
            ->whereDate('created_at', '>=', Carbon::now()->subDays(3))
            ->orderBy('no_sampel', 'asc');
        return Datatables::of($data)->make(true);
    }

    public function approve(Request $request)
    {
        DB::beginTransaction();
        try {
            // $hasilService = app(HasilAnalisaUdaraService::class);
            $writer = app(HasilDirectUdaraWriter::class);
            // ==== Validasi Awal ====
            if (empty($request->id)) {
                return response()->json([
                    'message' => "ID tidak ditemukan.",
                ], 400);
            }

            $po = OrderDetail::where('no_sampel', $request->no_sampel)
                ->where('is_active', true)
                ->first();

            if (!$po) {
                throw new Exception("OrderDetail tidak ditemukan untuk no sampel {$request->no_sampel}");
            }

            $writer->lockOrder('KEBISINGAN', $po);

            // ==== Ambil Parameter ====
            $decoded = json_decode($po->parameter, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                throw new Exception("Parameter tidak valid atau bukan JSON");
            }

            $parts = explode(';', $decoded[0] ?? '');
            $parameterValue = $parts[1] ?? null;
            if (!$parameterValue) {
                throw new Exception("Parameter tidak valid di data order detail");
            }

            $param = Parameter::where('nama_lab', $parameterValue)
                ->where('id_kategori', 4)
                ->where('is_active', true)
                ->first();

            if (!$param) {
                throw new Exception("Parameter {$parameterValue} tidak ditemukan pada kategori 4");
            }

            // ==== Data Lapangan ====
            $dataLapangan = DataLapanganKebisingan::find($request->id);
            if (!$dataLapangan) {
                throw new Exception("Data Lapangan tidak ditemukan");
            }

            $no_sample = $dataLapangan->no_sampel;
            $jenis_durasi = explode('-', $dataLapangan->jenis_durasi_sampling)[0];

            $countL = DataLapanganKebisingan::where('no_sampel', $no_sample)
                ->orderBy('jenis_durasi_sampling', 'asc')
                ->get();

            $totalL = $countL->count();
            if ($totalL == 0) {
                throw new Exception("Tidak ada data lapangan untuk no sampel {$no_sample}");
            }

            // ==== Hitung Rata-rata ====
            $reratasuhu = round($countL->avg('suhu_udara'), 1);
            $reratakelemb = round($countL->avg('kelembapan_udara'), 1);

            // ==== Ambil Nilai Min dan Max ====
            $total = [];
            foreach ($countL as $row) {
                $decodedVal = json_decode($row->value_kebisingan, true);
                if (is_array($decodedVal)) {
                    $total[] = $decodedVal;
                }
            }

            $nilaiMin = collect($total)->map(fn($t) => min($t))->min();
            $nilaiMax = collect($total)->map(fn($t) => max($t))->max();

            // ==== Tentukan Fungsi Formula Berdasarkan Durasi ====
            $dataParsing = (object) $request->all();
            $dataParsing->total = $total;
            $approvedCount = DataLapanganKebisingan::where('no_sampel', $no_sample)
                ->where('id', '!=', $dataLapangan->id)
                ->where('is_approve', true)
                ->count();

            $function = null;

            if ($jenis_durasi === "24 Jam") {
                if ($approvedCount >= 6) {
                    $function = 'DirectKebisingan24L7';
                }
            } elseif ($jenis_durasi === "8 Jam") {
                if ($approvedCount >= 7) {
                    $function = Formula::where('id_parameter', $param->id)
                        ->where('is_active', true)
                        ->value('function');
                }
            } elseif ($jenis_durasi === "Sesaat") {
                $function = Formula::where('id_parameter', $param->id)
                    ->where('is_active', true)
                    ->value('function');
                $dataParsing->totSesaat = json_decode($dataLapangan->value_kebisingan, true);
            }

            // ==== Jika kuota approve terpenuhi: hitung formula, simpan header & WS ====
            $calculate = null;
            if ($function) {
                $calculate = AnalystFormula::where('function', $function)
                    ->where('data', $dataParsing)
                    ->where('id_parameter', $param->id)
                    ->process();

                if (!is_array($calculate)) {
                    throw new Exception("Formula tidak valid atau belum diimplementasikan");
                }

                $dataHeader = KebisinganHeader::where('no_sampel', $no_sample)
                    ->where('id_parameter', $param->id)
                    ->where('is_active', true)
                    ->first();

                if (!$dataHeader) {
                    $dataHeader = new KebisinganHeader();
                    $dataHeader->created_by = $this->karyawan;
                    $dataHeader->created_at = Carbon::now();
                }

                $dataHeader->no_sampel        = $no_sample;
                $dataHeader->id_parameter     = $param->id;
                $dataHeader->parameter        = $param->nama_lab;
                $dataHeader->min              = $nilaiMin;
                $dataHeader->max              = $nilaiMax;
                $dataHeader->suhu_udara       = $reratasuhu;
                $dataHeader->kelembapan_udara = $reratakelemb;
                $dataHeader->ls               = $calculate['totalLSM'] ?? null;
                $dataHeader->lm               = $calculate['rerataLSM'] ?? null;
                $dataHeader->leq_ls           = $calculate['leqLS'] ?? null;
                $dataHeader->leq_lm           = $calculate['leqLM'] ?? null;
                $dataHeader->leq              = $calculate['jumlah_leq'] ?? null;

                $dataHeader->is_approved      = true;
                $dataHeader->is_active        = true;
                $dataHeader->approved_by      = $this->karyawan;
                $dataHeader->approved_at      = Carbon::now();
                $dataHeader->save();

                $ws = WsValueUdara::where('no_sampel', $no_sample)
                    ->where('id_kebisingan_header', $dataHeader->id)
                    ->where('is_active', true)
                    ->first();

                if (!$ws) {
                    $ws = new WsValueUdara();
                }

                $ws->no_sampel            = $no_sample;
                $ws->id_kebisingan_header = $dataHeader->id;
                $ws->id_po                = $po->id;
                $ws->hasil1               = $calculate['hasil'] ?? null;
                $ws->hasil2               = $calculate['hasil2'] ?? null;
                $ws->satuan               = $calculate['satuan'] ?? null;
                $ws->is_active            = true;
                $ws->save();

                if ($writer->enabled('KEBISINGAN')) {
                    $inputFdl = [
                        'id_fdl' => $countL->pluck('id')->map(fn($id) => (int) $id)->sort()->values()->all(),
                        'jenis_durasi' => $jenis_durasi,
                        'pengukuran' => $countL->map(fn($row) => [
                            'id' => (int) $row->id,
                            'jenis_durasi_sampling' => $row->jenis_durasi_sampling,
                            'suhu_udara' => $row->suhu_udara,
                            'kelembapan_udara' => $row->kelembapan_udara,
                            'value_kebisingan' => json_decode($row->value_kebisingan, true),
                        ])->values()->all(),
                    ];

                    $hasilAnalisa = [
                        'hasil1' => $ws->hasil1,
                        'hasil2' => $ws->hasil2,
                        'satuan' => $ws->satuan,
                        'min' => $dataHeader->min,
                        'max' => $dataHeader->max,
                        'ls' => $dataHeader->ls,
                        'lm' => $dataHeader->lm,
                        'leq' => $dataHeader->leq,
                        'leq_ls' => $dataHeader->leq_ls,
                        'leq_lm' => $dataHeader->leq_lm,
                        'suhu_udara' => $dataHeader->suhu_udara,
                        'kelembapan_udara' => $dataHeader->kelembapan_udara,
                    ];

                    $writer->write(
                        'KEBISINGAN',
                        $po,
                        $param,
                        $inputFdl,
                        $hasilAnalisa,
                        $this->karyawan,
                        [
                            'approved_at' => $dataHeader->approved_at,
                            'legacy_header_type' => $dataHeader->getTable(),
                            'legacy_header_id' => $dataHeader->getKey(),
                            'legacy_ws_value_udara_id' => $ws->getKey(),
                        ]
                    );
                }

                // ------Service lama (HasilAnalisaUdaraService)-----

                // $inputAnalis = [
                //     'jenis_durasi' => $jenis_durasi,
                //     'function' => $function,
                //     'pengukuran' => $countL->map(fn($row) => [
                //         'id' => $row->id,
                //         'jenis_durasi_sampling' => $row->jenis_durasi_sampling,
                //         'suhu_udara' => $row->suhu_udara,
                //         'kelembapan_udara' => $row->kelembapan_udara,
                //         'value_kebisingan' => json_decode($row->value_kebisingan, true),
                //     ])->values()->all(),
                // ];

                // $hasilService->simpan([
                //     'id_order_detail' => $po->id,
                //     'no_sampel' => $po->no_sampel,
                //     'id_parameter' => $param->id,
                //     'nama_parameter' => $param->nama_lab,
                //     'jenis_analisa' => HasilAnalisaUdaraService::JENIS_DIRECT,
                //     'is_personal' => false,
                //     'jenis_pengujian' => 'Kebisingan',
                //     'sumber_analisa' => HasilAnalisaUdaraService::SUMBER_FDL,
                //     'referensi_analisa' => $hasilService->referensiLapangan('data_lapangan_kebisingan', $dataLapangan->id),
                //     'percobaan_ke' => 1,
                //     'no_sampel_lama' => $dataLapangan->no_sampel_lama ?? null,
                //     'input_analis' => $inputAnalis,
                //     'hasil_analisa' => [
                //         'hasil1' => $calculate['hasil'] ?? null,
                //         'hasil2' => $calculate['hasil2'] ?? null,
                //         'satuan' => $calculate['satuan'] ?? null,
                //         'min' => $nilaiMin,
                //         'max' => $nilaiMax,
                //         'suhu_udara' => $reratasuhu,
                //         'kelembapan_udara' => $reratakelemb,
                //         'ls' => $calculate['totalLSM'] ?? null,
                //         'lm' => $calculate['rerataLSM'] ?? null,
                //         'leq_ls' => $calculate['leqLS'] ?? null,
                //         'leq_lm' => $calculate['leqLM'] ?? null,
                //         'leq' => $calculate['jumlah_leq'] ?? null,
                //     ],
                //     'is_approved' => 1,
                //     'approved_atasan_by' => $this->karyawan,
                //     'approved_atasan_at' => $dataLapangan->approved_at,
                //     'created_by' => $this->karyawan,
                // ]);

                // ------Service lama (HasilAnalisaUdaraService)-----
            }

            // ==== Update status Approve ====
            $dataLapangan->update([
                'is_approve' => true,
                'approved_by' => $this->karyawan,
                'approved_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);

            // ==== Kirim Notifikasi ====
            app(NotificationFdlService::class)
                ->sendApproveNotification(
                    "Kebisingan pada Shift ({$dataLapangan->jenis_durasi_sampling})",
                    $dataLapangan->no_sampel,
                    $this->karyawan,
                    $dataLapangan->created_by
                );

            DB::commit();

            return response()->json([
                'status' => "Berhasil Di Approve",
                'message' => "Data Lapangan Kebisingan {$no_sample} berhasil diapprove oleh {$this->karyawan}",
            ], 200);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
            ], 500);
        }
    }


    public function reject(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            DB::beginTransaction();
            try {
                $data = DataLapanganKebisingan::where('id', $request->id)->first();

                $po = OrderDetail::where('no_sampel', $data->no_sampel)
                    ->where('is_active', true)
                    ->first();

                $data->is_approve = false;
                $data->rejected_at = Carbon::now();
                $data->rejected_by = $this->karyawan;
                $data->approved_by = null;
                $data->approved_at = null;
                $data->save();

                if ($po) {
                    $decoded = json_decode($po->parameter, true);
                    $parts = explode(';', is_array($decoded) ? ($decoded[0] ?? '') : '');
                    $parameterValue = $parts[1] ?? null;
                    if ($parameterValue) {
                        $param = Parameter::where('nama_lab', $parameterValue)
                            ->where('id_kategori', 4)
                            ->where('is_active', true)
                            ->first();
                        if ($param) {
                            app(HasilDirectUdaraWriter::class)->reject(
                                'KEBISINGAN',
                                $po,
                                $param,
                                (int) $data->id,
                                $this->karyawan,
                                $request->reason ?? null
                            );
                        }
                    }
                }

                DB::commit();

                return response()->json([
                    'message' => 'Data no sample ' . $data->no_sampel . ' telah di reject'
                ], 201);
            } catch (Exception $e) {
                DB::rollBack();
                return response()->json([
                    'message' => $e->getMessage(),
                    'line' => $e->getLine(),
                ], 500);
            }
        } else {
            return response()->json([
                'message' => 'Gagal Reject'
            ], 401);
        }
    }

    public function delete(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            $data = DataLapanganKebisingan::where('id', $request->id)->first();
            $foto_lokasi = public_path() . '/dokumentasi/sampling/' . $data->foto_lokasi_sampel;
            $foto_kondisi = public_path() . '/dokumentasi/sampling/' . $data->foto_kondisi_sampel;
            $foto_lain = public_path() . '/dokumentasi/sampling/' . $data->foto_lain;
            if (is_file($foto_lokasi)) {
                unlink($foto_lokasi);
            }
            if (is_file($foto_kondisi)) {
                unlink($foto_kondisi);
            }
            if (is_file($foto_lain)) {
                unlink($foto_lain);
            }
            // $data->delete();

            // if($this->pin!=null){
            //     $nama = $this->name;
            //     $txt = "FDL AIR dengan No sample $request->no_sample Telah di Hapus oleh $nama";

            //     $telegram = new Telegram();
            //     $telegram->send($this->pin, $txt);
            // }

            return response()->json([
                'message' => 'Data no sample ' . $request->no_sampel . ' telah di hapus'
            ], 201);
        } else {
            return response()->json([
                'message' => 'Gagal Delete'
            ], 401);
        }
    }

    public function block(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            if ($request->is_blocked == true) {
                $data = DataLapanganKebisingan::where('id', $request->id)->first();
                $data->is_blocked = true;
                $data->blocked_by = $this->karyawan;
                $data->blocked_at = Carbon::now();
                $data->save();
                return response()->json([
                    'message' => 'Data no sample ' . $data->no_sampel . ' telah di block untuk user'
                ], 200);
            } else {
                $data = DataLapanganKebisingan::where('id', $request->id)->first();
                $data->is_blocked = false;
                $data->blocked_by = null;
                $data->blocked_at = null;
                $data->save();
                return response()->json([
                    'message' => 'Data no sample ' . $data->no_sampel . ' telah di unblock untuk user'
                ], 200);
            }
        } else {
            return response()->json([
                'message' => 'Gagal Melakukan Blocked'
            ], 401);
        }
    }

    public function updateNoSampel(Request $request)
    {
        $request->merge([
            'no_sampel_baru' => trim((string) $request->input('no_sampel_baru', '')),
        ]);
        if (isset($request->id) && $request->id != null) {
            DB::beginTransaction();
            try {
                $data = DataLapanganKebisingan::where('no_sampel', $request->no_sampel_lama)->where('no_sampel_lama', null)->get();

                KebisinganHeader::where('no_sampel', $request->no_sampel_lama)
                    ->update(
                        [
                            'no_sampel' => $request->no_sampel_baru,
                            'no_sampel_lama' => $request->no_sampel_lama
                        ]
                    );

                WsValueUdara::where('no_sampel', $request->no_sampel_lama)
                    ->update(
                        [
                            'no_sampel' => $request->no_sampel_baru,
                            'no_sampel_lama' => $request->no_sampel_lama
                        ]
                    );

                foreach ($data as $item) {
                    $item->no_sampel = $request->no_sampel_baru;
                    $item->no_sampel_lama = $request->no_sampel_lama;
                    $item->updated_by = $this->karyawan;
                    $item->updated_at = Carbon::now()->format('Y-m-d H:i:s');
                    $item->save(); // Save for each item
                }
                FdlOrderDetailNoSampelSync::afterRename($request->no_sampel_lama, $request->no_sampel_baru);


                DB::commit();
                return response()->json([
                    'message' => 'Berhasil ubah no sampel ' . $request->no_sampel_lama . ' menjadi ' . $request->no_sampel_baru
                ], 200);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Gagal ubah no sampel ' . $request->no_sampel_lama . ' menjadi ' . $request->no_sampel_baru,
                    'error' => $e->getMessage()
                ], 401);
            }
        } else {
            return response()->json([
                'message' => 'No Sampel tidak boleh kosong'
            ], 401);
        }
    }

    public function detail(Request $request)
    {
        $data = DataLapanganKebisingan::with('detail')->where('id', $request->id)->first();

        $this->resultx = 'get Detail sample lapangan Kebisingan success';

        return response()->json([
            'id' => $data->id,
            'no_sample' => $data->no_sampel,
            'no_order' => $data->detail->no_order,
            'sampler' => $data->created_by,
            'jenis_sampel' => explode('-', $data->detail->kategori_3)[1],
            'id_sub_kategori' => explode('-', $data->detail->kategori_3)[0],
            'jam' => $data->waktu,
            'corp' => $data->detail->nama,
            'keterangan' => $data->keterangan,
            'latitude' => $data->latitude,
            'longitude' => $data->longitude,
            'titik_koordinat' => $data->titik_koordinat,
            'message' => $this->resultx,
            'info_tambahan' => $data->informasi_tambahan,
            'keterangan' => $data->keterangan,
            'sumber_kebisingan' => $data->sumber_kebisingan,
            'jenis_frekuensi_kebisingan' => $data->jenis_frekuensi_kebisingan,
            'jenis_kategori_kebisingan' => $data->jenis_kategori_kebisingan,
            'jenis_durasi_sampling' => $data->jenis_durasi_sampling,
            'suhu_udara' => $data->suhu_udara,
            'kelembapan_udara' => $data->kelembapan_udara,
            'value_kebisingan' => $data->value_kebisingan,
            'foto_lok' => $data->foto_lokasi_sample,
            'foto_lain' => $data->foto_lain,
            'status' => '200'
        ], 200);
    }

    public function rejectData(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            $data = DataLapanganKebisingan::where('id', $request->id)->first();

            $data->is_rejected = true;
            $data->rejected_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->rejected_by = $this->karyawan;
            $data->save();

            app(NotificationFdlService::class)->sendRejectNotification("Kebisingan pada Shift $data->jenis_durasi_sampling", $request->no_sampel, $request->reason, $this->karyawan, $data->created_by);


            try {
                app(\App\Services\RejectFdlService::class)->recordReject(
                    $data,
                    $this->karyawan,
                    $request->reason ?? null,
                    'Fdl Kebisingan'
                );
            } catch (\Exception $e) {
                // Ignore if it fails
            }

            return response()->json([
                'message' => 'Data no sample ' . $data->no_sampel . ' telah di reject'
            ], 201);
        } else {
            return response()->json([
                'message' => 'Gagal Approve'
            ], 401);
        }
    }

    protected function autoBlock()
    {
        $tgl = Carbon::now()->subDays(7);
        $data = DataLapanganKebisingan::where('is_blocked', 0)->where('created_at', '<=', $tgl)->update(['is_blocked' => 1, 'blocked_by' => 'System', 'blocked_at' => Carbon::now()->format('Y-m-d H:i:s')]);
    }

    private function applyApprovalFilter($query, Request $request): void
    {
        if (!$request->filled('approval')) {
            return;
        }

        if ($request->approval === 'approved') {
            $query->where('is_approve', 1);
            return;
        }

        $query->where(function ($sub) {
            $sub->where('is_approve', 0)->orWhereNull('is_approve');
        });
    }
}
