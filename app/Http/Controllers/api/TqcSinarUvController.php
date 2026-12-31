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
use App\Services\WsFinalSnapshotReader;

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

        $reader = app(WsFinalSnapshotReader::class)->forLhp($request->cfr);

        $parameterIds = $orderDetails->map(function ($orderDetail) {
            [$idParameter] = $this->parameterSinarUv($orderDetail);
            return $idParameter ?: null;
        })->filter()->unique();

        $mdlUdara = MdlUdara::whereIn('parameter_id', $parameterIds)->get();

        $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {
            if ($hasilUji !== null && $hasilUji !== '' && $hasilUji !== '-' && !str_contains((string) $hasilUji, '<')) {
                $colToSearch = 'hasil' . ($index ?: 1);
                $found = $mdlUdara->where('parameter_id', $parameterId)
                    ->whereNotNull($colToSearch)
                    ->first();
                if ($found && (float) $found->$colToSearch > (float) $hasilUji) {
                    $hasilUji = '<' . $found->$colToSearch;
                }
            }
            return $hasilUji;
        };

        $data = [];
        foreach ($orderDetails as $orderDetail) {
            [$idParameter, $namaLab] = $this->parameterSinarUv($orderDetail);
            if ($idParameter < 1 || $namaLab === '') {
                continue;
            }

            $lhpsSinarUvHeader = LhpsSinarUVHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
            $lhpsSinarUvDetail = LhpsSinarUVDetail::where('keterangan', $orderDetail->keterangan_1)
                ->select('mata', 'siku', 'betis')->get()
                ->toArray();

            $result = $reader->read(
                $orderDetail,
                $idParameter,
                $namaLab,
                ['SINAR_UV']
            );

            $header = SinarUVHeader::where('no_sampel', $orderDetail->no_sampel)->first();
            $lapangan = DataLapanganSinarUV::where('no_sampel', $orderDetail->no_sampel)->first();

            $bagian = ['mata' => null, 'siku' => null, 'betis' => null];
            $nab = null;
            $waktuPemaparan = $lapangan->waktu_pemaparan ?? null;

            if ($result['status'] === 'snapshot') {
                $hasilEfektif = $result['hasil_efektif'] ?? [];
                $bagian = $this->bagianSinarUv($hasilEfektif, $result['hasil'] ?? null);
                $nab = $result['nab'] ?? null;
                $waktuPemaparan = $waktuPemaparan ?? ($hasilEfektif['waktu_pemaparan'] ?? null);
            } elseif ($result['status'] === 'legacy') {
                $ws = $this->hasilSinarUvLegacy($orderDetail, $idParameter, $namaLab);
                $bagian = $this->bagianSinarUv([
                    'hasil1' => $ws->hasil1,
                    'hasil2' => $ws->hasil2,
                    'hasil3' => $ws->hasil3,
                ]);
                $nab = $ws->nab ?? null;
            }

            $parameterId = optional($header)->id_parameter ?: $idParameter;

            $data[] = [
                'no_sampel'        => $orderDetail->no_sampel,
                'waktu_pemaparan'  => $waktuPemaparan,
                'nab'              => $nab,
                'titik'            => $orderDetail->keterangan_1,
                'history'          => $lhpsSinarUvDetail,
                'mata'             => $getHasilUji(1, $parameterId, $bagian['mata']),
                'siku'             => $getHasilUji(2, $parameterId, $bagian['siku']),
                'betis'            => $getHasilUji(3, $parameterId, $bagian['betis']),
                'analyst'          => optional($lhpsSinarUvHeader)->created_by ?? optional($header)->created_by,
                'approved_by'      => optional($lhpsSinarUvHeader)->approved_by ?? optional($header)->approved_by,
            ];
        }

        return response()->json([
            'data'    => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    private function parameterSinarUv(OrderDetail $orderDetail): array
    {
        $parameters = json_decode(html_entity_decode($orderDetail->parameter), true);
        foreach ((array) $parameters as $entry) {
            if (!is_string($entry) || !str_contains($entry, ';')) {
                continue;
            }
            [$id, $name] = array_map('trim', explode(';', $entry, 2));
            if ((int) $id === 324 || stripos($name, 'Sinar UV') !== false) {
                return [(int) $id, $name];
            }
        }

        return [0, ''];
    }

    private function bagianSinarUv(array $hasilEfektif, $hasilRingkas = null): array
    {
        $hasil1 = $this->decodeHasilSinarUv($hasilEfektif['hasil1'] ?? null);
        $hasil2 = $this->decodeHasilSinarUv($hasilEfektif['hasil2'] ?? null);
        $hasil3 = $this->decodeHasilSinarUv($hasilEfektif['hasil3'] ?? null);
        $ringkas = $this->decodeHasilSinarUv($hasilRingkas);

        foreach ([$hasil1, $ringkas] as $candidate) {
            if (is_array($candidate) && (array_key_exists('Mata', $candidate) || array_key_exists('Siku', $candidate) || array_key_exists('Betis', $candidate))) {
                return [
                    'mata'  => $candidate['Mata'] ?? null,
                    'siku'  => $candidate['Siku'] ?? null,
                    'betis' => $candidate['Betis'] ?? null,
                ];
            }
        }

        return [
            'mata'  => is_array($hasil1) ? null : $hasil1,
            'siku'  => is_array($hasil2) ? null : $hasil2,
            'betis' => is_array($hasil3) ? null : $hasil3,
        ];
    }

    private function decodeHasilSinarUv($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : $value;
    }

    private function hasilSinarUvLegacy(OrderDetail $order, int $idParameter, string $namaLab)
    {
        $candidates = WsValueUdara::where('no_sampel', $order->no_sampel)
            ->where('is_active', 1)
            ->whereNotNull('id_sinaruv_header')
            ->with('sinaruv')
            ->get();

        $matches = [];
        foreach ($candidates as $ws) {
            $header = $ws->sinaruv;

            if (
                !$header || $header->no_sampel !== $order->no_sampel
                || (int) ($header->is_active ?? 1) !== 1
                || (int) ($header->id_order_detail ?? $order->id) !== (int) $order->id
                || ($header->no_order ?? $order->no_order) !== $order->no_order
                || ($header->id_parameter && (int) $header->id_parameter !== $idParameter)
                || ($header->parameter && trim($header->parameter) !== $namaLab)
                || (!$header->id_parameter && !$header->parameter)
            ) {
                continue;
            }

            if (
                !$header->id_order_detail && !$header->no_order
                && OrderDetail::where('no_sampel', $order->no_sampel)->where('id', '<>', $order->id)->exists()
            ) {
                continue;
            }

            $matches[] = $ws;
        }

        if (count($matches) !== 1) {
            throw new \Exception("Pasangan historis WS Final {$order->no_sampel} / {$namaLab} tidak unik atau tidak ditemukan.");
        }

        $ws = $matches[0];
        $bagian = $this->bagianSinarUv([
            'hasil1' => $ws->hasil1,
            'hasil2' => $ws->hasil2,
            'hasil3' => $ws->hasil3,
        ]);
        if (($bagian['mata'] === null || $bagian['mata'] === '')
            && ($bagian['siku'] === null || $bagian['siku'] === '')
            && ($bagian['betis'] === null || $bagian['betis'] === '')) {
            throw new \Exception("Hasil WS Final {$order->no_sampel} / {$namaLab} kosong.");
        }

        return $ws;
    }
}
