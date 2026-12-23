<?php

namespace App\Http\Controllers\api;

use App\Helpers\HelperSatuan;
use App\Models\HistoryAppReject;
use App\Models\MasterBakumutu;
use App\Models\LhpsMedanLMDetail;
use App\Models\LhpsMedanLMHeader;
use App\Models\OrderDetail;
use App\Models\WsValueUdara;

use App\Models\MedanLmHeader;
use App\Models\Subkontrak;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\LhpsKebisinganDetail;
use App\Models\LhpsKebisinganHeader;
use App\Models\ParameterFdl;
use App\Models\TqcApproval;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class TqcMedanMagnetController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        $jenis = '';
        if ($request) {
            $jenis = strtolower(trim((string) ($request->jenis ?? $request->menu_scope ?? '')));
        }
        if ($jenis === 'gelombang' || $jenis === 'gelombang_mikro') {
            return TqcApproval::MENU_GELOMBANG_MIKRO;
        }
        return TqcApproval::MENU_MEDAN_MAGNET;
    }


    public function detail(Request $request)
    {
        try {

            if ($request->kategori == 11 || $request->kategori == 27) {
                $medanlmData = MedanLmHeader::with(['ws_udara'])
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')
                    ->addSelect(DB::raw("'medanlm' as data_type"))
                    ->get();

                $subkontrak = Subkontrak::with(['ws_value_linkungan'])
                    ->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'is_active')
                    ->addSelect(DB::raw("'subkontrak' as data_type"))
                    ->get();

                $combinedData = $medanlmData->merge($subkontrak);
                
                $processedData = $combinedData->map(function ($item) {
                    $item->source = $item->data_type === 'medanlm' ? 'Medan LM' : 'Subkontrak';
                    if ($item->source == 'Medan LM' && $item->ws_udara) {
                        $item->ws_udara->hasil1 = json_decode($item->ws_udara->hasil1);
                        $item->ws_udara->hasil24 = $item->ws_udara->hasil24;
                        $item->ws_udara->hasil25 = $item->ws_udara->hasil25;
                        $item->ws_udara->hasil26 = $item->ws_udara->hasil26;
                        $item->ws_udara->frekuensi = $item->ws_udara->frekuensi;
                    } 
                    return $item;
                });

                return Datatables::of($processedData)->make(true);
            }
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    public function detailLapangan(Request $request)
    {
        $data = \App\Models\DataLapanganMedanLM::where('no_sampel', $request->no_sampel)->first();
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

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            $idRegulasi = null;
            if (!empty($orderDetail->regulasi)) {
                $regulasiList = json_decode($orderDetail->regulasi, true);
                if (is_array($regulasiList) && !empty($regulasiList[0])) {
                    $idRegulasi = explode('-', (string) $regulasiList[0], 2)[0] ?? null;
                }
            }

            $lhpsMedanLmHeader = LhpsMedanLMHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
            $lhpsMedanLmDetail = LhpsMedanLMDetail::where('lokasi_keterangan', $orderDetail->keterangan_1)
                ->pluck('hasil')
                ->toArray();

            $wsAll     = WsValueUdara::where('no_sampel', $orderDetail->no_sampel)->orderByDesc('id')->get();
            $headerAll = MedanLmHeader::where('no_sampel', $orderDetail->no_sampel)->get();

            foreach ($headerAll as $header) {
                $ws = $wsAll->where('id_medan_lm_header', $header->id)->first();
                $hasil1 = $ws ? (json_decode($ws->hasil1 ?? '{}', true) ?: []) : [];
                $hasil24 = $ws->hasil24 ?? null;
                $hasil25 = $ws->hasil25 ?? null;
                $hasil26 = $ws->hasil26 ?? null;

                $satuanRegulasi = null;
                if ($idRegulasi && $header->parameter) {
                    $bakumutu = MasterBakumutu::where('id_regulasi', $idRegulasi)
                        ->where('parameter', $header->parameter)
                        ->where('is_active', 1)
                        ->first();
                    $satuanRegulasi = $bakumutu->satuan ?? null;
                }

                $nilai = null;
                $rata_listrik = null;
                $rata_magnet = null;

                if ($header->parameter === 'Power Density' || $header->parameter === 'Gelombang Elektro') {
                    $hasil24Decoded = is_array($hasil24) ? $hasil24 : (is_string($hasil24) ? json_decode($hasil24, true) : null);
                    $hasil24Decoded = is_array($hasil24Decoded) ? $hasil24Decoded : [];
                    $nilai = $hasil24Decoded['hasil_mwatt'] ?? $hasil1['hasil_mwatt'] ?? null;
                    $rata_listrik = $hasil24Decoded['rata_listrik'] ?? $hasil1['rata_listrik'] ?? null;
                    $rata_magnet = HelperSatuan::resolveWsHasilBySatuan($ws, $satuanRegulasi)
                        ?? $hasil1['rata_magnet'] ?? $hasil1['medan_magnet'] ?? null;
                } elseif (in_array($header->parameter, ['Medan Magnet', 'Medan Magnet Statis', 'Medan Magnit Statis', 'Kekuatan Medan Magnet'], true)) {
                    $nilai = HelperSatuan::resolveWsHasilBySatuan($ws, $satuanRegulasi)
                        ?? $hasil1['medan_magnet'] ?? $hasil1['rata_magnet'] ?? $hasil1['medan_magnet_am'] ?? null;
                } elseif ($header->parameter === 'Medan Listrik') {
                    $hasil24Decoded = is_array($hasil24) ? $hasil24 : (is_string($hasil24) ? json_decode($hasil24, true) : null);
                    $hasil24Decoded = is_array($hasil24Decoded) ? $hasil24Decoded : [];
                    $nilai = $hasil24Decoded['rata_listrik'] ?? $hasil24Decoded['medan_listrik'] ?? $hasil1['rata_listrik'] ?? $hasil1['medan_listrik'] ?? null;
                }

                $data[] = [
                    'no_sampel'         => $orderDetail->no_sampel,
                    'titik'             => $orderDetail->keterangan_1,
                    'history'           => $lhpsMedanLmDetail,
                    'parameter'         => $header->parameter,
                    'nilai'             => $nilai,
                    'rata_listrik'      => $rata_listrik ?? null,
                    'rata_magnet'       => $rata_magnet ?? null,
                    'nab'               => optional($ws)->nab,
                    'nab_power_density' => optional($ws)->nab_power_density,
                    'nab_medan_listrik' => optional($ws)->nab_medan_listrik,
                    'nab_medan_magnet'  => optional($ws)->nab_medan_magnet,
                    'analyst'           => optional($lhpsMedanLmHeader)->created_by,
                    'approved_by'       => optional($lhpsMedanLmHeader)->approved_by,
                ];
            }
        }

        return response()->json([
            'data'    => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }


}