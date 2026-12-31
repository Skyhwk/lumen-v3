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
use App\Services\WsFinalSnapshotReader;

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

        $reader = app(WsFinalSnapshotReader::class)->forLhp($request->cfr);
        $menu = $this->tqcDirectMenu($request);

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

            foreach ($this->parameterMedan($orderDetail, $menu) as [$idParameter, $namaLab]) {
                $result = $reader->read(
                    $orderDetail,
                    $idParameter,
                    $namaLab,
                    ['MEDAN_LM']
                );

                $sumber = [
                    'hasil1' => null,
                    'hasil24' => null,
                    'hasil25' => null,
                    'hasil26' => null,
                    'nab' => null,
                    'nab_power_density' => null,
                    'nab_medan_listrik' => null,
                    'nab_medan_magnet' => null,
                ];

                if ($result['status'] === 'snapshot') {
                    $hasilEfektif = $result['hasil_efektif'] ?? [];
                    $sumber['hasil1'] = $hasilEfektif['hasil1'] ?? $result['hasil'] ?? null;
                    $sumber['hasil24'] = $hasilEfektif['hasil24'] ?? null;
                    $sumber['hasil25'] = $hasilEfektif['hasil25'] ?? null;
                    $sumber['hasil26'] = $hasilEfektif['hasil26'] ?? null;
                    $sumber['nab'] = $result['nab'] ?? ($hasilEfektif['nab'] ?? null);
                    $sumber['nab_power_density'] = $hasilEfektif['nab_power_density'] ?? null;
                    $sumber['nab_medan_listrik'] = $hasilEfektif['nab_medan_listrik'] ?? null;
                    $sumber['nab_medan_magnet'] = $hasilEfektif['nab_medan_magnet'] ?? null;
                } elseif ($result['status'] === 'legacy') {
                    $ws = $this->hasilMedanLegacy($orderDetail, $idParameter, $namaLab);
                    $sumber['hasil1'] = $ws->hasil1;
                    $sumber['hasil24'] = $ws->hasil24 ?? null;
                    $sumber['hasil25'] = $ws->hasil25 ?? null;
                    $sumber['hasil26'] = $ws->hasil26 ?? null;
                    $sumber['nab'] = $ws->nab ?? null;
                    $sumber['nab_power_density'] = $ws->nab_power_density ?? null;
                    $sumber['nab_medan_listrik'] = $ws->nab_medan_listrik ?? null;
                    $sumber['nab_medan_magnet'] = $ws->nab_medan_magnet ?? null;
                }

                $nilaiBagian = $this->nilaiMedan($namaLab, $sumber, $idRegulasi);

                $data[] = [
                    'no_sampel'         => $orderDetail->no_sampel,
                    'titik'             => $orderDetail->keterangan_1,
                    'history'           => $lhpsMedanLmDetail,
                    'parameter'         => $namaLab,
                    'nilai'             => $nilaiBagian['nilai'],
                    'rata_listrik'      => $nilaiBagian['rata_listrik'],
                    'rata_magnet'       => $nilaiBagian['rata_magnet'],
                    'nab'               => $sumber['nab'],
                    'nab_power_density' => $sumber['nab_power_density'],
                    'nab_medan_listrik' => $sumber['nab_medan_listrik'],
                    'nab_medan_magnet'  => $sumber['nab_medan_magnet'],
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

    private function parameterMedan(OrderDetail $orderDetail, string $menu): array
    {
        $parameters = json_decode(html_entity_decode($orderDetail->parameter), true);
        $matched = [];

        foreach ((array) $parameters as $entry) {
            if (!is_string($entry) || !str_contains($entry, ';')) {
                continue;
            }
            [$id, $name] = array_map('trim', explode(';', $entry, 2));
            $id = (int) $id;
            if ($id < 1 || $name === '') {
                continue;
            }

            $isGelombang = (bool) preg_match('/Power Density|Gelombang Elektro|Gelombang Mikro/i', $name);
            $isMedan = in_array($id, [277, 563, 2411], true)
                || (bool) preg_match('/Medan (Magnet|Magnit|Listrik)/i', $name);

            if ($menu === TqcApproval::MENU_GELOMBANG_MIKRO && $isGelombang) {
                $matched[] = [$id, $name];
            } elseif ($menu === TqcApproval::MENU_MEDAN_MAGNET && $isMedan && !$isGelombang) {
                $matched[] = [$id, $name];
            }
        }

        return $matched;
    }

    private function nilaiMedan(string $parameter, array $sumber, $idRegulasi): array
    {
        $hasil1 = $this->decodeHasilMedan($sumber['hasil1'] ?? null);
        $hasil1 = is_array($hasil1) ? $hasil1 : [];
        $hasil24 = $this->decodeHasilMedan($sumber['hasil24'] ?? null);
        $wsLike = (object) [
            'hasil24' => is_array($hasil24) ? null : ($sumber['hasil24'] ?? null),
            'hasil25' => $sumber['hasil25'] ?? null,
            'hasil26' => $sumber['hasil26'] ?? null,
        ];

        $satuanRegulasi = null;
        if ($idRegulasi && $parameter) {
            $bakumutu = MasterBakumutu::where('id_regulasi', $idRegulasi)
                ->where('parameter', $parameter)
                ->where('is_active', 1)
                ->first();
            $satuanRegulasi = $bakumutu->satuan ?? null;
        }

        $nilai = null;
        $rataListrik = null;
        $rataMagnet = null;
        $hasil24Decoded = is_array($hasil24) ? $hasil24 : [];

        if ($parameter === 'Power Density' || $parameter === 'Gelombang Elektro') {
            $nilai = $hasil24Decoded['hasil_mwatt'] ?? $hasil1['hasil_mwatt'] ?? null;
            $rataListrik = $hasil24Decoded['rata_listrik'] ?? $hasil1['rata_listrik'] ?? null;
            $rataMagnet = HelperSatuan::resolveWsHasilBySatuan($wsLike, $satuanRegulasi)
                ?? $hasil1['rata_magnet'] ?? $hasil1['medan_magnet'] ?? null;
        } elseif (in_array($parameter, ['Medan Magnet', 'Medan Magnet Statis', 'Medan Magnit Statis', 'Kekuatan Medan Magnet'], true)) {
            $nilai = HelperSatuan::resolveWsHasilBySatuan($wsLike, $satuanRegulasi)
                ?? $hasil1['medan_magnet'] ?? $hasil1['rata_magnet'] ?? $hasil1['medan_magnet_am'] ?? null;
        } elseif ($parameter === 'Medan Listrik') {
            $nilai = $hasil24Decoded['rata_listrik'] ?? $hasil24Decoded['medan_listrik'] ?? $hasil1['rata_listrik'] ?? $hasil1['medan_listrik'] ?? null;
        } elseif (!is_array($this->decodeHasilMedan($sumber['hasil1'] ?? null))) {
            $nilai = $sumber['hasil1'] ?? null;
        }

        return [
            'nilai' => $nilai,
            'rata_listrik' => $rataListrik,
            'rata_magnet' => $rataMagnet,
        ];
    }

    private function decodeHasilMedan($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : $value;
    }

    private function hasilMedanLegacy(OrderDetail $order, int $idParameter, string $namaLab)
    {
        $candidates = WsValueUdara::where('no_sampel', $order->no_sampel)
            ->where('is_active', 1)
            ->whereNotNull('id_medan_lm_header')
            ->with('medanLm')
            ->get();

        $matches = [];
        foreach ($candidates as $ws) {
            $header = $ws->medanLm;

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
        if (($ws->hasil1 === null || $ws->hasil1 === '')
            && (($ws->hasil24 ?? null) === null || ($ws->hasil24 ?? null) === '')
            && (($ws->hasil25 ?? null) === null || ($ws->hasil25 ?? null) === '')
            && (($ws->hasil26 ?? null) === null || ($ws->hasil26 ?? null) === '')) {
            throw new \Exception("Hasil WS Final {$order->no_sampel} / {$namaLab} kosong.");
        }

        return $ws;
    }
}
