<?php

namespace App\Http\Controllers\api;

use App\Support\FdlOrderDetailNoSampelSync;

use App\Models\DataLapanganMedanLM;
use App\Models\OrderDetail;
use App\Models\MasterSubKategori;
use App\Models\MasterKaryawan;
use App\Models\Parameter;

use App\Models\MedanLmHeader;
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
// use App\Services\HasilAnalisaUdaraService;
use App\Services\HasilDirectUdaraWriter;

class FdlMedanLMController extends Controller
{

    public function tabCounts()
    {
        $base = DataLapanganMedanLM::query();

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

    public function index(Request $request)
    {
        $this->autoBlock();
        $data = DataLapanganMedanLM::with('detail')
            ->orderBy('id', 'desc');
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
            ->filterColumn('detail.nama_perusahaan', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('nama_perusahaan', 'like', '%' . $keyword . '%');
                });
            })
            ->filterColumn('detail.no_order', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('no_order', 'like', '%' . $keyword . '%');
                });
            })
            ->filterColumn('no_sampel', function ($query, $keyword) {
                $query->where('no_sampel', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('no_sampel_lama', function ($query, $keyword) {
                $query->where('no_sampel_lama', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('detail.kategori_3', function ($query, $keyword) {
                $query->whereHas('detail', function ($q) use ($keyword) {
                    $q->where('kategori_3', 'like', '%' . $keyword . '%');
                });
            })
            ->filterColumn('parameter', function ($query, $keyword) {
                $query->where('parameter', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('lokasi', function ($query, $keyword) {
                $query->where('lokasi', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('waktu_pemaparan', function ($query, $keyword) {
                $query->where('waktu_pemaparan', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('waktu_pengukuran', function ($query, $keyword) {
                $query->where('waktu_pengukuran', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('magnet_3', function ($query, $keyword) {
                $query->where('magnet_3', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('magnet_30', function ($query, $keyword) {
                $query->where('magnet_30', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('magnet_100', function ($query, $keyword) {
                $query->where('magnet_100', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('listrik_3', function ($query, $keyword) {
                $query->where('listrik_3', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('listrik_30', function ($query, $keyword) {
                $query->where('listrik_30', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('listrik_100', function ($query, $keyword) {
                $query->where('listrik_100', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('frekuensi_3', function ($query, $keyword) {
                $query->where('frekuensi_3', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('frekuensi_30', function ($query, $keyword) {
                $query->where('frekuensi_30', 'like', '%' . $keyword . '%');
            })
            ->filterColumn('frekuensi_100', function ($query, $keyword) {
                $query->where('frekuensi_100', 'like', '%' . $keyword . '%');
            })
            ->make(true);
    }

    public function updateNoSampel(Request $request)
    {
        $request->merge([
            'no_sampel_baru' => trim((string) $request->input('no_sampel_baru', '')),
        ]);
        if (isset($request->id) && $request->id != null) {
            DB::beginTransaction();
            try {
                $data = DataLapanganMedanLM::where('id', $request->id)->first();

                MedanLmHeader::where('no_sampel', $request->no_sampel_lama)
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

                $data->no_sampel = $request->no_sampel_baru;
                $data->no_sampel_lama = $request->no_sampel_lama;
                $data->updated_by = $this->karyawan;
                $data->updated_at = Carbon::now();
                $data->save();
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

    public function approve(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = DataLapanganMedanLM::where('id', $request->id)->first();
            if (!$data) {
                DB::rollBack();
                return response()->json(['message' => 'Data lapangan tidak ditemukan'], 404);
            }

            $no_sample = $data->no_sampel;
            $po = OrderDetail::where('no_sampel', $no_sample)->where('is_active', true)->first();
            if (!$po) {
                DB::rollBack();
                return response()->json(['message' => 'OrderDetail tidak ditemukan'], 404);
            }

            $writer = app(HasilDirectUdaraWriter::class);
            $writer->lockOrder('MEDAN_LM', $po);

            // Cek di Tabel Parameter
            $parameter = Parameter::where('nama_lab', $data->parameter)->where('id_kategori', 4)->where('is_active', true)->first()
                ?? Parameter::where('nama_lab', $data->parameter)->first();
            if (!$parameter) {
                DB::rollBack();
                return response()->json(['message' => 'Parameter tidak ditemukan'], 404);
            }

            $formula = Formula::where('id_parameter', $parameter->id)->where('is_active', true)->first();
            if (!$formula) {
                DB::rollBack();
                return response()->json(['message' => 'Formula tidak ditemukan untuk parameter : ' . $parameter->nama_lab], 404);
            }

            $function = $formula->function;
            $data_parsing = $request->all();
            $data_parsing = (object) $data_parsing;
            $data_parsing->data_lapangan = collect($data)->toArray();
            $hasil = AnalystFormula::where('function', $function)
                ->where('data', $data_parsing)
                ->where('id_parameter', $parameter->id)
                ->process();

            $approvedAt = Carbon::now()->format('Y-m-d H:i:s');

            $headuv = MedanLmHeader::where('no_sampel', $no_sample)
                ->where('parameter', $data->parameter)
                ->where('is_active', true)
                ->first();

            if (empty($headuv)) {
                $headuv = new MedanLmHeader;
            }

            $headuv->no_sampel = $no_sample;
            $headuv->id_parameter = $parameter->id;
            $headuv->parameter = $parameter->nama_lab;
            $headuv->is_approve = true;
            // $headuv->lhps = true;
            $headuv->approved_by = $this->karyawan;
            $headuv->approved_at = $approvedAt;
            $headuv->created_by = $this->karyawan;
            $headuv->created_at = $approvedAt;
            $headuv->save();

            $ws = WsValueUdara::where('no_sampel', $no_sample)
                ->where('id_medan_lm_header', $headuv->id)
                ->where('is_active', true)
                ->first();
            if (empty($ws)) {
                $ws = new WsValueUdara;
            }

            $ws->id_medan_lm_header = $headuv->id;
            $ws->no_sampel = $no_sample;
            $ws->id_po = $po->id;
            $ws->hasil1 = isset($hasil['hasilWs']) ? json_encode($hasil['hasilWs']) : null;
            $ws->hasil_asli = isset($hasil['hasil_asli']) ? json_encode($hasil['hasil_asli']) : null;
            if ($parameter->nama_lab == 'Power Density' || $parameter->nama_lab == 'Gelombang Elektro') {
                // $ws->hasil1 = $hasil['hasil_mwatt'];
                $ws->hasil1 = isset($hasil['hasilWs']) ? json_encode($hasil['hasilWs']) : null;
                $ws->satuan = 'mWatt/Cm²';
                $ws->nab_medan_listrik = $hasil['nab']['nab_medan_listrik'] ?? null;
                $ws->nab_medan_magnet = $hasil['nab']['nab_medan_magnet'] ?? null;
                $ws->nab_power_density = $hasil['nab']['nab_power_density'] ?? null;
            }

            $wsSchema = $ws->getConnection()->getSchemaBuilder();
            foreach (['hasil24', 'hasil25', 'hasil26', 'frekuensi'] as $col) {
                if ($wsSchema->hasColumn($ws->getTable(), $col)) {
                    $ws->$col = $hasil[$col] ?? null;
                }
            }
            $ws->save();

            $data->is_approve = true;
            $data->approved_by = $this->karyawan;
            $data->approved_at = $approvedAt;
            $data->rejected_at = null;
            $data->rejected_by = null;
            $data->save();

            if ($writer->enabled('MEDAN_LM')) {
                $inputFdl = [
                    'id_fdl' => [(int) $data->id],
                    'parameter' => $data->parameter,
                    'magnet_3' => json_decode($data->magnet_3, true),
                    'magnet_30' => json_decode($data->magnet_30, true),
                    'magnet_100' => json_decode($data->magnet_100, true),
                    'listrik_3' => json_decode($data->listrik_3, true),
                    'listrik_30' => json_decode($data->listrik_30, true),
                    'listrik_100' => json_decode($data->listrik_100, true),
                    'frekuensi_3' => json_decode($data->frekuensi_3, true),
                    'frekuensi_30' => json_decode($data->frekuensi_30, true),
                    'frekuensi_100' => json_decode($data->frekuensi_100, true),
                    'waktu_pemaparan' => $data->waktu_pemaparan,
                ];

                $hasilAnalisa = [
                    'hasil1' => $hasil['hasilWs'] ?? null,
                    'hasil_asli' => $hasil['hasil_asli'] ?? null,
                    'hasil24' => $hasil['hasil24'] ?? null,
                    'hasil25' => $hasil['hasil25'] ?? null,
                    'hasil26' => $hasil['hasil26'] ?? null,
                    'frekuensi' => $hasil['frekuensi'] ?? null,
                    'satuan' => $hasil['satuan'] ?? null,
                ];

                if ($parameter->nama_lab == 'Power Density' || $parameter->nama_lab == 'Gelombang Elektro') {
                    $hasilAnalisa['satuan'] = 'mWatt/Cm²';
                    $hasilAnalisa['nab_medan_listrik'] = $hasil['nab']['nab_medan_listrik'] ?? null;
                    $hasilAnalisa['nab_medan_magnet'] = $hasil['nab']['nab_medan_magnet'] ?? null;
                    $hasilAnalisa['nab_power_density'] = $hasil['nab']['nab_power_density'] ?? null;
                }

                $writer->write('MEDAN_LM', $po, $parameter, $inputFdl, $hasilAnalisa, $this->karyawan, [
                    'approved_at' => $approvedAt,
                    'legacy_header_type' => $headuv->getTable(),
                    'legacy_header_id' => $headuv->getKey(),
                    'legacy_ws_value_udara_id' => $ws->getKey(),
                ]);
            }

            // app(NotificationFdlService::class)->sendApproveNotification('Medan Listrik & Magnet', $data->no_sampel, $this->karyawan, $data->created_by);

            DB::commit();
            return response()->json([
                'message' => "FDL MEDAN Listrik & Magnet, No Sampel : $no_sample berhasil di Approve oleh : $this->karyawan",
                'cat' => 1
            ], 200);
        } catch (\Throwable $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    public function reject(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            DB::beginTransaction();
            try {
                $data = DataLapanganMedanLM::where('id', $request->id)->first();
                if (!$data) {
                    DB::rollBack();
                    return response()->json(['message' => 'Data lapangan tidak ditemukan'], 404);
                }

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
                    $parameter = Parameter::where('nama_lab', $data->parameter)->where('id_kategori', 4)->where('is_active', true)->first()
                        ?? Parameter::where('nama_lab', $data->parameter)->first();

                    if ($parameter) {
                        app(HasilDirectUdaraWriter::class)->reject(
                            'MEDAN_LM',
                            $po,
                            $parameter,
                            (int) $data->id,
                            $this->karyawan,
                            $request->reason ?? null
                        );
                    }
                }

                DB::commit();

                return response()->json([
                    'message' => 'Data has ben Reject',
                    'master_kategori' => 1
                ], 201);
            } catch (\Throwable $e) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Gagal Reject',
                    'error' => $e->getMessage()
                ], 401);
            }
        } else {
            return response()->json([
                'message' => 'Gagal Approve'
            ], 401);
        }
    }

    public function delete(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            $data = DataLapanganMedanLM::where('id', $request->id)->first();
            $no_sample = $data->no_sampel;
            $foto_lokasi = public_path() . '/dokumentasi/sampling/' . $data->foto_lokasi_sampel;
            $foto_lain = public_path() . '/dokumentasi/sampling/' . $data->foto_lain;
            if (is_file($foto_lokasi)) {
                unlink($foto_lokasi);
            }
            if (is_file($foto_lain)) {
                unlink($foto_lain);
            }
            $data->delete();

            // if($this->pin!=null){
            //     $nama = $this->name;
            //     $txt = "FDL AIR dengan No sample $no_sample Telah di Hapus oleh $nama";

            //     $telegram = new Telegram();
            //     $telegram->send($this->pin, $txt);
            // }

            return response()->json([
                'message' => 'Data has ben Delete',
                'master_kategori' => 1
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
                $data = DataLapanganMedanLM::where('id', $request->id)->first();
                $data->is_blocked = false;
                $data->blocked_by = null;
                $data->blocked_at = null;
                $data->save();
                return response()->json([
                    'message' => 'Data has ben Unblocked for user',
                    'master_kategori' => 1
                ], 200);
            } else {
                $data = DataLapanganMedanLM::where('id', $request->id)->first();
                $data->is_blocked = true;
                $data->blocked_by = $this->karyawan;
                $data->blocked_at = Carbon::now();
                $data->save();
                return response()->json([
                    'message' => 'Data has ben Blocked for user',
                    'master_kategori' => 1
                ], 200);
            }
        } else {
            return response()->json([
                'message' => 'Gagal Melakukan Blocked'
            ], 401);
        }
    }

    public function detail(Request $request)
    {
        $data = DataLapanganMedanLM::with('detail')->where('id', $request->id)->first();

        $this->resultx = 'get Detail FDL MEDAN LM PERSONAL success';

        return response()->json([
            'id' => $data->id,
            'no_sampel' => $data->no_sampel,
            'no_order' => $data->detail->no_order,
            'sub_kategori' => explode('-', $data->detail->kategori_3)[1],
            'id_sub_kategori' => explode('-', $data->detail->kategori_3)[0],
            'sampler' => $data->created_by,
            'nama_perusahaan' => $data->detail->nama_perusahaan,
            'keterangan' => $data->keterangan,
            'keterangan_2' => $data->keterangan_2,
            'latitude' => $data->latitude,
            'longitude' => $data->longitude,
            'lokasi' => $data->lokasi,
            'parameter' => $data->parameter,
            'aktivitas_pekerja' => $data->aktivitas_pekerja,
            'sumber_radiasi' => $data->sumber_radiasi,
            'waktu_pemaparan' => $data->waktu_pemaparan,
            'waktu_pengukuran' => $data->waktu_pengukuran,
            'magnet_3' => $data->magnet_3,
            'magnet_30' => $data->magnet_30,
            'magnet_100' => $data->magnet_100,
            'listrik_3' => $data->listrik_3,
            'listrik_30' => $data->listrik_30,
            'listrik_100' => $data->listrik_100,
            'frekuensi_3' => $data->frekuensi_3,
            'frekuensi_30' => $data->frekuensi_30,
            'frekuensi_100' => $data->frekuensi_100,
            'frekuensi_alat' => $data->frekuensi_alat,
            'koordinat' => $data->titik_koordinat,
            'foto_lokasi' => $data->foto_lokasi_sampel,
            'foto_lain' => $data->foto_lain,
            'status' => '200'
        ], 200);
    }

    protected function autoBlock()
    {
        $tgl = Carbon::now()->subDays(7);
        $data = DataLapanganMedanLM::where('is_blocked', 0)->where('created_at', '<=', $tgl)->update(['is_blocked' => 1, 'blocked_by' => 'System', 'blocked_at' => Carbon::now()->format('Y-m-d H:i:s')]);
    }

    public function rejectData(Request $request)
    {
        if (isset($request->id) && $request->id != null) {
            $data = DataLapanganMedanLM::where('id', $request->id)->first();

            $data->is_rejected = true;
            $data->rejected_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->rejected_by = $this->karyawan;
            $data->save();

            app(NotificationFdlService::class)->sendRejectNotification("Medan Listrik & Magnetik", $request->no_sampel, $request->reason, $this->karyawan, $data->created_by);


            try {
                app(\App\Services\RejectFdlService::class)->recordReject(
                    $data,
                    $this->karyawan,
                    $request->reason ?? null,
                    'Fdl Medan L M'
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
