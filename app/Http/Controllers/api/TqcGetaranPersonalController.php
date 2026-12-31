<?php

namespace App\Http\Controllers\api;

use App\Models\HistoryAppReject;
use App\Models\LhpsGetaranDetail;
use App\Models\LhpsGetaranHeader;

use App\Models\OrderDetail;
use App\Models\DetailLingkunganHidup;
use App\Models\DataLapanganIklimPanas;
use App\Models\DataLapanganIklimDingin;
use App\Models\DetailLingkunganKerja;
use App\Models\DataLapanganKebisingan;
use App\Models\DataLapanganGetaran;
use App\Models\DataLapanganGetaranPersonal;
use App\Models\DataLapanganCahaya;

use App\Models\IklimHeader;
use App\Models\GetaranHeader;
use App\Models\PsikologiHeader;
use App\Models\KebisinganHeader;
use App\Models\PencahayaanHeader;
use App\Models\LingkunganHeader;
use App\Models\DirectLainHeader;
use App\Models\Subkontrak;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;
use App\Services\WsFinalSnapshotReader;

class TqcGetaranPersonalController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_GETARAN_PERSONAL;
    }


    // public function rejectData(Request $request)
    // {
    //     DB::beginTransaction();
    //     try {
    //         $data = OrderDetail::where('id', $request->id)->first();
    //         if ($data) {
    //             $data->status = 0;
    //             $data->save();
    //             DB::commit();
    //             return response()->json([
    //                 'status' => 'success',
    //                 'message' => 'Data tqc no sample ' . $data->no_sampel . ' berhasil direject'
    //             ]);
    //         }
    //     } catch (\Throwable $th) {
    //         DB::rollBack();
    //         return response()->json([
    //             'status' => 'error',
    //             'message' => 'Terjadi kesalahan ' . $th->getMessage()
    //         ]);
    //     }
    // }

    public function detail(Request $request)
    {
        try {

            if ($request->kategori == 11 || $request->kategori == 27) {

                $lingkunganData = LingkunganHeader::with('ws_value_linkungan')
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approved', 1)
                    ->where('status', 0)
                    ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                    ->addSelect(DB::raw("'lingkungan' as data_type"))
                    ->get();

                $directData = DirectLainHeader::with(['ws_udara'])
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                    ->addSelect(DB::raw("'direct' as data_type"))
                    ->get();

                $subkontrak = Subkontrak::with(['ws_value_linkungan'])
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'is_active')
                    ->addSelect(DB::raw("'subkontrak' as data_type"))
                    ->get();



                $combinedData = $lingkunganData->merge($directData)->merge($subkontrak);

                $processedData = $combinedData->map(function ($item) {
                    $item->source = $item->data_type === 'lingkungan' ? 'Lingkungan' : ($item->data_type === 'direct' ? 'Direct Lain' : 'Subkontrak');
                    return $item;
                });

                return Datatables::of($processedData)->make(true);
            } else if ($request->kategori == 23 || $request->kategori == 24 || $request->kategori == 25 || $request->kategori == 26) {
                $data = KebisinganHeader::with(['ws_udara'])->where('no_sampel', $request->no_sampel)
                    ->where('is_approved', 1)
                    ->where('status', 0);

                return Datatables::of($data)->make(true);
            } else if ($request->kategori == 28) {
                $data = PencahayaanHeader::with(['data_lapangan', 'ws_udara'])
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approved', 1)
                    ->where('status', 0);

                return Datatables::of($data)->make(true);
            } else if ($request->kategori == 21) {
                $data = IklimHeader::with(['iklim_panas', 'iklim_dingin', 'ws_udara'])->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->where('status', 0);

                return Datatables::of($data)->make(true);
            } else if ($request->kategori == 17 || $request->kategori == 19 || $request->kategori == 20 || $request->kategori == 14 || $request->kategori == 15 || $request->kategori == 18 || $request->kategori == 13 || $request->kategori == 16) {

                $data = GetaranHeader::with(['lapangan_getaran', 'lapangan_getaran_personal', 'ws_udara'])->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->where('status', 0);

                return Datatables::of($data)->make(true);
            }
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }



    public function detailLapangan(Request $request)
    {
        $data = DataLapanganGetaranPersonal::where('no_sampel', $request->no_sampel)->first();
        if ($data) {
            return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
        }

        if ($request->kategori == 11) {
            try {
                $data = DetailLingkunganHidup::where('no_sampel', $request->no_sampel)->first();
                if ($data) {
                    return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } else if ($request->kategori == 27) {
            try {
                $data = DetailLingkunganKerja::where('no_sampel', $request->no_sampel)->first();
                if ($data) {
                    return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } else if ($request->kategori == 23 || $request->kategori == 24 || $request->kategori == 25 || $request->kategori == 26) {
            try {
                $data = DataLapanganKebisingan::where('no_sampel', $request->no_sampel)->first();
                if ($data) {
                    return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } else if ($request->kategori == 28) {
            try {
                $data = DataLapanganCahaya::where('no_sampel', $request->no_sampel)->first();
                if ($data) {
                    return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } else if ($request->kategori == 21) {
            try {
                $data = IklimHeader::where('no_sampel', $request->no_sampel)->where('parameter', 'like', '%ISBB%')
                    ->first();

                if ($data) {
                    $data2 = DataLapanganIklimPanas::where('no_sampel', $request->no_sampel)->first();
                    if ($data2) {

                        return response()->json(['data' => $data2, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                    }
                } else {
                    $data2 = DataLapanganIklimDingin::where('no_sampel', $request->no_sampel)->first();
                    if ($data2) {

                        return response()->json(['data' => $data2, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                    }
                }
            } catch (\Exception $ex) {
                dd($ex);
            }
        } else if ($request->kategori == 17 || $request->kategori == 19 || $request->kategori == 20 || $request->kategori == 14 || $request->kategori == 15 || $request->kategori == 18 || $request->kategori == 13 || $request->kategori == 16) {
            $detailOrder = OrderDetail::where('no_sampel', $request->no_sampel)->where('is_active', 1)->first();
            if (str_contains($detailOrder->parameter, 'Getaran (LK) TL') || str_contains($detailOrder->parameter, "Getaran (LK) ST")) {
                try {
                    $data = DataLapanganGetaranPersonal::where('no_sampel', $request->no_sampel)->first();

                    if ($data) {
                        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                    }
                } catch (\Exception $ex) {
                    dd($ex);
                }
            } else {
                try {
                    $data = DataLapanganGetaran::where('no_sampel', $request->no_sampel)->first();

                    if ($data) {
                        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
                    }
                } catch (\Exception $ex) {
                    dd($ex);
                }
            }
        } else {
            $data = [];
        }
    }

    public function getTrend(Request $request)
    {
        $orderDetails = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 1)
            ->where('is_active', 1)
            ->get();

        $reader = app(WsFinalSnapshotReader::class)->forLhp($request->cfr);

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $header = GetaranHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $lhpsGetaranHeader = LhpsGetaranHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
            $lhpsGetaranDetail = LhpsGetaranDetail::where('keterangan', $orderDetail->keterangan_1)
                ->pluck('hasil')
                ->toArray();

            $parameters = json_decode(html_entity_decode($orderDetail->parameter), true);
            $parameterArray = is_array($parameters) && isset($parameters[0]) ? array_map('trim', explode(';', $parameters[0])) : [];
            $idParameter = isset($parameterArray[0]) ? (int) $parameterArray[0] : 0;
            $namaLab = $parameterArray[1] ?? '';

            $result = $reader->read(
                $orderDetail,
                $idParameter,
                $namaLab,
                ['GETARAN_PERSONAL']
            );

            $hasil = null;

            if ($result['status'] === 'snapshot') {
                $hasilEfektif = $result['hasil_efektif'];
                $hasil = $hasilEfektif['hasil1'] ?? $result['hasil'];
                if (is_string($hasil)) {
                    $decoded = json_decode($hasil, true);
                    $hasil = is_array($decoded) ? $decoded : $hasil;
                }
            } elseif ($result['status'] === 'legacy') {
                $hasil = $this->hasilGetaranLegacy($orderDetail, $idParameter, $namaLab);
                if (is_string($hasil)) {
                    $decoded = json_decode($hasil, true);
                    $hasil = is_array($decoded) ? $decoded : $hasil;
                }
            } else {
                $hasil = null;
            }

            $data[] = [
                'no_sampel' => $orderDetail->no_sampel,
                'titik' => $orderDetail->keterangan_1,
                'history' => $lhpsGetaranDetail,
                'hasil' => $hasil,
                'analyst' => optional($header)->created_by,
                'approved_by' => optional($header)->approved_by
            ];
        }

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    private function hasilGetaranLegacy(OrderDetail $order, int $idParameter, string $namaLab)
    {
        // Ambil semua hasil Getaran aktif untuk nomor sampel ini
        $candidates = WsValueUdara::where('no_sampel', $order->no_sampel)
            ->where('is_active', 1)
            ->whereNotNull('id_getaran_header')
            ->with('getaran')
            ->get();

        $matches = [];
        foreach ($candidates as $ws) {
            // Header Getaran yang terhubung ke baris hasil ini.
            $header = $ws->getaran;

            if (
                // Header tidak ada, atau nomor sampelnya beda dari order yang sedang dibuka.
                !$header || $header->no_sampel !== $order->no_sampel
                // Header sudah tidak aktif.
                || (int) ($header->is_active ?? 1) !== 1
                // Header terikat ke order detail lain.
                || (int) ($header->id_order_detail ?? $order->id) !== (int) $order->id
                // Nomor order header beda.
                || ($header->no_order ?? $order->no_order) !== $order->no_order
                // Header punya ID parameter, tetapi ID-nya bukan parameter yang sedang dicari.
                || ($header->id_parameter && (int) $header->id_parameter !== $idParameter)
                // Header punya nama parameter, tetapi namanya bukan parameter yang sedang dicari.
                || ($header->parameter && trim($header->parameter) !== $namaLab)
                // Header tidak punya ID parameter dan tidak punya nama parameter, jadi tidak bisa dipastikan miliknya siapa.
                || (!$header->id_parameter && !$header->parameter)
            ) {
                continue;
            }

            if (
                // Data lama tidak menyimpan id_order_detail dan no_order.
                !$header->id_order_detail && !$header->no_order
                && OrderDetail::where('no_sampel', $order->no_sampel)->where('id', '<>', $order->id)->exists()
            ) {
                continue;
            }

            // Jika baris ini cocok dengan order dan parameter yang sedang dibuka.
            $matches[] = $ws;
        }

        // Harus tepat satu pasangan.
        if (count($matches) !== 1) {
            throw new \Exception("Pasangan historis WS Final {$order->no_sampel} / {$namaLab} tidak unik atau tidak ditemukan.");
        }

        $hasil = $matches[0]->hasil1;
        // Nilai 0 tetap dipakai. Hanya hasil yang benar-benar kosong yang ditolak.
        if ($hasil === null || $hasil === '') {
            throw new \Exception("Hasil WS Final {$order->no_sampel} / {$namaLab} kosong.");
        }

        return $hasil;
    }
}
