<?php

namespace App\Http\Controllers\api;

use App\Models\HistoryAppReject;
use App\Models\LhpsSinarUVDetail;
use App\Models\LhpsSinarUVHeader;
use App\Models\OrderDetail;
use App\Models\DataLapanganSinarUV;

use App\Models\SinarUVHeader;
use App\Models\Subkontrak;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\LhpsKebisinganDetail;
use App\Models\LhpsKebisinganHeader;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use App\Models\MasterBakumutu;
use App\Helpers\HelperSatuan;
use App\Models\MdlUdara;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class TqcSinarUvController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_SINAR_UV;
    }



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
            }
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'line' => $th->getLine()
            ], 401);
        }
    }

    public function detailLapangan(Request $request)
    {
        $data = \App\Models\DataLapanganSinarUV::where('no_sampel', $request->no_sampel)->first();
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

    // public function getTrend(Request $request)
    // {
    //     $orderDetails = OrderDetail::where('cfr', $request->cfr)
    //         ->where('status', 1)
    //         ->where('is_active', 1)
    //         ->get();

    //     $lhpsSinarUvHeader = LhpsSinarUVHeader::where('no_lhp', $request->cfr)->first();

    //     $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {
    //         if ($hasilUji && $hasilUji !== "-" && !str_contains($hasilUji, '<')) {
    //             $colToSearch = "hasil" . ($index ?: 1);
    //             $mdlUdara = $mdlUdara->where('parameter_id', $parameterId)->whereNotNull($colToSearch)->first();
    //             if ($mdlUdara && (float) $mdlUdara->$colToSearch > (float) $hasilUji) {
    //                 $hasilUji = "<" . $mdlUdara->$colToSearch;
    //             }
    //         }

    //         return $hasilUji;
    //     };
    //     $data = [];
    //     foreach ($orderDetails as $orderDetail) {
    //         $lhpsSinarUvHeader = LhpsSinarUVHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
    //         $lhpsSinarUvDetail = LhpsSinarUVDetail::where('keterangan', $orderDetail->keterangan_1)
    //             ->select('mata', 'siku','betis')->get()
    //             ->toArray();

    //         $header = SinarUVHeader::where('no_sampel', $orderDetail->no_sampel)->first();
    //         $lapangan = DataLapanganSinarUV::where('no_sampel', $orderDetail->no_sampel)->first();
    //         $hasil = WsValueUdara::where('no_sampel', $orderDetail->no_sampel)
    //             ->orderByDesc('id')
    //             ->first();


    //         $data[] = [
    //             'no_sampel' => $orderDetail->no_sampel,
    //             'waktu_pemaparan' => $lapangan->waktu_pemaparan ?? null,
    //             'nab' => $hasil->nab ?? null,
    //             'titik' => $orderDetail->keterangan_1,
    //             'history' => $lhpsSinarUvDetail,
    //             'mata' => $hasil->hasil1 ?? null,
    //             'siku' => $hasil->hasil2 ?? null,
    //             'betis' => $hasil->hasil3 ?? null,
    //             'analyst' => optional($lhpsSinarUvHeader)->created_by ?? $header->created_by,
    //             'approved_by' => optional($lhpsSinarUvHeader)->approved_by ?? $header->approved_by
    //         ];
    //     }

    //     return response()->json([
    //         'data' => $data,
    //         'message' => 'Data retrieved successfully',
    //     ], 200);
    // }

    public function getTrend(Request $request)
    {
        $orderDetails = OrderDetail::where('cfr', $request->cfr)
            ->where('status', 1)
            ->where('is_active', 1)
            ->get();


        // Ambil semua parameter_id dari order details yang ada
        $parameterIds = $orderDetails->map(function ($orderDetail) {
            $parameters = json_decode(html_entity_decode($orderDetail->parameter), true);
            $parameterArray = is_array($parameters) ? array_map('trim', explode(';', $parameters[0])) : [];
            return isset($parameterArray[0]) ? $parameterArray[0] : null;
        })->filter()->unique();

        // Load mdlUdara seperti di detail()
        $mdlUdara = MdlUdara::whereIn('parameter_id', $parameterIds)->get();

        $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {
            if ($hasilUji && $hasilUji !== "-" && !str_contains($hasilUji, '<')) {
                $colToSearch = "hasil" . ($index ?: 1);
                $found = $mdlUdara->where('parameter_id', $parameterId)
                    ->whereNotNull($colToSearch)
                    ->first();
                if ($found && (float) $found->$colToSearch > (float) $hasilUji) {
                    $hasilUji = "<" . $found->$colToSearch;
                }
            }
            return $hasilUji;
        };

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $lhpsSinarUvHeader = LhpsSinarUVHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
            $lhpsSinarUvDetail = LhpsSinarUVDetail::where('keterangan', $orderDetail->keterangan_1)
                ->select('mata', 'siku', 'betis')->get()
                ->toArray();

            $header = SinarUVHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $lapangan = DataLapanganSinarUV::where('no_sampel', $orderDetail->no_sampel)->first();
            $hasil = WsValueUdara::where('no_sampel', $orderDetail->no_sampel)
                ->orderByDesc('id')
                ->first();

            $parameterId = $header->id_parameter;

            $data[] = [
                'no_sampel'        => $orderDetail->no_sampel,
                'waktu_pemaparan'  => $lapangan->waktu_pemaparan ?? null,
                'nab'              => $hasil->nab ?? null,
                'titik'            => $orderDetail->keterangan_1,
                'history'          => $lhpsSinarUvDetail,
                'mata'             => $getHasilUji(1, $parameterId, $hasil->hasil1 ?? null),
                'siku'             => $getHasilUji(2, $parameterId, $hasil->hasil2 ?? null),
                'betis'            => $getHasilUji(3, $parameterId, $hasil->hasil3 ?? null),
                'analyst'          => optional($lhpsSinarUvHeader)->created_by ?? $header->created_by,
                'approved_by'      => optional($lhpsSinarUvHeader)->approved_by ?? $header->approved_by,
            ];
        }

        return response()->json([
            'data'    => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }


}