<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Parameter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Datatables;
use Carbon\Carbon;
use App\Models\HistoryAppReject;
use App\Models\HasilDirectUdara;
use App\Models\OrderDetail;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use App\Models\DetailLingkunganHidup;
use App\Models\DetailLingkunganKerja;
use App\Models\DataLapanganErgonomi;
use App\Models\DataLapanganSinarUV;
use App\Models\DataLapanganMedanLM;
use App\Models\DataLapanganDebuPersonal;
use App\Models\MasterKaryawan;
use App\Models\Subkontrak;
use App\Models\MasterBakumutu;
use App\Helpers\HelperSatuan;
use App\Models\MdlUdara;
use App\Models\LingkunganHeader;
use App\Models\DirectLainHeader;
use App\Models\ErgonomiHeader;
use App\Models\SinarUvHeader;
use App\Models\MedanLmHeader;
use App\Models\DebuPersonalHeader;

class WSFinalUdaraSinarUvController extends Controller
{
    private $categoryLingkunganKerja = [27];

    public function index(Request $request)
    {
        $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
            $this->collectSinarUvRows($request),
            $request
        );

        return Datatables::of($data)->make(true);
    }

    public function tabCounts(Request $request)
    {
        try {
            $data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
                $this->collectSinarUvRows($request),
                $request
            );
            $data = $this->filterByColumnSearch($data, $request);
            $tested = 0;
            $notTested = 0;
            foreach ($data as $item) {
                if ($this->isProgressComplete($item->progress ?? '')) {
                    $tested++;
                } else {
                    $notTested++;
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'tested' => $tested,
                    'not_tested' => $notTested,
                ],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => [],
            ], 500);
        }
    }

    private function collectSinarUvRows(Request $request)
    {
        return OrderDetail::select(
            DB::raw("MAX(id) as max_id"),
            DB::raw("GROUP_CONCAT(DISTINCT tanggal_sampling SEPARATOR ', ') as tanggal_sampling"),
            DB::raw("GROUP_CONCAT(DISTINCT tanggal_terima SEPARATOR ', ') as tanggal_terima"),
            DB::raw("GROUP_CONCAT(DISTINCT no_sampel SEPARATOR ', ') as no_sampel"),
            'no_order',
            'nama_perusahaan',
            'cfr',
            'kategori_2',
            'kategori_3',
        )
            ->where('is_active', $request->is_active)
            ->where('kategori_2', '4-Udara')
            ->where('kategori_3', '27-Udara Lingkungan Kerja')
            ->where('status', 0)
            ->whereNotNull('tanggal_terima')
            ->whereJsonContains('parameter', ["324;Sinar UV"])
            ->when($request->filled('year'), function ($q) use ($request) {
                return $q->whereYear('tanggal_sampling', $request->year);
            })
            ->groupBy('cfr', 'kategori_2', 'kategori_3', 'nama_perusahaan', 'no_order')
            ->orderBy('tanggal_sampling')
            ->get();
    }

    private function isProgressComplete($progress)
    {
        $parts = array_map('trim', explode('/', (string) $progress, 2));
        if (count($parts) !== 2) {
            return false;
        }

        $tested = (int) $parts[0];
        $total = (int) $parts[1];

        return $total > 0 && $tested === $total;
    }

    private function filterByColumnSearch($data, Request $request)
    {
        $columns = $request->input('columns', []);
        if (!is_array($columns)) {
            return $data;
        }

        foreach ($columns as $column) {
            $keyword = $column['search']['value'] ?? '';
            if (!is_string($keyword) || $keyword === '') {
                continue;
            }
            $searchable = $column['searchable'] ?? true;
            if ($searchable === false || $searchable === 'false' || $searchable === '0' || $searchable === 0) {
                continue;
            }
            $name = $column['data'] ?? '';
            if (!is_string($name) || $name === '') {
                continue;
            }

            $needle = mb_strtolower($keyword);
            $data = $data->filter(function ($row) use ($name, $needle) {
                $value = data_get($row, $name);
                if ($value === null || is_array($value)) {
                    return false;
                }

                return mb_strpos(mb_strtolower((string) $value), $needle) !== false;
            })->values();
        }

        return $data;
    }

    public function convertHourToMinute($hour)


    {


        $minutes = $hour * 60;


        return $minutes;


    }





    private function getNabKebisingan($menit)


    {


        if ($menit >= 0.94 && $menit < 1.88) {


            return 112;


        } elseif ($menit >= 1.88 && $menit < 3.75) {


            return 109;


        } elseif ($menit >= 3.75 && $menit < 7.5) {


            return 106;


        } elseif ($menit >= 7.5 && $menit < 15) {


            return 103;


        } elseif ($menit >= 15 && $menit < 30) {


            return 100;


        } elseif ($menit >= 30 && $menit < 60) {


            return 97;


        } elseif ($menit >= 60 && $menit < 120) {


            return 94;


        } elseif ($menit >= 120 && $menit < 240) {


            return 91;


        } elseif ($menit >= 240 && $menit < 480) {


            return 88;


        } elseif ($menit >= 480) {


            return 85;


        }


        return null;


    }





    public function getDetailCfr(Request $request)


    {


        $data = OrderDetail::where('cfr', $request->cfr)


            ->orderByDesc('id')


            ->get()


            ->where('status', 0)


            ->map(function ($item) {


                $item->getAnyDataLapanganUdara();


                return $item;


            })->values();





        return response()->json([


            'data' => $data,


            'message' => 'Data retrieved successfully',


        ], 200);


    }








    public function detail(Request $request)
    {
        try {
            $parameters = json_decode(html_entity_decode($request->parameter), true);
            $parameterArray = is_array($parameters) && isset($parameters[0])
                ? array_map('trim', explode(';', $parameters[0]))
                : [];
            $idParameter = isset($parameterArray[0]) && $parameterArray[0] !== '' ? (int) $parameterArray[0] : null;
            $namaParam = $parameterArray[1] ?? null;

            $hasilDirectUdara = HasilDirectUdara::where('no_sampel', $request->no_sampel)
                ->where('kode_menu', 'SINAR_UV')
                ->where('is_active', 1)
                ->when($idParameter, function ($q) use ($idParameter) {
                    $q->where('id_parameter', $idParameter);
                })
                ->first();

            if ($hasilDirectUdara) {
                if (!$hasilDirectUdara->is_approved) {
                    return Datatables::of(collect())->make(true);
                }

                $inputFdl     = is_array($hasilDirectUdara->input_fdl) ? $hasilDirectUdara->input_fdl : [];
                $hasilAnalisa = is_array($hasilDirectUdara->hasil_analisa) ? $hasilDirectUdara->hasil_analisa : [];
                $hasilKoreksi = is_array($hasilDirectUdara->hasil_analisa_koreksi) ? $hasilDirectUdara->hasil_analisa_koreksi : [];
                $evaluasiTc   = is_array($hasilDirectUdara->evaluasi_tc) ? $hasilDirectUdara->evaluasi_tc : [];
                $legacyWs     = $hasilDirectUdara->legacy_ws_value_udara_id
                    ? WsValueUdara::find($hasilDirectUdara->legacy_ws_value_udara_id)
                    : null;

                $fdlId = $inputFdl['id_fdl'][0] ?? null;
                $dataLapangan = $fdlId
                    ? DataLapanganSinarUV::find($fdlId)
                    : DataLapanganSinarUV::where('no_sampel', $request->no_sampel)->first();

                $resolvedParamId = $idParameter ?: $hasilDirectUdara->id_parameter;
                $method = Parameter::where('id', $resolvedParamId)->value('method') ?? '-';

                $paramIds = collect(is_array($parameters) ? $parameters : [])
                    ->map(function ($item) {
                        return (int) (explode(';', (string) $item)[0] ?? 0);
                    })
                    ->filter()
                    ->push($resolvedParamId)
                    ->unique()
                    ->values();

                $mdlUdara = MdlUdara::whereIn('parameter_id', $paramIds)->get();

                $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {
                    if (is_array($hasilUji)) {
                        return null;
                    }
                    if ($hasilUji !== null && $hasilUji !== '' && $hasilUji !== '-' && strpos((string) $hasilUji, '<') === false) {
                        $colToSearch = 'hasil' . ($index ?: 1);
                        $mdlRow = $mdlUdara->where('parameter_id', $parameterId)->whereNotNull($colToSearch)->first();
                        if ($mdlRow && (float) $mdlRow->$colToSearch > (float) $hasilUji) {
                            $hasilUji = '<' . $mdlRow->$colToSearch;
                        }
                    }

                    return $hasilUji;
                };

                $rawHasil1 = $hasilKoreksi['hasil1'] ?? $hasilAnalisa['hasil1'] ?? null;
                $rawHasil2 = $hasilKoreksi['hasil2'] ?? $hasilAnalisa['hasil2'] ?? null;
                $rawHasil3 = $hasilKoreksi['hasil3'] ?? $hasilAnalisa['hasil3'] ?? null;

                if (is_array($rawHasil1)) {
                    $mapped = $rawHasil1;
                    $rawHasil1 = $mapped['Mata'] ?? $mapped['mata'] ?? null;
                    if ($rawHasil2 === null) {
                        $rawHasil2 = $mapped['Siku'] ?? $mapped['siku'] ?? null;
                    }
                    if ($rawHasil3 === null) {
                        $rawHasil3 = $mapped['Betis'] ?? $mapped['betis'] ?? null;
                    }
                }

                $hasil1 = $getHasilUji(1, $resolvedParamId, $rawHasil1);
                $hasil2 = $getHasilUji(2, $resolvedParamId, $rawHasil2);
                $hasil3 = $getHasilUji(3, $resolvedParamId, $rawHasil3);
                $nab = $evaluasiTc['nab'] ?? $hasilAnalisa['nab'] ?? ($legacyWs->nab ?? null);

                $lapanganArr = $dataLapangan ? $dataLapangan->toArray() : [];
                if (!isset($lapanganArr['waktu_pemaparan']) || $lapanganArr['waktu_pemaparan'] === null) {
                    $lapanganArr['waktu_pemaparan'] = $inputFdl['waktu_pemaparan'] ?? $hasilAnalisa['waktu_pemaparan'] ?? null;
                }
                if (!isset($lapanganArr['sumber_radiasi'])) {
                    $lapanganArr['sumber_radiasi'] = $inputFdl['sumber_radiasi'] ?? null;
                }

                $row = [
                    'id'           => $hasilDirectUdara->id,
                    'no_sampel'    => $hasilDirectUdara->no_sampel,
                    'id_parameter' => $hasilDirectUdara->id_parameter,
                    'parameter'    => $hasilDirectUdara->nama_parameter,
                    'data_type'    => 'sinar_uv',
                    'method'       => $method,
                    'nab'          => $nab,
                    'created_by'   => $hasilDirectUdara->approved_atasan_by ?? $hasilDirectUdara->created_by,
                    'lhps'         => (int) $hasilDirectUdara->lhps,
                    'is_approved'  => (int) $hasilDirectUdara->is_approved,
                    'datalapangan' => $lapanganArr,
                    'ws_udara'     => [
                        'id'       => $hasilDirectUdara->id,
                        'hasil1'   => $hasil1,
                        'hasil2'   => $hasil2,
                        'hasil3'   => $hasil3,
                        'nab'      => $nab,
                        'satuan'   => $hasilAnalisa['satuan'] ?? ($legacyWs->satuan ?? 'mW/cm²'),
                        'tindakan' => $evaluasiTc['tindakan'] ?? ($legacyWs->tindakan ?? null),
                    ],
                ];

                return Datatables::of(collect([$row]))->make(true);
            } else {
                return Datatables::of(collect())->make(true);
            }

            // Legacy SinarUvHeader implementation replaced by HasilDirectUdara above.
            if (false && ($parameterArray[1] ?? null) == 'Sinar UV') {


                $data = SinarUvHeader::with('datalapangan', 'ws_udara')


                    ->where('no_sampel', $request->no_sampel)


                    ->where('is_approved', true)


                    ->where('is_active', true)


                    ->select('*')


                    ->addSelect(DB::raw("'sinar_uv' as data_type"))


                    ->get();


                $method = Parameter::where('id', $idParameter)->first()->method ?? '-';





                $parameters = collect(json_decode($request->parameter))->map(fn($item) => ['id' => explode(";", $item)[0], 'parameter' => explode(";", $item)[1]]);


                $mdlUdara = MdlUdara::whereIn('parameter_id', $parameters->pluck('id'))->get();





                $getHasilUji = function ($index, $parameterId, $hasilUji) use ($mdlUdara) {


                    if ($hasilUji && $hasilUji !== "-" && !str_contains($hasilUji, '<')) {


                        $colToSearch = "hasil" . ($index ?: 1);


                        $mdlUdara = $mdlUdara->where('parameter_id', $parameterId)->whereNotNull($colToSearch)->first();


                        if ($mdlUdara && (float) $mdlUdara->$colToSearch > (float) $hasilUji) {


                            $hasilUji = "<" . $mdlUdara->$colToSearch;


                        }


                    }





                    return $hasilUji;


                };





                return Datatables::of($data)


                    ->editColumn('ws_udara.hasil1', function ($item) use ($getHasilUji) {


                        $parameterId = $item->id_parameter;


                        return $getHasilUji(1, $parameterId, $item->ws_udara->hasil1 ?? null);


                    })


                    ->editColumn('ws_udara.hasil2', function ($item) use ($getHasilUji) {


                        $parameterId = $item->id_parameter;


                        return $getHasilUji(2, $parameterId, $item->ws_udara->hasil2 ?? null);


                    })


                    ->editColumn('ws_udara.hasil3', function ($item) use ($getHasilUji) {


                        $parameterId = $item->id_parameter;


                        return $getHasilUji(3, $parameterId, $item->ws_udara->hasil3 ?? null);


                    })


                    ->addColumn('method', function ($item) use ($method) {


                        return $method;


                    })->make(true);


            }





            $directData = DirectLainHeader::with(['ws_udara'])


                ->where('no_sampel', $request->no_sampel)


                ->where('is_approve', 1)


                ->where('status', 0)


                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')


                ->addSelect(DB::raw("'direct' as data_type"))


                ->get();
            $directData = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($directData);





            $lingkunganData = LingkunganHeader::with('ws_udara', 'ws_value_linkungan')


                ->where('no_sampel', $request->no_sampel)


                ->where('is_approved', 1)


                ->where('status', 0)


                ->select('id', 'no_sampel', 'id_parameter', 'parameter', 'lhps', 'is_approved', 'approved_by', 'approved_at', 'created_by', 'created_at', 'status', 'is_active')


                ->addSelect(DB::raw("'lingkungan' as data_type"))


                ->get();
            $lingkunganData = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($lingkunganData);


            $subkontrak = Subkontrak::with(['ws_value_linkungan'])


                ->where('no_sampel', $request->no_sampel)


                ->where('is_approve', 1)


                ->select('id', 'no_sampel', 'parameter', 'lhps', 'is_approve', 'approved_by', 'approved_at', 'created_by', 'created_at', 'lhps as status', 'is_active')


                ->addSelect(DB::raw("'subKontrak' as data_type"))


                ->get();











            $combinedData = collect()


                ->merge($lingkunganData)


                ->merge($subkontrak)


                ->merge($directData);








            $processedData = $combinedData->map(function ($item) {


                switch ($item->data_type) {


                    case 'lingkungan':


                        $item->source = 'Lingkungan';


                        break;


                    case 'subKontrak':


                        $item->source = 'Subkontrak';


                        break;


                    case 'direct':


                        $item->source = 'Direct Lain';


                        break;


                }


                return $item;


            });


            $id_regulasi = explode("-", json_decode($request->regulasi)[0])[0];


            foreach ($processedData as $item) {





                $dataLapangan = DetailLingkunganHidup::where('no_sampel', $item->no_sampel)


                    ->select('durasi_pengambilan')


                    ->where('parameter', $item->parameter)


                    ->first();


                $bakuMutu = MasterBakumutu::where("id_parameter", $item->id_parameter)


                    ->where('id_regulasi', $id_regulasi)


                    ->where('is_active', 1)


                    ->select('baku_mutu', 'satuan', 'method')


                    ->first();


                $item->durasi = $dataLapangan->durasi_pengambilan ?? null;


                $item->satuan = $bakuMutu->satuan ?? null;


                $item->baku_mutu = $bakuMutu->baku_mutu ?? null;


                $item->method = $bakuMutu->method ?? null;





            }








            return Datatables::of($processedData)->make(true);





        } catch (\Throwable $th) {


            return response()->json([


                'message' => $th->getMessage(),


            ], 401);


        }


    }





    public function detailLapangan(Request $request)


    {


        $parameterNames = [];





        if (is_array($request->parameter)) {


            foreach ($request->parameter as $param) {


                $paramParts = explode(";", $param);


                if (isset($paramParts[1])) {


                    $parameterNames[] = trim($paramParts[1]);


                }


            }


        }


        if ($request->kategori == 11) {


            $noOrder = explode('/', $request->no_sampel)[0] ?? null;


            $Lapangan = OrderDetail::where('no_order', $noOrder)->get();


            $lapangan2 = $Lapangan->map(function ($item) {


                return $item->no_sampel;


            })->unique()->sortBy(function ($item) {


                return (int) explode('/', $item)[1];


            })->values();





            $totLapangan = $lapangan2->count();


            try {


                $data = DetailLingkunganHidup::where('no_sampel', $request->no_sampel)->first();





                // $urutan = $lapangan2->search($data->no_sampel);


                // $urutanDisplay = $urutan + 1;


                // $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";


                if ($data) {


                    return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);


                } else {


                    return response()->json(['data' => [], 'message' => 'Data tidak ditemukan', 'success' => false, 'status' => 404]);


                }


            } catch (\Exception $ex) {


                dd($ex);


            }


        } else if ($request->kategori == 27) {


            // $parameters = json_decode(html_entity_decode($request->parameter), true);





            try {


                $noOrder = explode('/', $request->no_sampel)[0] ?? null;


                $Lapangan = OrderDetail::where('no_order', $noOrder)->get();


                $lapangan2 = $Lapangan->map(function ($item) {


                    return $item->no_sampel;


                })->unique()->sortBy(function ($item) {


                    return (int) explode('/', $item)[1];


                })->values();


                $totLapangan = $lapangan2->count();


                // Cek apakah 'Ergonomi' ada dalam array


                if (in_array("Ergonomi", $parameterNames)) {





                    $data = DataLapanganErgonomi::where('no_sampel', $request->no_sampel)->first();


                    $urutan = $lapangan2->search($data->no_sampel);


                    $urutanDisplay = $urutan + 1;


                    $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";


                    if ($data) {


                        $dataArray = $data->toArray();


                        $dataArray['parameter'] = 'Ergonomi';





                        return response()->json([


                            'data' => $dataArray,


                            'message' => 'Berhasil mendapatkan data',


                            'success' => true,


                            'status' => 200


                        ]);


                    }


                } else if (in_array("Sinar UV", $parameterNames)) {


                    $data = DataLapanganSinarUV::where('no_sampel', $request->no_sampel)->first();


                    $urutan = $lapangan2->search($data->no_sampel);


                    $urutanDisplay = $urutan + 1;


                    $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";


                    if ($data) {


                        $dataArray = $data->toArray();


                        $dataArray['parameter'] = 'Sinar UV';





                        return response()->json([


                            'data' => $dataArray,


                            'message' => 'Berhasil mendapatkan data',


                            'success' => true,


                            'status' => 200


                        ]);


                    }


                } else if (in_array("Debu (P8J)", $parameterNames)) {


                    $data = DataLapanganDebuPersonal::where('no_sampel', $request->no_sampel)->first();








                    if ($data) {


                        $dataArray = $data->toArray();


                        $dataArray['parameter'] = 'Debu (P8J)';





                        return response()->json([


                            'data' => $dataArray,


                            'message' => 'Berhasil mendapatkan data',


                            'success' => true,


                            'status' => 200


                        ]);


                    }


                } else if (in_array('Medan Magnit Statis', $parameterNames) || in_array('Medan Listrik', $parameterNames) || in_array('Power Density', $parameterNames)) {





                    $data = DataLapanganMedanLM::where('no_sampel', $request->no_sampel)->first();


                    $urutan = $lapangan2->search($data->no_sampel);


                    $urutanDisplay = $urutan + 1;


                    $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";


                    if ($data) {


                        $dataArray = $data->toArray();


                        switch (true) {


                            case in_array('Medan Magnit Statis', $parameterNames):


                                $dataArray['parameter'] = 'Medan Magnit Statis';


                                break;


                            case in_array('Medan Listrik', $parameterNames):


                                $dataArray['parameter'] = 'Medan Listrik';


                                break;


                            case in_array('Power Density', $parameterNames):


                                $dataArray['parameter'] = 'Power Density';


                                break;


                        }








                        return response()->json([


                            'data' => $dataArray,


                            'message' => 'Berhasil mendapatkan data',


                            'success' => true,


                            'status' => 200


                        ]);


                    }


                } else {


                    $data = DetailLingkunganKerja::where('no_sampel', $request->no_sampel)->first();


                    if ($data) {


                        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);


                    } else {


                        return response()->json(['message' => 'Data lapangan tidak ditemukan', 'success' => false, 'status' => 404]);


                    }


                }


            } catch (\Exception $ex) {


                dd($ex);


            }


        } else {


            $data = [];


        }


    }





    // public function detailLapangan(Request $request)


    // {


    //     $parameterNames = [];





    //     if (is_array($request->parameter)) {


    //         foreach ($request->parameter as $param) {


    //             $paramParts = explode(";", $param);


    //             if (isset($paramParts[1])) {


    //                 $parameterNames[] = trim($paramParts[1]);


    //             }


    //         }


    //     }





    //     if (in_array($request->kategori, $this->categoryLingkunganKerja)) {


    //         $noOrder = explode('/', $request->no_sampel)[0] ?? null;


    //         $Lapangan = OrderDetail::where('no_order', $noOrder)->get();


    //         $lapangan2 = $Lapangan->map(function ($item) {


    //             return $item->no_sampel;


    //         })->unique()->sortBy(function ($item) {


    //             return (int) explode('/', $item)[1];


    //         })->values();


    //         $totLapangan = $lapangan2->count();


    //         try {


    //             $data = DataLapanganSinarUV::where('no_sampel', $request->no_sampel)->first();


    //             $urutan = $lapangan2->search($data->no_sampel);


    //             $urutanDisplay = $urutan + 1;


    //             $data['urutan'] = "{$urutanDisplay}/{$totLapangan}";


    //             if ($data) {


    //                 return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);


    //             }


    //         } catch (\Exception $ex) {


    //             return response()->json([


    //                 'status' => false,


    //                 'message' => 'error ' . $ex->getMessage(),


    //             ], 500);


    //         }


    //     } else {


    //         $data = [];


    //     }


    // }





    public function rejectAnalys(Request $request)


    {


        try {


            if (in_array($request->kategori, $this->categoryLingkunganKerja)) {


                if ($request->data_type == 'lingkungan') {


                    // Update data for 'lingkungan'


                    $data = LingkunganHeader::where('id', $request->id)->update([


                        'is_approved' => 0,


                        'notes_reject' => $request->note,


                        'rejected_by' => $this->karyawan,


                        'rejected_at' => Carbon::now(),





                    ]);


                } else if ($request->data_type == 'subKontrak') {


                    $data = Subkontrak::where('id', $request->id)->update([


                        'is_approve' => 0,


                        'is_active' => 0,


                        'notes_reject' => $request->note,


                        'rejected_by' => $this->karyawan,


                        'rejected_at' => Carbon::now(),





                    ]);


                } else if ($request->data_type == 'direct') {


                    // Update data for 'direct'


                    $data = DirectLainHeader::where('id', $request->id)->update([


                        'is_approve' => 0,


                        'notes_reject' => $request->note,


                        'rejected_by' => $this->karyawan,


                        'rejected_at' => Carbon::now(),





                    ]);


                } else if ($request->data_type == 'medan_lm') {


                    // Update data for 'direct'


                    $data = MedanLmHeader::where('id', $request->id)->update([


                        'is_approve' => 0,


                        'notes_reject' => $request->note,


                        'rejected_by' => $this->karyawan,


                        'rejected_at' => Carbon::now(),





                    ]);


                } else if ($request->data_type == 'debu_personal') {


                    // Update data for 'direct'


                    $data = DebuPersonalHeader::where('id', $request->id)->update([


                        'is_approved' => 0,


                        'notes_reject' => $request->note,


                        'rejected_by' => $this->karyawan,


                        'rejected_at' => Carbon::now(),





                    ]);


                } else if ($request->data_type == 'sinar_uv') {
                    if (!$request->filled('id')) {
                        return response()->json([
                            'message' => 'ID tidak ditemukan.',
                            'success' => false,
                            'status'  => 422,
                        ], 422);
                    }

                    DB::beginTransaction();
                    try {
                        $direct = HasilDirectUdara::where('id', $request->id)
                            ->where('kode_menu', 'SINAR_UV')
                            ->where('is_active', 1)
                            ->first();

                        if (!$direct) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Data hasil direct tidak ditemukan.',
                                'success' => false,
                                'status'  => 404,
                            ], 404);
                        }

                        $now = Carbon::now()->format('Y-m-d H:i:s');

                        $direct->is_approved    = 0;
                        $direct->lhps           = 0;
                        $direct->approved_tc_by = null;
                        $direct->approved_tc_at = null;
                        $direct->notes_reject   = $request->note;
                        $direct->rejected_by    = $this->karyawan;
                        $direct->rejected_at    = $now;
                        $direct->updated_by     = $this->karyawan;
                        $direct->updated_at     = $now;
                        $direct->save();

                        if ($direct->legacy_header_id) {
                            SinarUvHeader::where('id', $direct->legacy_header_id)->update([
                                'is_approved'  => 0,
                                'lhps'         => 0,
                                'notes_reject' => $request->note,
                                'rejected_by'  => $this->karyawan,
                                'rejected_at'  => $now,
                                'approved_by'  => null,
                                'approved_at'  => null,
                            ]);
                        }

                        \App\Services\WsFinalApprovalService::rejectDirectUdara($direct);

                        DB::commit();
                        return response()->json([
                            'message' => 'Berhasil, Silahkan Cek di Analys!',
                            'success' => true,
                            'status'  => 200,
                        ], 200);
                    } catch (\Throwable $ex) {
                        DB::rollBack();
                        return response()->json([
                            'message' => 'Gagal mereject data: ' . $ex->getMessage(),
                            'success' => false,
                            'status'  => 500,
                        ], 500);
                    }
                } else {


                    // If neither 'lingkungan' nor 'direct', return an error message


                    return response()->json(['message' => 'Invalid data_type provided.'], 400);


                }





                if ($data) {


                    return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);


                } else {


                    return response()->json(['message' => 'Gagal', 'success' => false, 'status' => 400]);


                }


            } else {


                $data = [];


            }


        } catch (\Exception $ex) {


            dd($ex);


        }


    }





    public function approveWSApi(Request $request)


    {


        if ($request->id) {





            if (in_array($request->kategori, $this->categoryLingkunganKerja)) {


                if ($request->data_type == 'lingkungan') {


                    $data = LingkunganHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();


                    // dd($data);


                    if ($data) {


                        $cek = LingkunganHeader::where('id', $data->id)->first();


                        $cek->lhps = 0;


                        $cek->save();


                        return response()->json([


                            'message' => 'Data has ben Rejected',


                            'success' => true,


                            'status' => 201,


                        ], 201);


                    } else {


                        $dat = LingkunganHeader::where('id', $request->id)->first();


                        $dat->lhps = 1;


                        $dat->save();


                        return response()->json([


                            'message' => 'Data has ben Approved',


                            'success' => true,


                            'status' => 200,


                        ], 200);


                    }


                } else if ($request->data_type == 'subKontrak') {





                    $data = Subkontrak::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();








                    if ($data) {


                        $cek = Subkontrak::where('id', $data->id)->first();


                        $cek->lhps = 0;


                        $cek->save();


                        return response()->json([


                            'message' => 'Data has ben Rejected',


                            'success' => true,


                            'status' => 201,


                        ], 201);


                    } else {


                        $dat = Subkontrak::where('id', $request->id)->first();


                        $dat->lhps = 1;


                        $dat->save();


                        return response()->json([


                            'message' => 'Data has ben Approved',


                            'success' => true,


                            'status' => 200,


                        ], 200);


                    }


                } else if ($request->data_type == 'direct') {


                    $data = DirectLainHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();


                    // dd($data);


                    if ($data) {


                        $cek = DirectLainHeader::where('id', $data->id)->first();


                        $cek->lhps = 0;


                        $cek->save();


                        return response()->json([


                            'message' => 'Data has ben Rejected',


                            'success' => true,


                            'status' => 201,


                        ], 201);


                    } else {


                        $dat = DirectLainHeader::where('id', $request->id)->first();


                        $dat->lhps = 1;


                        $dat->save();


                        return response()->json([


                            'message' => 'Data has ben Approved',


                            'success' => true,


                            'status' => 200,


                        ], 200);


                    }


                } else if ($request->data_type == 'medan_lm') {


                    $data = MedanLmHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();


                    // dd($data);


                    if ($data) {


                        $cek = MedanLmHeader::where('id', $data->id)->first();


                        $cek->lhps = 0;


                        $cek->save();


                        return response()->json([


                            'message' => 'Data has ben Rejected',


                            'success' => true,


                            'status' => 201,


                        ], 201);


                    } else {


                        $dat = MedanLmHeader::where('id', $request->id)->first();


                        $dat->lhps = 1;


                        $dat->save();


                        return response()->json([


                            'message' => 'Data has ben Approved',


                            'success' => true,


                            'status' => 200,


                        ], 200);


                    }


                } else if ($request->data_type == 'debu_personal') {


                    $data = DebuPersonalHeader::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->first();


                    // dd($data);


                    if ($data) {


                        $cek = DebuPersonalHeader::where('id', $data->id)->first();


                        $cek->lhps = 0;


                        $cek->save();


                        return response()->json([


                            'message' => 'Data has ben Rejected',


                            'success' => true,


                            'status' => 201,


                        ], 201);


                    } else {


                        $dat = DebuPersonalHeader::where('id', $request->id)->first();


                        $dat->lhps = 1;


                        $dat->save();


                        return response()->json([


                            'message' => 'Data has ben Approved',


                            'success' => true,


                            'status' => 200,


                        ], 200);


                    }


                } else {
                    DB::beginTransaction();
                    try {
                        $direct = HasilDirectUdara::where('id', $request->id)
                            ->where('kode_menu', 'SINAR_UV')
                            ->where('is_active', 1)
                            ->first();

                        if (!$direct) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Data hasil direct tidak ditemukan.',
                                'success' => false,
                                'status'  => 404,
                            ], 404);
                        }

                        if ($request->filled('no_sampel') && $direct->no_sampel !== $request->no_sampel) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Nomor sampel tidak sesuai dengan baris hasil direct.',
                                'success' => false,
                                'status'  => 422,
                            ], 422);
                        }

                        if ($request->filled('parameter') && $direct->nama_parameter && $direct->nama_parameter !== $request->parameter) {
                            DB::rollBack();
                            return response()->json([
                                'message' => 'Parameter tidak sesuai dengan baris hasil direct.',
                                'success' => false,
                                'status'  => 422,
                            ], 422);
                        }

                        $now = Carbon::now()->format('Y-m-d H:i:s');
                        $cancelling = (int) $direct->lhps === 1;

                        if ($cancelling) {
                            $direct->lhps           = 0;
                            $direct->approved_tc_at = null;
                            $direct->approved_tc_by = null;
                        } else {
                            $direct->lhps           = 1;
                            $direct->approved_tc_at = $now;
                            $direct->approved_tc_by = $this->karyawan;

                            if ($request->filled('nab')) {
                                $evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
                                $evaluasiTc['nab'] = $request->nab;
                                $direct->evaluasi_tc = $evaluasiTc;
                            }
                        }

                        $direct->updated_at = $now;
                        $direct->updated_by = $this->karyawan;
                        $direct->save();

                        if ($direct->legacy_header_id) {
                            SinarUvHeader::where('id', $direct->legacy_header_id)
                                ->update(['lhps' => $cancelling ? 0 : 1]);
                        }

                        if (!$cancelling && $request->filled('nab') && $direct->legacy_ws_value_udara_id) {
                            WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
                                ->update(['nab' => $request->nab]);
                        }

                        \App\Services\WsFinalApprovalService::approveDirectUdara($direct, $this->karyawan);

                        DB::commit();
                        return response()->json([
                            'message' => 'Data has ben Updated',
                            'success' => true,
                            'status'  => 201,
                        ], 201);
                    } catch (\Throwable $th) {
                        DB::rollBack();
                        return response()->json([
                            'message' => 'Gagal Approve: ' . $th->getMessage(),
                            'success' => false,
                            'status'  => 500,
                        ], 500);
                    }
                }


            } else {


                $data = [];


            }


        } else {


            return response()->json([


                'message' => 'Gagal Approve',


                'status' => 401,


            ], 401);


        }


    }





    public function AddSubKontrak(Request $request)


    {


        DB::beginTransaction();


        try {


            if ($request->subCategory == 11 || $request->subCategory == 27) {


                $data = new Subkontrak();


                $data->no_sampel = $request->no_sampel;


                $data->category_id = $request->category;


                $data->parameter = $request->parameter;


                $data->note = $request->keterangan;


                $data->jenis_pengujian = $request->jenis_pengujian;


                $data->is_active = true;


                $data->is_approve = 1;


                $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');


                $data->approved_by = $this->karyawan;


                $data->created_at = Carbon::now()->format('Y-m-d H:i:s');


                $data->created_by = $this->karyawan;


                $data->save();





                $ws = new WsValueLingkungan();


                $ws->no_sampel = $request->no_sampel;


                $ws->id_subkontrak = $data->id;


                $ws->flow = $request->flow;


                $ws->durasi = $request->durasi;


                $ws->C = $request->C;


                $ws->C1 = $request->C1;


                $ws->C2 = $request->C2;


                $ws->is_active = true;


                $ws->status = 0;


                $ws->save();


            }





            DB::commit();

            return response()->json([


                'message' => 'Data has ben Added',


                'success' => true,


                'status' => 200,


            ], 200);


        } catch (Exception $e) {


            DB::rollBack();


            return response()->json([


                'message' => $e->getMessage(),


                'status' => 401


            ], 401);


        }


    }





    public function validasiApproveWSApi(Request $request)
    {
        DB::beginTransaction();
        try {
            if (!$request->filled('id')) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Data Not Found.!',
                    'status'  => 401,
                    'success' => false,
                ], 401);
            }

            $data = OrderDetail::where('id', $request->id)
                ->where('is_active', 1)
                ->first();

            if (!$data) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Data Not Found.!',
                    'status'  => 404,
                    'success' => false,
                ], 404);
            }

            $now = Carbon::now()->format('Y-m-d H:i:s');

            $data->status       = 1;
            $data->keterangan_1 = $request->keterangan_1;
            $data->save();

            HistoryAppReject::insert([
                'no_lhp'      => $data->cfr,
                'no_sampel'   => $data->no_sampel,
                'kategori_2'  => $data->kategori_2,
                'kategori_3'  => $data->kategori_3,
                'menu'        => 'WS Final Udara',
                'status'      => 'approve',
                'approved_at' => $now,
                'approved_by' => $this->karyawan,
            ]);

            $directs = HasilDirectUdara::where('is_active', 1)
                ->where('kode_menu', 'SINAR_UV')
                ->where('is_approved', 1)
                ->where('id_order_detail', $data->id)
                ->get();

            foreach ($directs as $direct) {
                $direct->lhps           = 1;
                $direct->approved_tc_at = $now;
                $direct->approved_tc_by = $this->karyawan;
                $direct->updated_at     = $now;
                $direct->updated_by     = $this->karyawan;
                $direct->save();
            }

            if ($directs->isNotEmpty()) {
                $legacyHeaderIds = $directs->pluck('legacy_header_id')->filter()->unique()->values()->all();
                if (!empty($legacyHeaderIds)) {
                    SinarUvHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
                }

                \App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
                    $directs,
                    $this->karyawan,
                    collect([$data])
                );
            } else {
                SinarUvHeader::where('no_sampel', $data->no_sampel)
                    ->where('is_active', 1)
                    ->update(['lhps' => 1]);

                \App\Services\WsFinalApprovalService::finalizeSample($data, true, $this->karyawan);
            }

            DB::commit();
            $this->resultx = 'Data hasbeen Approved.!';
            return response()->json([
                'message' => $this->resultx,
                'status'  => 200,
                'success' => true,
            ], 200);
        } catch (\Throwable $e) {
            DB::rollback();
            return response()->json([
                'message' => $e->getMessage(),
            ], 401);
        }
    }





    public function KalkulasiKoreksi(Request $request)


    {


        try {


            $type_koreksi = $request->type;





            $id = $request->id;


            $no_sampel = $request->no_sampel;


            $parameter = $request->parameter;





            $faktor_koreksi = (float) $request->faktor_koreksi;


            $hasilPengujian = html_entity_decode($request->hasil_pengujian);


            $hasilujic = html_entity_decode($request->hasil_c);


            $hasilujic1 = html_entity_decode($request->hasil_c1);


            $hasilujic2 = html_entity_decode($request->hasil_c2);


            // dd($request->all());





            $hasil = $this->hitungKoreksi($request, $type_koreksi, $id, $no_sampel, $faktor_koreksi, $parameter, $hasilPengujian, $hasilujic, $hasilujic1, $hasilujic2);





            // Format hasil menjadi 4 angka di belakang koma jika numerik


            if (is_numeric($hasil)) {


                $hasil = number_format((float) $hasil, 4, '.', '');


            }





            return response()->json(['hasil' => $hasil]);


        } catch (\Exception $e) {


            dd($e);


            \Log::error('Error dalam KalkulasiKoreksi: ' . $e->getMessage());


            return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);


        }


    }





    private function hitungKoreksi($request, $type_koreksi, $id, $no_sampel, $faktor_koreksi, $parameter, $hasilPengujian, $hasilujic, $hasilujic1, $hasilujic2)


    {


        try {


            $hasil = 0;


            $hasil = $this->rumusUdara($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $hasilujic1, $hasilujic2);


            return $hasil;


        } catch (\Exception $e) {


            dd($e);


            \Log::error('Error dalam hitungKoreksi: ' . $e->getMessage());


            throw $e;


        }


    }





    public function rumusUdara($request, $no_sampel, $faktor_koreksi, $parameter, $hasilujic, $hasilujic1, $hasilujic2)


    {





        $po = OrderDetail::where('no_sampel', $no_sampel)


            ->where('is_active', 1)


            ->where('parameter', 'like', '%' . $parameter . '%') // Menambahkan kondisi where dengan like


            ->first();


        try {


            // Fungsi untuk menghapus karakter spesial dari nilai


            function removeSpecialChars($value)


            {


                return is_string($value) ? str_replace('<', '', $value) : $value;


            }





            // Fungsi untuk memeriksa apakah nilai mengandung karakter spesial '<'


            function cekSpecialChar($value)


            {


                return is_string($value) && strpos($value, '<') !== false;


            }





            // Fungsi untuk menerapkan rumus dengan cek terhadap nilai null


            function applyFormula($value, float $factor, $parameter)


            {


                $cleanedValue = removeSpecialChars($value); // Hapus karakter spesial saat perhitungan


                if ($cleanedValue == null || $cleanedValue === '') {


                    return '';


                }


                $hasil = '';


                $MDL = floatval($cleanedValue);


                if (!is_nan($MDL)) {


                    if (cekSpecialChar($value)) { // Cek karakter spesial sebelum perhitungan


                        $hasil = (($MDL / 0.072) * ($factor / 100)) + ($MDL / 0.072);


                        return $hasil; // Tambahkan karakter spesial di depan hasil


                    } else {


                        $hasil = ($MDL * ($factor / 100)) + $MDL;


                        return $hasil;


                    }


                }


                return '';


            }





            $hasil = ['hasilc' => '', 'hasilc1' => '', 'hasilc2' => '']; // Default hasil





            $cases = [


                'SO2',


                "SO2 (6 Jam)",


                "SO2 (8 Jam)",


                "SO2 (24 Jam)",


                'NO2',


                "NO2 (6 Jam)",


                "NO2 (8 Jam)",


                "NO2 (24 Jam)",


                'O3',


                "O3 (8 Jam)",


                'TSP',


                "TSP (6 Jam)",


                "TSP (8 Jam)",


                "TSP (24 Jam)",


                'PM 2.5',


                "PM 2.5 (8 Jam)",


                "PM 2.5 (24 Jam)",


                'PM 10',


                "PM 10 (8 Jam)",


                "PM 10 (24 Jam)",


            ];





            foreach ($cases as $case) {


                // Cek apakah $case ada di dalam $parameter, memastikan perbandingan yang lebih spesifik


                if ($case == $parameter) {


                    // Jika ditemukan, lakukan perhitungan


                    $hasil['hasilc'] = (empty($hasilujic)) ? null : applyFormula($hasilujic, $faktor_koreksi, $parameter);


                    $hasil['hasilc1'] = (empty($hasilujic1)) ? null : applyFormula($hasilujic1, $faktor_koreksi, $parameter);


                    $hasil['hasilc2'] = (empty($hasilujic2)) ? null : applyFormula($hasilujic2, $faktor_koreksi, $parameter);





                    break;


                }





                if ($parameter == 'NO2' || $parameter == 'NO2 (24 Jam)' || $parameter == 'NO2 (8 Jam)' || $parameter == 'NO2 (6 Jam)') {


                    if ($hasil['hasilc'] < 0.4623) {


                        $hasil['hasilc'] = '<0.4623';


                    }





                    if ($hasil['hasilc1'] < 0.00046) {


                        $hasil['hasilc1'] = '<0.00046';


                    }





                    if ($hasil['hasilc2'] < 0.00025) {


                        $hasil['hasilc2'] = '<0.00025';


                    }


                }





                if ($parameter == 'SO2' || $parameter == 'SO2 (24 Jam)' || $parameter == 'SO2 (8 Jam)' || $parameter == 'SO2 (6 Jam)') {


                    // Pastikan hasil dari rumusUdara valid





                    if ($hasil['hasilc'] < 2.1531) {


                        $hasil['hasilc'] = '<2.1531';


                    }





                    if ($hasil['hasilc1'] < 0.0022) {


                        $hasil['hasilc1'] = '<0.0022';


                    }





                    if ($hasil['hasilc2'] < 0.00082) {


                        $hasil['hasilc2'] = '<0.00082';


                    }


                }





                if ($parameter == 'O3' || $parameter == 'O3 (8 Jam)') {


                    // Pastikan hasil dari rumusUdara valid





                    if ($hasil['hasilc'] < 0.1419) {


                        $hasil['hasilc'] = '<0.1419';


                    }





                    if ($hasil['hasilc1'] < 0.00014) {


                        $hasil['hasilc1'] = '<0.00014';


                    }





                    if ($hasil['hasilc2'] < 0.00007) {


                        $hasil['hasilc2'] = '<0.00007';


                    }


                }





                if ($po->kategori_3 == 27) {


                    if ($parameter == 'TSP') {


                        // Pastikan hasil dari rumusUdara valid


                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {


                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);


                        }


                        // if($hasil['hasilc'] < 16.7){


                        //     $hasil['hasilc'] = '<16.7';


                        // }





                        // if($hasil['hasilc1'] < 0.0167){


                        //     $hasil['hasilc1'] = '<0.0167';


                        // }


                        if ($hasil['hasilc'] < 0.001) {


                            $hasil['hasilc'] = '<0.001';


                        }





                        if ($hasil['hasilc1'] < 0.001) {


                            $hasil['hasilc1'] = '<0.001';


                        }





                        $hasil['hasilc2'] = null;


                    } else if ($parameter == 'TSP (8 Jam)') {


                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {


                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);


                        }


                        // if($hasil['hasilc'] < 0.0021){


                        //     $hasil['hasilc'] = '<0.0021';


                        // }





                        // if($hasil['hasilc1'] < 2.1000){


                        //     $hasil['hasilc1'] = '<2.1000';


                        // }


                        if ($hasil['hasilc'] < 0.001) {


                            $hasil['hasilc'] = '<0.001';


                        }





                        if ($hasil['hasilc1'] < 0.001) {


                            $hasil['hasilc1'] = '<0.001';


                        }





                        $hasil['hasilc2'] = null;


                    }


                } else if ($po->kategori_3 == 11) {


                    if ($parameter == 'TSP') {


                        // Pastikan hasil dari rumusUdara valid


                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {


                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);


                        }


                        if ($hasil['hasilc'] < 1.5151) {


                            $hasil['hasilc'] = '<1.5151';


                        }





                        if ($hasil['hasilc1'] < 0.0015) {


                            $hasil['hasilc1'] = '<0.0015';


                        }


                        if ($hasil['hasilc2'] == 0.0) {


                            $hasil['hasilc2'] = '';


                        }


                    }





                    if ($parameter == 'TSP (24 Jam)') {


                        // Pastikan hasil dari rumusUdara valid


                        if (!isset($hasil['hasilc'], $hasil['hasilc1'], $hasil['hasilc2'])) {


                            return response()->json(['message' => 'Hasil dari rumus tidak valid.'], 400);


                        }


                        if ($hasil['hasilc'] < 0.0631) {


                            $hasil['hasilc'] = '<0.0631';


                        }





                        if ($hasil['hasilc1'] < 0.000063) {


                            $hasil['hasilc1'] = '<0.000063';


                        }


                        if ($hasil['hasilc2'] == 0.0) {


                            $hasil['hasilc2'] = '';


                        }


                    }


                }





                if ($parameter == 'PM 10' || $parameter == 'PM 10 (8 Jam)' || $parameter == 'PM 10 (24 Jam)') {


                    if ($hasil['hasilc'] < 0.56) {


                        $hasil['hasilc'] = '<0.56';


                    }





                    if ($hasil['hasilc1'] < 0.00056) {


                        $hasil['hasilc1'] = '<0.00056';


                    }


                    if ($hasil['hasilc2'] == 0.0) {


                        $hasil['hasilc2'] = '';


                    }


                }





                if ($parameter == 'PM 2.5' || $parameter == 'PM 2.5 (8 Jam)' || $parameter == 'PM 2.5 (24 Jam)') {





                    if ($hasil['hasilc'] < 0.58) {


                        $hasil['hasilc'] = '<0.58';


                    }





                    if ($hasil['hasilc1'] < 0.00058) {


                        $hasil['hasilc1'] = '<0.00058';


                    }


                    if ($hasil['hasilc2'] == 0.0) {


                        $hasil['hasilc2'] = '';


                    }


                }


            }


            return $hasil; // Mengembalikan array hasil


        } catch (\Exception $e) {


            // Log error atau lakukan penanganan kesalahan yang sesuai


            \Log::error('Error in rumusUdara: ' . $e->getMessage());


            return ['error' => 'Terjadi kesalahan saat memproses data'];


        }


    }





    public function saveData(Request $request)


    {


        $kategori_koreksi = $request->kategori;





        $id = $request->id;


        $no_sampel = $request->no_sampel;


        $parameter = $request->parameter;





        $faktor_koreksi = (float) $request->faktor_koreksi;


        $hasil_c = $request->hasil_c;


        $hasil_c1 = $request->hasil_c1;


        $hasil_c2 = $request->hasil_c2;





        if ($kategori_koreksi) {


            switch ($kategori_koreksi) {


                //AIR


                case '11':


                    $udara = LingkunganHeader::with('ws_value_linkungan')


                        ->where('no_sampel', $request->no_sampel)


                        ->where('is_active', 1)->first();
                    $udara = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($udara);





                    return $this->handleLingkungan($request, $no_sampel, $parameter, $hasil_c, $hasil_c1, $hasil_c2, $udara, $faktor_koreksi);


                case '27':


                    $udara = LingkunganHeader::with('ws_value_linkungan')


                        ->where('no_sampel', $request->no_sampel)


                        ->where('is_active', 1)->first();
                    $udara = app(\App\Services\HasilDirectUdaraReader::class)->hydrate($udara);





                    return $this->handleLingkungan($request, $no_sampel, $parameter, $hasil_c, $hasil_c1, $hasil_c2, $udara, $faktor_koreksi);





                default:


                    return response()->json(['message' => 'Type koreksi tidak valid.'], 400);


            }


        } else {


            return response()->json(['message' => 'Type koreksi harus diisi.'], 400);


        }


    }





    private function handleLingkungan($request, $no_sampel, $parameter, $hasil_c, $hasil_c1, $hasil_c2, $udara, $faktor_koreksi)


    {


        try {


            // dd($faktor_koreksi, $udara);


            DB::beginTransaction();


            $po = OrderDetail::where('no_sampel', $no_sampel)


                ->where('is_active', 1)


                ->where('parameter', 'like', '%' . $parameter . '%')


                ->first();


            if ($po) {


                $lingkungan = LingkunganHeader::where('no_sampel', $no_sampel)


                    ->where('parameter', $parameter)


                    ->where('is_active', 1)


                    ->first();





                if ($lingkungan) {


                    $valuews = WsValueLingkungan::where('no_sampel', $no_sampel)


                        ->where('lingkungan_header_id', $lingkungan->id)


                        ->where('is_active', 1)


                        ->first();





                    if ($lingkungan->tipe_koreksi == null) {


                        $nomor = 1;


                    } else {


                        if ($lingkungan->tipe_koreksi < 3) {


                            $nomor = $lingkungan->tipe_koreksi + 1;


                        } else {


                            return response()->json(['message' => 'Koreksi tidak bisa dilakukan lagi.'], 400);


                        }


                    }


                    $lingkungan->tipe_koreksi = $nomor;


                    $lingkungan->save();





                    if (!str_contains((string) $hasil_c, '<')) {


                        $hasil_c = number_format((float) $hasil_c, 4, '.', '');


                    }


                    if (!str_contains((string) $hasil_c1, '<')) {


                        $hasil_c1 = number_format((float) $hasil_c1, 4, '.', '');


                    }


                    if (!str_contains((string) $hasil_c2, '<')) {


                        $hasil_c2 = number_format((float) $hasil_c2, 4, '.', '');


                    }





                    if ($valuews) {


                        $valuews->f_koreksi_c = $hasil_c;


                        $valuews->f_koreksi_c1 = $hasil_c1;


                        $valuews->f_koreksi_c2 = $hasil_c2;


                        $valuews->input_koreksi = $faktor_koreksi;


                        $valuews->save();


                    } else {


                        return response()->json(['message' => 'Data Valuews tidak ditemukan.'], 404);


                    }





                    DB::commit();


                    return response()->json(['message' => 'Data berhasil diupdate.', 'status' => 200, "success" => true], 200);


                }


            } else {


                return response()->json(['message' => 'Data tidak ditemukan di kategori AIR.'], 404);


            }


        } catch (\Exception $ex) {


            DB::rollBack();


            return response()->json(['message' => 'Terjadi kesalahan: ' . $ex->getMessage()], 500);


        }


    }





    public function getKaryawan(Request $request)


    {


        return MasterKaryawan::where('is_active', true)->get();


    }





    public function updateTindakan(Request $request)
    {
        try {
            if (!$request->filled('id')) {
                return response()->json([
                    'message' => 'ID tidak ditemukan.',
                    'status'  => 422,
                ], 422);
            }

            $direct = HasilDirectUdara::where('kode_menu', 'SINAR_UV')
                ->where('is_active', 1)
                ->where('id', $request->id)
                ->first();

            if (!$direct) {
                return response()->json([
                    'message' => 'Data hasil direct tidak ditemukan.',
                    'status'  => 404,
                ], 404);
            }

            $evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
            $evaluasiTc['tindakan'] = $request->tindakan;
            $direct->evaluasi_tc = $evaluasiTc;
            $direct->save();

            if ($direct->legacy_ws_value_udara_id) {
                WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
                    ->update(['tindakan' => $request->tindakan]);
            }

            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status'  => 200,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 401,
            ], 401);
        }
    }


    public function updateBagianTubuh(Request $request)


    {


        try {


            $data = MedanLmHeader::where('id', $request->id)->first();


            $data->bagian_tubuh = $request->bag_tubuh;


            $data->save();





            return response()->json([


                'message' => 'Data berhasil diupdate.',


                'status' => 200


            ]);


        } catch (Exception $e) {


            DB::rollBack();


            return response()->json([


                'message' => $e->getMessage(),


                'status' => 401


            ], 401);


        }


    }





    public function updateNab(Request $request)
    {
        try {
            if (!$request->filled('id')) {
                return response()->json([
                    'message' => 'ID tidak ditemukan.',
                    'status'  => 422,
                ], 422);
            }

            $direct = HasilDirectUdara::where('kode_menu', 'SINAR_UV')
                ->where('is_active', 1)
                ->where('id', $request->id)
                ->first();

            if (!$direct) {
                return response()->json([
                    'message' => 'Data hasil direct tidak ditemukan.',
                    'status'  => 404,
                ], 404);
            }

            $evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
            $evaluasiTc['nab'] = $request->nab;
            $direct->evaluasi_tc = $evaluasiTc;
            $direct->save();

            if ($direct->legacy_ws_value_udara_id) {
                WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
                    ->update(['nab' => $request->nab]);
            }

            return response()->json([
                'message' => 'Data berhasil diupdate.',
                'status'  => 200,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'status'  => 401,
            ], 401);
        }
    }

    public function handleReject(Request $request)
    {
        DB::beginTransaction();
        try {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $orderDetail = OrderDetail::where('no_sampel', $request->no_sampel)
                ->where('is_active', 1)
                ->first();

            $directs = HasilDirectUdara::where('is_active', 1)
                ->where('kode_menu', 'SINAR_UV')
                ->when($orderDetail, function ($q) use ($orderDetail) {
                    $q->where('id_order_detail', $orderDetail->id);
                }, function ($q) use ($request) {
                    $q->where('no_sampel', $request->no_sampel);
                })
                ->get();

            $updatedFdl = false;
            $legacyHeaderIds = [];

            foreach ($directs as $direct) {
                $direct->is_approved    = 0;
                $direct->lhps           = 0;
                $direct->approved_tc_by = null;
                $direct->approved_tc_at = null;
                $direct->rejected_by    = $this->karyawan;
                $direct->rejected_at    = $now;
                if ($request->filled('note')) {
                    $direct->notes_reject = $request->note;
                }
                $direct->updated_by = $this->karyawan;
                $direct->updated_at = $now;
                $direct->save();

                if ($direct->legacy_header_id) {
                    $legacyHeaderIds[] = $direct->legacy_header_id;
                }

                $fdlIds = is_array($direct->input_fdl['id_fdl'] ?? null)
                    ? array_filter($direct->input_fdl['id_fdl'])
                    : [];

                $q = DataLapanganSinarUV::where('no_sampel', $request->no_sampel);
                if (!empty($fdlIds)) {
                    $q->whereIn('id', $fdlIds);
                }
                $updatedFdl = $q->update(['is_approve' => 0]) > 0 || $updatedFdl;

                \App\Services\WsFinalApprovalService::rejectDirectUdara($direct, $orderDetail);
            }

            if (!$updatedFdl) {
                DataLapanganSinarUV::where('no_sampel', $request->no_sampel)->update([
                    'is_approve' => 0,
                ]);
            }

            $legacyHeaderIds = array_values(array_unique($legacyHeaderIds));
            if (!empty($legacyHeaderIds)) {
                SinarUvHeader::whereIn('id', $legacyHeaderIds)->update([
                    'is_approved' => 0,
                    'lhps'        => 0,
                    'rejected_by' => $this->karyawan,
                    'rejected_at' => $now,
                ]);
            } else {
                SinarUvHeader::where('no_sampel', $request->no_sampel)
                    ->where('is_active', 1)
                    ->update([
                        'is_approved' => 0,
                        'lhps'        => 0,
                    ]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Data berhasil direject.',
                'success' => true,
                'status'  => 200,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mereject data: ' . $th->getMessage(),
                'success' => false,
                'status'  => 500,
            ], 500);
        }
    }

    public function handleApproveAll(Request $request)
    {
        DB::beginTransaction();
        try {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $noSampelList = is_array($request->no_sampel_list) ? $request->no_sampel_list : [];

            $orderDetails = OrderDetail::whereIn('no_sampel', $noSampelList)
                ->where('is_active', 1)
                ->get();

            $orderDetailIds = $orderDetails->pluck('id')->all();

            OrderDetail::whereIn('id', $orderDetailIds)->update(['status' => 1]);

            foreach ($orderDetails as $detail) {
                HistoryAppReject::insert([
                    'no_lhp'      => $detail->cfr,
                    'no_sampel'   => $detail->no_sampel,
                    'kategori_2'  => $detail->kategori_2,
                    'kategori_3'  => $detail->kategori_3,
                    'menu'        => 'WS Final Udara',
                    'status'      => 'approve',
                    'approved_at' => $now,
                    'approved_by' => $this->karyawan,
                ]);
            }

            $directs = HasilDirectUdara::where('is_active', 1)
                ->where('kode_menu', 'SINAR_UV')
                ->where('is_approved', 1)
                ->whereIn('id_order_detail', $orderDetailIds)
                ->get();

            foreach ($directs as $direct) {
                $direct->lhps           = 1;
                $direct->approved_tc_at = $now;
                $direct->approved_tc_by = $this->karyawan;
                $direct->updated_at     = $now;
                $direct->updated_by     = $this->karyawan;
                $direct->save();
            }

            $legacyHeaderIds = $directs->pluck('legacy_header_id')->filter()->unique()->values()->all();
            if (!empty($legacyHeaderIds)) {
                SinarUvHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
            }

            if ($directs->isNotEmpty()) {
                \App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
                    $directs,
                    $this->karyawan,
                    $orderDetails
                );
            }

            $directOrderIds = $directs->pluck('id_order_detail')->unique()->all();
            $legacyOnlyDetails = $orderDetails->whereNotIn('id', $directOrderIds)->values();
            if ($legacyOnlyDetails->isNotEmpty()) {
                SinarUvHeader::whereIn('no_sampel', $legacyOnlyDetails->pluck('no_sampel')->all())
                    ->where('is_active', 1)
                    ->update(['lhps' => 1]);

                \App\Services\WsFinalApprovalService::finalizeSamples($legacyOnlyDetails, true, $this->karyawan);
            }

            DB::commit();

            return response()->json([
                'message' => 'Data berhasil diapprove.',
                'success' => true,
                'status'  => 200,
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal mengapprove data: ' . $th->getMessage(),
                'success' => false,
                'status'  => 500,
            ], 500);
        }
    }


}


