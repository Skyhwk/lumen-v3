<?php

namespace App\Http\Controllers\api;

use App\Models\HistoryAppReject;
use App\Models\LhpsPencahayaanDetail;
use App\Models\LhpsPencahayaanHeader;
use App\Models\OrderDetail;
use App\Models\WsValueLingkungan;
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
use App\Models\LhpsKebisinganDetail;
use App\Models\LhpsKebisinganHeader;
use App\Models\TqcApproval;
use App\Models\WsValueUdara;
use App\Models\HasilDirectUdara;
use App\Services\TqcDirectBakuMutuValidationService;
use App\Services\TqcDirectSnapshotService;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Yajra\Datatables\Datatables;

class TqcPencahayaanController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_PENCAHAYAAN;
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

                // $psikologi = PsikologiHeader::with(['data_lapangan'])
                //     ->where('no_sampel', $request->no_sampel)
                //     ->where('is_approve', 1)
                //     ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'is_active')
                //     ->addSelect(DB::raw("'psikologi' as data_type"))
                //     ->get();

                $combinedData = $lingkunganData->merge($directData)->merge($subkontrak);

                $processedData = $combinedData->map(function ($item) {
                    $item->source = $item->data_type === 'lingkungan' ? 'Lingkungan' : ($item->data_type === 'direct' ? 'Direct Lain' : 'Subkontrak');
                    return $item;
                });

                return Datatables::of($processedData)->make(true);
            } else if ($request->kategori == 23 || $request->kategori == 24 || $request->kategori == 25 || $request->kategori == 26) {
                return $this->tqcDetail($request, TqcApproval::MENU_KEBISINGAN, KebisinganHeader::class, 'id_kebisingan_header', []);
            } else if ($request->kategori == 28) {
                return $this->tqcDetail($request, TqcApproval::MENU_PENCAHAYAAN, PencahayaanHeader::class, 'id_pencahayaan_header', ['data_lapangan']);
            } else if ($request->kategori == 21) {
                return $this->tqcDetail($request, TqcApproval::MENU_IKLIM_KERJA, IklimHeader::class, 'id_iklim_header', ['iklim_panas', 'iklim_dingin']);
            } else if ($request->kategori == 17 || $request->kategori == 19 || $request->kategori == 20 || $request->kategori == 14 || $request->kategori == 15 || $request->kategori == 18 || $request->kategori == 13 || $request->kategori == 16) {

                $data = GetaranHeader::with(['lapangan_getaran', 'lapangan_getaran_personal', 'ws_udara'])->where('no_sampel', $request->no_sampel)
                    ->where('is_approve', 1)
                    ->where('status', 0);

                return Datatables::of($data)->make(true);
            }
        } catch (\DomainException $e) {
            return $this->tqcError($e);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    public function detailPsikologi(Request $request)
    {
        $data = PsikologiHeader::with('data_lapangan')
            ->where('no_sampel', $request->no_sampel)
            ->where('is_approve', true)
            ->where('is_active', true)
            ->select('*')
            ->addSelect(DB::raw("'psikologi' as data_type"))
            ->first();
        $data->data_lapangan->hasil = json_decode($data->data_lapangan->hasil);
        return response()->json($data, 200);
    }

    public function detailLapangan(Request $request)
    {
        try {
            $results = $this->tqcFieldResults($request);
        } catch (\DomainException $e) {
            return $this->tqcError($e);
        }
        $ws = $results ? reset($results) : null;

        $data = ($ws ? $this->tqcFieldData(DataLapanganCahaya::class, $ws, $request->no_sampel) : null)
            ?: DataLapanganCahaya::where('no_sampel', $request->no_sampel)->first();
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
        $orderDetails = $this->tqcSamples($request)
            ->where('cfr', $request->cfr)
            ->where('cfr', '<>', '')
            ->orderBy('id')
            ->get();

        $data = [];
        try {
            $source = $orderDetails->isNotEmpty() ? $this->tqcSnapshots($request, $orderDetails->first()->cfr) : null;

            foreach ($orderDetails as $orderDetail) {
                $results = $source->rows($orderDetail);
                $lhpsPencahayaanHeader = LhpsPencahayaanHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
                $lhpsPencahayaanDetail = LhpsPencahayaanDetail::where('lokasi_keterangan', $orderDetail->keterangan_1)
                    ->pluck('hasil_uji')
                    ->toArray();

                foreach ($results as $idParameter => $ws) {
                    $officers = $this->tqcOfficers($orderDetail, $ws);
                    $row = [
                        'no_sampel' => $orderDetail->no_sampel,
                        'titik' => $orderDetail->keterangan_1,
                        'history' => $lhpsPencahayaanDetail,
                        'hasil' => $this->tqcValue($ws->hasil1 ?? null) ?? '-',
                        'analyst' => $officers['analyst'],
                        'approved_by' => $officers['approved_by']
                    ];
                    if (count($results) > 1) {
                        $row['parameter'] = $ws->parameter;
                    }
                    $data[] = $row;
                }
            }
        } catch (\DomainException $e) {
            return $this->tqcError($e);
        }

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    /** Detail per parameter dengan bentuk header dan ws_udara yang sama seperti sebelumnya. */
    private function tqcDetail(Request $request, string $menu, string $model, string $foreignKey, array $relations)
    {
        $cfg = (new TqcDirectBakuMutuValidationService())->menuConfig($menu);
        $orders = OrderDetail::where('no_sampel', $request->no_sampel)
            ->where('is_active', 1)
            ->where('kategori_2', $cfg['kategori_2'])
            ->whereIn('kategori_3', $cfg['kategori_3'])
            ->whereIn('status', [1, 2])
            ->when($request->filled('cfr'), function ($query) use ($request) {
                $query->where('cfr', $request->cfr);
            })
            ->where('cfr', '<>', '')
            ->orderBy('id')
            ->get();

        $headerFields = [
            KebisinganHeader::class => ['ls', 'lm', 'leq_ls', 'leq_lm', 'leq', 'min', 'max', 'data_per_shift'],
            IklimHeader::class => ['rata_suhu', 'rata_kecepatan_angin'],
        ][$model] ?? [];
        $wsColumns = $orders->isNotEmpty() ? array_fill_keys(Schema::getColumnListing('ws_value_udara'), null) : [];

        $sources = [];
        $rows = [];
        foreach ($orders as $order) {
            $orderMenu = $menu;
            if ($menu === TqcApproval::MENU_KEBISINGAN && stripos((string) $order->parameter, 'Kebisingan (P8J)') !== false) {
                $orderMenu = TqcApproval::MENU_KEBISINGAN_PERSONAL;
            }
            $key = $orderMenu . '|' . $order->cfr;
            if (!isset($sources[$key])) {
                $sources[$key] = $orderMenu === $this->tqcDirectMenu($request)
                    ? $this->tqcSnapshots($request, $order->cfr)
                    : new TqcDirectSnapshotService($order->cfr, $orderMenu);
            }

            foreach ($sources[$key]->rows($order) as $idParameter => $ws) {
                $approval = $ws->approval ?? [];
                $snapshot = $approval['snapshot'] ?? [];
                $isSnapshot = ($approval['status'] ?? null) === 'snapshot';
                $headerId = $isSnapshot ? ($snapshot['legacy_header_id'] ?? null) : ($ws->{$foreignKey} ?? null);
                $header = $headerId
                    ? $model::with($relations)->where('id', $headerId)->where('no_sampel', $order->no_sampel)->first()
                    : null;

                if (!$header) {
                    $officers = $this->tqcOfficers($order, $ws, $model);
                    $header = (new $model())->forceFill([
                        'id' => null,
                        'no_sampel' => $order->no_sampel,
                        'id_parameter' => $idParameter,
                        'parameter' => $ws->parameter,
                        'lhps' => 1,
                        ($model === IklimHeader::class ? 'is_approve' : 'is_approved') => 1,
                        'approved_by' => $officers['approved_by'],
                        'approved_at' => $approval['approved_at'] ?? null,
                        'created_by' => $officers['analyst'],
                        'created_at' => null,
                        'status' => 0,
                        'is_active' => 1,
                    ])->load($relations);
                }

                $values = (array) $ws;
                foreach ($headerFields as $field) {
                    $header->setAttribute($field, $this->tqcValue($values[$field] ?? null));
                }

                $attributes = $wsColumns;
                foreach (array_intersect_key($values, $wsColumns) as $column => $value) {
                    $attributes[$column] = $isSnapshot ? $this->tqcValue($value) : $value;
                }
                if ($isSnapshot) {
                    $attributes['id'] = $snapshot['legacy_ws_value_udara_id'] ?? null;
                    $attributes[$foreignKey] = $header->id;
                    $attributes['id_po'] = (string) $order->id;
                    $attributes['no_sampel'] = $order->no_sampel;
                    $attributes['is_active'] = 1;
                    $attributes['hasil2'] = $attributes['hasil2'] ?? $this->tqcValue($values['hasil_2'] ?? null);
                    foreach (($approval['hasil_analisa_koreksi'] ?? []) as $column => $value) {
                        if (strpos((string) $column, 'f_koreksi_') === 0 && array_key_exists($column, $wsColumns)) {
                            $attributes[$column] = $this->tqcValue($value);
                        }
                    }
                }

                $header->setRelation('ws_udara', (new WsValueUdara())->setRawAttributes($attributes, true));
                $rows[] = $header;
            }
        }

        return Datatables::of(collect($rows))->make(true);
    }

    private function tqcSamples(Request $request)
    {
        return (new TqcDirectBakuMutuValidationService())->querySamples($this->tqcDirectMenu($request));
    }

    /** Pertahankan tipe data respons lama (string / JSON string) tanpa menghilangkan nilai nol. */
    private function tqcValue($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) || is_object($value) || is_float($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }

    /** Hanya informasi petugas; nilai hasil tetap berasal dari snapshot. */
    private function tqcOfficers(OrderDetail $order, $ws, string $model = PencahayaanHeader::class): array
    {
        $approval = $ws->approval ?? [];
        if (($approval['status'] ?? null) !== 'snapshot') {
            return ['analyst' => $ws->created_by ?? null, 'approved_by' => $ws->approved_by ?? null];
        }

        $snapshot = $approval['snapshot'] ?? [];
        $header = !empty($snapshot['legacy_header_id'])
            ? $model::where('id', $snapshot['legacy_header_id'])->where('no_sampel', $order->no_sampel)->first(['created_by', 'approved_by'])
            : null;
        $analyst = optional($header)->created_by ?: ($snapshot['analyst'] ?? null);
        $approvedBy = optional($header)->approved_by;

        $isDirect = ($snapshot['tipe_sumber'] ?? 'direct') === 'direct';
        if ((!$analyst || !$approvedBy) && $isDirect && !empty($approval['id_hasil'])) {
            $direct = HasilDirectUdara::where('id', $approval['id_hasil'])->where('id_order_detail', $order->id)
                ->first(['created_by', 'approved_atasan_by']);
            $analyst = $analyst ?: optional($direct)->created_by;
            $approvedBy = $approvedBy ?: optional($direct)->approved_atasan_by;
        }

        return ['analyst' => $analyst ?: null, 'approved_by' => $approvedBy ?: ($approval['approved_by'] ?? null)];
    }

    private function tqcFieldResults(Request $request): array
    {
        $order = $this->tqcSamples($request)
            ->where('no_sampel', $request->no_sampel)
            ->when($request->filled('cfr'), function ($query) use ($request) {
                $query->where('cfr', $request->cfr);
            })
            ->whereNotNull('cfr')
            ->where('cfr', '<>', '')
            ->orderBy('id')
            ->first();

        return $order ? $this->tqcSnapshots($request, $order->cfr)->rows($order) : [];
    }

    private function tqcFieldData(string $model, $ws, $noSampel)
    {
        $input = $ws->input_fdl ?? [];
        $ids = array_filter((array) (is_array($input) ? ($input['id_fdl'] ?? []) : []), 'is_numeric');

        return $ids ? $model::where('no_sampel', $noSampel)->whereIn('id', $ids)->orderBy('id')->first() : null;
    }

    private function tqcError(\DomainException $e)
    {
        return response()->json([
            'status' => false,
            'message' => $e->getMessage()
        ], 422);
    }
}
